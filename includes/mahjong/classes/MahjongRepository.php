<?php

declare(strict_types=1);

namespace Wowie\Api\Mahjong;

use PDO;
use Throwable;
use Wowie\Api\ApiException;

final class MahjongRepository
{
    private const INVITE_TTL_SECONDS = 30 * 86400;
    private const UUID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    private readonly RandomSource $random;

    public function __construct(private readonly PDO $pdo, ?RandomSource $random = null)
    {
        $this->random = $random ?? new SecureRandomSource();
    }

    /** @return array<string, mixed> */
    public function createGame(array $input, array $identity): array
    {
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($actor, $identity): array {
            $publicId = self::uuid();
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO mahjong_games (public_id, status, state, state_version)
                VALUES (:public_id, 'waiting', NULL, 0)
                RETURNING *
            SQL);
            $statement->execute(['public_id' => $publicId]);
            $game = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The Mahjong game could not be created.');
            }

            $creator = $this->insertPlayer((string) $game['id'], Seat::East, $actor);
            $invite = $this->createStoredLink((string) $game['id'], $creator);
            $rejoin = $this->createRecoveryLink($publicId, $creator);
            $result = $this->presentGame($game, $this->loadPlayers((string) $game['id']), [], $identity, true);
            $result['invite_link'] = $invite;
            $result['rejoin_link'] = $rejoin;

            return $result;
        });
    }

    /** @return list<array<string, mixed>> */
    public function listGamesForIdentity(array $identity, int $limit = 100, int $offset = 0): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $conditions = [];
        $params = [];
        if (isset($identity['user']['id'])) {
            $conditions[] = 'p.user_id = :user_id';
            $params['user_id'] = (string) $identity['user']['id'];
        }
        if (isset($identity['guest_profile']['id'])) {
            $conditions[] = 'p.guest_profile_id = :guest_profile_id';
            $params['guest_profile_id'] = (string) $identity['guest_profile']['id'];
        }
        if ($conditions === []) {
            return [];
        }

        $statement = $this->pdo->prepare(sprintf(<<<'SQL'
            SELECT g.*
            FROM mahjong_games g
            WHERE EXISTS (
                SELECT 1 FROM mahjong_game_players p
                WHERE p.game_id = g.id AND (%s)
            )
            ORDER BY CASE WHEN g.status IN ('waiting', 'active') THEN 0 ELSE 1 END,
                     g.updated_at DESC, g.created_at DESC
            LIMIT :limit OFFSET :offset
        SQL, implode(' OR ', $conditions)));
        foreach ($params as $name => $value) {
            $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        $games = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($games)) {
            return [];
        }

        $result = [];
        foreach ($games as $game) {
            $result[] = $this->presentGame(
                $game,
                $this->loadPlayers((string) $game['id']),
                [],
                $identity,
                false,
            );
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function findGame(string $publicId, array $identity, ?int $sinceVersion = null): array
    {
        $game = $this->loadGame($publicId);
        $includePosition = $sinceVersion === null || $sinceVersion !== (int) $game['state_version'];

        return $this->presentGame(
            $game,
            $this->loadPlayers((string) $game['id']),
            $includePosition ? $this->loadMoves((string) $game['id']) : [],
            $identity,
            $includePosition,
        );
    }

    /** @return array<string, mixed> */
    public function createLink(string $publicId, array $identity): array
    {
        return $this->transaction(function () use ($publicId, $identity): array {
            $game = $this->loadGame($publicId, true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $creator = $this->ownedSeat($players, $identity);
            if ($creator === null) {
                throw new ApiException(403, 'seat_required', 'Only a seated player can create a Mahjong invitation.');
            }
            if ((string) $game['status'] !== 'waiting' || count($players) >= count(Seat::cases())) {
                throw new ApiException(409, 'game_not_active', 'Only a waiting Mahjong game can issue an invitation.');
            }

            return $this->createStoredLink((string) $game['id'], $creator);
        });
    }

    /** @return array<string, mixed> */
    public function claimLink(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'link_not_found', 'That Mahjong invitation does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT l.*, g.public_id, g.status
                FROM mahjong_game_links l
                JOIN mahjong_games g ON g.id = l.game_id
                WHERE l.token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF l, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $link = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($link) || (string) $link['purpose'] !== 'play') {
                throw new ApiException(404, 'link_not_found', 'That Mahjong invitation does not exist.');
            }
            $this->assertLinkUsable($link);

            $game = $this->loadGame((string) $link['public_id'], true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null) {
                if (count($players) >= count(Seat::cases())) {
                    throw new ApiException(409, 'game_full', 'That Mahjong game already has four players.');
                }
                if ((string) $game['status'] !== 'waiting') {
                    throw new ApiException(409, 'game_not_active', 'That Mahjong game is not waiting for players.');
                }
                $seatValue = Seat::cases()[count($players)];
                $seat = $this->insertPlayer((string) $game['id'], $seatValue, $actor);
                $players = $this->loadPlayers((string) $game['id']);
                if (count($players) === count(Seat::cases())) {
                    $mahjong = MahjongGame::start($this->random);
                    $activate = $this->pdo->prepare(<<<'SQL'
                        UPDATE mahjong_games
                        SET status = 'active',
                            state = CAST(:state AS jsonb),
                            state_version = state_version + 1,
                            started_at = COALESCE(started_at, now()),
                            updated_at = now()
                        WHERE id = :id AND status = 'waiting'
                        RETURNING *
                    SQL);
                    $activate->execute([
                        'state' => $this->encodeJson($mahjong->toState()),
                        'id' => $game['id'],
                    ]);
                    $activated = $activate->fetch(PDO::FETCH_ASSOC);
                    if (!is_array($activated)) {
                        throw new ApiException(409, 'game_not_active', 'That Mahjong game is no longer waiting for players.');
                    }
                    $game = $activated;
                }
            }

            $result = $this->presentGame($game, $players, $this->loadMoves((string) $game['id']), $identity, true);
            $result['rejoin_link'] = $this->createRecoveryLink((string) $game['public_id'], $seat);

            return $result;
        });
    }

    /** @return array<string, mixed> */
    public function rejoinSeat(string $rawToken, array $identity, ?string $expectedPublicId = null): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'link_not_found', 'That Mahjong rejoin link does not exist.');
        }
        if ($expectedPublicId !== null && preg_match(self::UUID_PATTERN, $expectedPublicId) !== 1) {
            throw new ApiException(422, 'validation_failed', 'game_id must be a Mahjong game id.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $expectedPublicId, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT p.*, g.public_id
                FROM mahjong_game_players p
                JOIN mahjong_games g ON g.id = p.game_id
                WHERE p.recovery_token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF p, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $seat = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($seat)) {
                throw new ApiException(404, 'link_not_found', 'That Mahjong rejoin link does not exist.');
            }
            $publicId = (string) $seat['public_id'];
            if ($expectedPublicId !== null && strcasecmp($expectedPublicId, $publicId) !== 0) {
                throw new ApiException(409, 'rejoin_game_mismatch', 'That Mahjong rejoin link belongs to a different game.');
            }
            $players = $this->loadPlayers((string) $seat['game_id'], true);
            $owned = $this->ownedSeat($players, $identity);
            if ($owned !== null && (string) $owned['id'] !== (string) $seat['id']) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies another seat in this Mahjong game.');
            }

            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE mahjong_game_players
                SET user_id = :user_id,
                    guest_profile_id = :guest_profile_id,
                    display_name = :display_name,
                    updated_at = now()
                WHERE id = :id
            SQL);
            $update->execute([
                'user_id' => $actor['user_id'],
                'guest_profile_id' => $actor['guest_profile_id'],
                'display_name' => $actor['display_name'],
                'id' => $seat['id'],
            ]);
            $updateGame = $this->pdo->prepare(<<<'SQL'
                UPDATE mahjong_games
                SET state_version = state_version + 1, updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $updateGame->execute(['id' => $seat['game_id']]);
            $game = $updateGame->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The rejoined Mahjong game could not be updated.');
            }

            $result = $this->presentGame(
                $game,
                $this->loadPlayers((string) $seat['game_id']),
                $this->loadMoves((string) $seat['game_id']),
                $identity,
                true,
            );
            $result['rejoin_link'] = $this->rejoinLink($publicId, $rawToken, (string) $seat['seat']);

            return $result;
        });
    }

    /** @return array<string, mixed> */
    public function submitAction(string $publicId, array $input, array $identity): array
    {
        $type = $input['type'] ?? null;
        if (!is_string($type) || trim($type) === '') {
            throw new ApiException(422, 'validation_failed', 'type must name a Mahjong action.');
        }
        $type = strtolower(trim($type));
        $expectedVersion = $input['expected_version'] ?? null;
        if ($type !== 'resign' && (!is_int($expectedVersion) || $expectedVersion < 0)) {
            throw new ApiException(409, 'state_conflict', 'The Mahjong game state has changed.');
        }
        if ($type === 'resign' && $expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
            throw new ApiException(409, 'state_conflict', 'The Mahjong game state has changed.');
        }

        return $this->transaction(function () use ($publicId, $input, $identity, $expectedVersion): array {
            $game = $this->loadGame($publicId, true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null) {
                throw new ApiException(403, 'seat_required', 'A seat in this Mahjong game is required.');
            }
            if ((string) $game['status'] !== 'active' || $game['state'] === null) {
                throw new ApiException(409, 'game_not_active', 'That Mahjong game is not active.');
            }
            if ($expectedVersion !== null && $expectedVersion !== (int) $game['state_version']) {
                throw new ApiException(409, 'state_conflict', 'The Mahjong game state has changed.');
            }

            $mahjong = MahjongGame::fromState($this->decodeJson($game['state']));
            $action = $input;
            unset($action['expected_version']);
            $actingSeat = Seat::from((string) $seat['seat']);
            try {
                $mahjong->applyAction($actingSeat, $action);
            } catch (MahjongRuleException $error) {
                throw new ApiException(422, $error->errorCode, $error->getMessage(), ['rule' => $error->errorCode]);
            } catch (\ValueError|\InvalidArgumentException $error) {
                throw new ApiException(422, 'validation_failed', $error->getMessage());
            }

            $moveNumber = (int) $game['state_version'] + 1;
            $historyAction = $this->historyAction($mahjong, $actingSeat, $action);
            $insertMove = $this->pdo->prepare(<<<'SQL'
                INSERT INTO mahjong_game_moves (game_id, move_number, seat, action)
                VALUES (:game_id, :move_number, :seat, CAST(:action AS jsonb))
            SQL);
            $insertMove->execute([
                'game_id' => $game['id'],
                'move_number' => $moveNumber,
                'seat' => (string) $seat['seat'],
                'action' => $this->encodeJson($historyAction),
            ]);

            $finished = $mahjong->isFinished();
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE mahjong_games
                SET state = CAST(:state AS jsonb),
                    state_version = state_version + 1,
                    status = :status,
                    winner_seat = :winner_seat,
                    termination = :termination,
                    finished_at = CASE WHEN CAST(:finished AS integer) = 1 THEN COALESCE(finished_at, now()) ELSE finished_at END,
                    updated_at = now()
                WHERE id = :id AND state_version = :expected_version
                RETURNING *
            SQL);
            $update->execute([
                'state' => $this->encodeJson($mahjong->toState()),
                'status' => $finished ? 'finished' : 'active',
                'winner_seat' => $mahjong->winner()?->value,
                'termination' => $mahjong->termination(),
                'finished' => $finished ? 1 : 0,
                'id' => $game['id'],
                'expected_version' => $game['state_version'],
            ]);
            $updated = $update->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new ApiException(409, 'state_conflict', 'The Mahjong game state has changed.');
            }

            return $this->presentGame(
                $updated,
                $players,
                $this->loadMoves((string) $game['id']),
                $identity,
                true,
            );
        });
    }

    public function updateGuestProfileSeatDisplayName(string $guestProfileId, string $displayName): void
    {
        $displayName = trim($displayName);
        if ($displayName === '' || preg_match_all('/./us', $displayName) > 40) {
            throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
        }

        $this->transaction(function () use ($guestProfileId, $displayName): array {
            $ids = $this->pdo->prepare(<<<'SQL'
                SELECT g.id FROM mahjong_games g
                WHERE EXISTS (
                    SELECT 1 FROM mahjong_game_players p
                    WHERE p.game_id = g.id AND p.guest_profile_id = :guest_profile_id
                )
                ORDER BY g.id
                FOR UPDATE OF g
            SQL);
            $ids->execute(['guest_profile_id' => $guestProfileId]);
            $gameIds = $ids->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($gameIds) && $gameIds !== []) {
                [$placeholders, $params] = $this->placeholders($gameIds, 'game');
                $games = $this->pdo->prepare(sprintf(
                    'UPDATE mahjong_games SET state_version = state_version + 1, updated_at = now() WHERE id IN (%s)',
                    implode(', ', $placeholders),
                ));
                foreach ($params as $placeholder => $id) {
                    $games->bindValue($placeholder, $id, PDO::PARAM_STR);
                }
                $games->execute();
            }
            $players = $this->pdo->prepare(<<<'SQL'
                UPDATE mahjong_game_players
                SET display_name = :display_name, updated_at = now()
                WHERE guest_profile_id = :guest_profile_id
            SQL);
            $players->execute(['display_name' => $displayName, 'guest_profile_id' => $guestProfileId]);

            return [];
        });
    }

    /** @return array<string, mixed> */
    private function loadGame(string $publicId, bool $lock = false): array
    {
        if (preg_match(self::UUID_PATTERN, $publicId) !== 1) {
            throw new ApiException(404, 'game_not_found', 'That Mahjong game does not exist.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM mahjong_games WHERE public_id = :public_id' . ($lock ? ' FOR UPDATE' : ''),
        );
        $statement->execute(['public_id' => $publicId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new ApiException(404, 'game_not_found', 'That Mahjong game does not exist.');
        }

        return $game;
    }

    /** @return list<array<string, mixed>> */
    private function loadPlayers(string $gameId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT * FROM mahjong_game_players
            WHERE game_id = :game_id
            ORDER BY CASE seat WHEN 'east' THEN 0 WHEN 'south' THEN 1 WHEN 'west' THEN 2 ELSE 3 END
        SQL . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['game_id' => $gameId]);
        $players = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($players) ? $players : [];
    }

    /** @return list<array<string, mixed>> */
    private function loadMoves(string $gameId): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT move_number, seat, action, created_at
            FROM mahjong_game_moves
            WHERE game_id = :game_id
            ORDER BY move_number
        SQL);
        $statement->execute(['game_id' => $gameId]);
        $moves = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $moves[] = [
                ...$this->decodeJson($row['action']),
                'move_number' => (int) $row['move_number'],
                'seat' => (string) $row['seat'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $moves;
    }

    /** @param array{user_id:?string,guest_profile_id:?string,display_name:string} $actor @return array<string, mixed> */
    private function insertPlayer(string $gameId, Seat $seat, array $actor): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO mahjong_game_players (game_id, seat, user_id, guest_profile_id, display_name)
            VALUES (:game_id, :seat, :user_id, :guest_profile_id, :display_name)
            RETURNING *
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'seat' => $seat->value,
            'user_id' => $actor['user_id'],
            'guest_profile_id' => $actor['guest_profile_id'],
            'display_name' => $actor['display_name'],
        ]);
        $player = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($player)) {
            throw new \RuntimeException('The Mahjong player seat could not be created.');
        }

        return $player;
    }

    /** @param array<string, mixed> $creator @return array<string, mixed> */
    private function createStoredLink(string $gameId, array $creator): array
    {
        $rawToken = self::token();
        $expiresAt = gmdate(DATE_ATOM, time() + self::INVITE_TTL_SECONDS);
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO mahjong_game_links
                (game_id, token_hash, purpose, created_by_player_id, expires_at)
            VALUES
                (:game_id, :token_hash, 'play', :created_by_player_id, :expires_at)
            RETURNING expires_at
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'token_hash' => $this->tokenHash($rawToken),
            'created_by_player_id' => $creator['id'],
            'expires_at' => $expiresAt,
        ]);
        $link = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new \RuntimeException('The Mahjong invitation could not be created.');
        }

        return [
            'type' => 'play',
            'url' => '/mahjong/?join=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'expires_at' => $link['expires_at'] !== null ? (string) $link['expires_at'] : null,
        ];
    }

    /** @param array<string, mixed> $seat @return array<string, mixed> */
    private function createRecoveryLink(string $publicId, array $seat): array
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE mahjong_game_players
            SET recovery_token_hash = :token_hash, updated_at = now()
            WHERE id = :id
        SQL);
        $statement->execute(['token_hash' => $this->tokenHash($rawToken), 'id' => $seat['id']]);

        return $this->rejoinLink($publicId, $rawToken, (string) $seat['seat']);
    }

    /** @return array<string, mixed> */
    private function rejoinLink(string $publicId, string $rawToken, string $seat): array
    {
        return [
            'url' => '/mahjong/game.php?id=' . rawurlencode($publicId) . '&rejoin=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'game_public_id' => $publicId,
            'seat' => $seat,
        ];
    }

    /** @param array<string, mixed> $link */
    private function assertLinkUsable(array $link): void
    {
        if ($link['revoked_at'] !== null) {
            throw new ApiException(404, 'link_not_found', 'That Mahjong invitation does not exist.');
        }
        if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
            throw new ApiException(404, 'link_not_found', 'That Mahjong invitation does not exist.');
        }
    }

    /**
     * @param list<array<string, mixed>> $players
     * @param list<array<string, mixed>> $moves
     * @return array<string, mixed>
     */
    private function presentGame(array $game, array $players, array $moves, array $identity, bool $includePosition): array
    {
        $viewerPlayer = $this->ownedSeat($players, $identity);
        $viewerSeat = $viewerPlayer === null ? null : Seat::from((string) $viewerPlayer['seat']);
        $mahjong = $game['state'] === null ? null : MahjongGame::fromState($this->decodeJson($game['state']));
        $table = $mahjong?->viewFor($viewerSeat);
        $controlsTurn = (string) $game['status'] === 'active'
            && $mahjong !== null
            && $viewerSeat === $mahjong->currentSeat();

        $result = [
            'id' => (string) $game['public_id'],
            'status' => (string) $game['status'],
            'state_version' => (int) $game['state_version'],
            'phase' => $mahjong?->phase(),
            'current_seat' => $mahjong?->currentSeat()->value,
            'turn_number' => $mahjong?->turnNumber() ?? 0,
            'wall_remaining' => $table['wall_remaining'] ?? 0,
            'winner_seat' => $game['winner_seat'] !== null ? (string) $game['winner_seat'] : null,
            'termination' => $game['termination'] !== null ? (string) $game['termination'] : null,
            'created_at' => (string) $game['created_at'],
            'updated_at' => (string) $game['updated_at'],
            'started_at' => $game['started_at'] !== null ? (string) $game['started_at'] : null,
            'finished_at' => $game['finished_at'] !== null ? (string) $game['finished_at'] : null,
            'players' => array_map(fn (array $player): array => [
                'seat' => (string) $player['seat'],
                'display_name' => (string) $player['display_name'],
                'claimed' => $this->seatHasIdentity($player),
                'viewer_controls_seat' => $this->identityOwnsSeat($player, $identity),
            ], $players),
            'viewer' => [
                'seat' => $viewerSeat?->value,
                'owns_seat' => $viewerPlayer !== null,
                'controls_current_turn' => $controlsTurn,
            ],
        ];
        if ($includePosition) {
            $result['table'] = $table;
            $result['legal_actions'] = $viewerSeat !== null && $mahjong !== null
                ? $mahjong->legalActions($viewerSeat)
                : [];
            $result['moves'] = $moves;
        }

        return $result;
    }

    /** @return array{user_id:?string,guest_profile_id:?string,display_name:string} */
    private function seatActor(array $identity): array
    {
        if (isset($identity['user']['id'])) {
            return [
                'user_id' => (string) $identity['user']['id'],
                'guest_profile_id' => null,
                'display_name' => $this->displayName((string) ($identity['user']['display_name'] ?? ''), 'Registered player'),
            ];
        }
        if (isset($identity['guest_profile']['id'])) {
            return [
                'user_id' => null,
                'guest_profile_id' => (string) $identity['guest_profile']['id'],
                'display_name' => $this->displayName((string) ($identity['guest_profile']['display_name'] ?? ''), 'Guest'),
            ];
        }

        throw new ApiException(401, 'identity_required', 'A user or guest identity is required for Mahjong.');
    }

    private function displayName(string $value, string $fallback): string
    {
        $value = trim($value);
        if ($value === '') {
            return $fallback;
        }
        preg_match('/^.{1,40}/us', $value, $match);

        return $match[0] ?? $fallback;
    }

    /** @param list<array<string, mixed>> $players */
    private function ownedSeat(array $players, array $identity): ?array
    {
        foreach ($players as $player) {
            if ($this->identityOwnsSeat($player, $identity)) {
                return $player;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $seat */
    private function identityOwnsSeat(array $seat, array $identity): bool
    {
        if ($seat['user_id'] !== null && isset($identity['user']['id'])
            && (string) $seat['user_id'] === (string) $identity['user']['id']) {
            return true;
        }

        return $seat['guest_profile_id'] !== null
            && isset($identity['guest_profile']['id'])
            && (string) $seat['guest_profile_id'] === (string) $identity['guest_profile']['id'];
    }

    /** @param array<string, mixed> $seat */
    private function seatHasIdentity(array $seat): bool
    {
        return $seat['user_id'] !== null || $seat['guest_profile_id'] !== null;
    }

    /** @param array<string, mixed> $action @return array<string, mixed> */
    private function historyAction(MahjongGame $mahjong, Seat $seat, array $action): array
    {
        if (($action['type'] ?? null) !== 'declare_kong' || !is_int($action['tile_id'] ?? null)) {
            return $action;
        }
        $tileId = $action['tile_id'];
        foreach ($mahjong->viewFor($seat)['seats'] as $seatView) {
            if (($seatView['seat'] ?? null) !== $seat->value) {
                continue;
            }
            foreach ($seatView['melds'] ?? [] as $meld) {
                if (($meld['concealed'] ?? false) !== true) {
                    continue;
                }
                foreach ($meld['tiles'] ?? [] as $tile) {
                    if (is_array($tile) && ($tile['id'] ?? null) === $tileId) {
                        $action['tile_id'] = null;
                        return $action;
                    }
                }
            }
        }

        return $action;
    }

    /** @return array<string, mixed> */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stored Mahjong JSON is not an object.');
        }

        return $decoded;
    }

    private function encodeJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param callable(): array<mixed> $operation @return array<mixed> */
    private function transaction(callable $operation): array
    {
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** @param list<mixed> $values @return array{0:list<string>,1:array<string,mixed>} */
    private function placeholders(array $values, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $index => $value) {
            $placeholder = ':' . $prefix . '_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $value;
        }

        return [$placeholders, $params];
    }

    private function validToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{20,512}$/', $token) === 1;
    }

    private function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
