<?php

declare(strict_types=1);

namespace Wowie\Api\Backgammon;

use DateTimeImmutable;
use PDO;
use Throwable;
use Wowie\Api\ApiException;

final class BackgammonRepository
{
    private const INVITE_TTL_SECONDS = 30 * 86400;
    private const UUID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    private readonly DiceRoller $roller;

    public function __construct(private readonly PDO $pdo, ?DiceRoller $roller = null)
    {
        $this->roller = $roller ?? new SecureDiceRoller();
    }

    /** @return array<string, mixed> */
    public function createGame(array $input, array $identity): array
    {
        $requestedColor = $input['creator_color'] ?? 'random';
        if (!is_string($requestedColor)
            || !in_array(strtolower(trim($requestedColor)), ['white', 'black', 'random'], true)) {
            throw new ApiException(422, 'validation_failed', 'creator_color must be white, black or random.');
        }
        $requestedColor = strtolower(trim($requestedColor));
        $creatorColor = $requestedColor === 'random'
            ? (random_int(0, 1) === 0 ? Color::White : Color::Black)
            : Color::from($requestedColor);
        $opponentColor = $creatorColor->opponent();
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($creatorColor, $opponentColor, $actor, $identity): array {
            $publicId = self::uuid();
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO backgammon_games (public_id, status, state, state_version)
                VALUES (:public_id, 'waiting', NULL, 0)
                RETURNING *
            SQL);
            $statement->execute(['public_id' => $publicId]);
            $game = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The backgammon game could not be created.');
            }

            $gameId = (string) $game['id'];
            $creatorSeat = $this->insertPlayer($gameId, $creatorColor, $actor);
            $this->insertPlayer($gameId, $opponentColor, [
                'user_id' => null,
                'guest_profile_id' => null,
                'display_name' => 'Open ' . ucfirst($opponentColor->value),
            ]);
            $inviteLink = $this->createStoredLink($gameId, $creatorSeat, $opponentColor);
            $rejoinLink = $this->createRecoveryLink($publicId, $creatorSeat);

            $result = $this->presentGame(
                $game,
                $this->loadPlayers($gameId),
                [],
                $identity,
                true,
                true,
                true,
            );
            $result['invite_link'] = $inviteLink;
            $result['rejoin_link'] = $rejoinLink;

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
            FROM backgammon_games g
            WHERE EXISTS (
                SELECT 1
                FROM backgammon_game_players p
                WHERE p.game_id = g.id
                  AND (%s)
            )
            ORDER BY CASE WHEN g.status IN ('waiting', 'active') THEN 0 ELSE 1 END,
                     g.updated_at DESC,
                     g.created_at DESC
            LIMIT :limit OFFSET :offset
        SQL, implode(' OR ', $conditions)));
        foreach ($params as $name => $value) {
            $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        $games = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($games) || $games === []) {
            return [];
        }

        $playersByGame = $this->loadPlayersForGames(array_map(
            static fn (array $game): string => (string) $game['id'],
            $games,
        ));
        $result = [];
        foreach ($games as $game) {
            $gameId = (string) $game['id'];
            $result[] = $this->presentGame(
                $game,
                $playersByGame[$gameId] ?? [],
                [],
                $identity,
                true,
                false,
                false,
            );
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function findGame(string $publicId, array $identity, ?int $sinceVersion = null): array
    {
        $game = $this->loadGame($publicId);
        $unchanged = $sinceVersion !== null && $sinceVersion === (int) $game['state_version'];

        return $this->presentGame(
            $game,
            $this->loadPlayers((string) $game['id']),
            $unchanged ? [] : $this->loadTurns((string) $game['id']),
            $identity,
            !$unchanged,
            !$unchanged,
            !$unchanged,
        );
    }

    /** @return array<string, mixed> */
    public function createLink(string $publicId, array $identity): array
    {
        return $this->transaction(function () use ($publicId, $identity): array {
            $game = $this->loadGame($publicId, true);
            if ((string) $game['status'] !== 'waiting') {
                throw new ApiException(409, 'game_not_active', 'Only a waiting backgammon game can issue an invitation.');
            }
            $players = $this->loadPlayers((string) $game['id'], true);
            $creatorSeat = $this->ownedSeat($players, $identity);
            if ($creatorSeat === null) {
                throw new ApiException(403, 'seat_required', 'Only a seated player can create a backgammon invitation.');
            }
            $openSeat = $this->firstEmptySeat($players);
            if ($openSeat === null) {
                throw new ApiException(409, 'seat_unavailable', 'This backgammon game has no open seat.');
            }

            return $this->createStoredLink(
                (string) $game['id'],
                $creatorSeat,
                Color::from((string) $openSeat['color']),
            );
        });
    }

    /** @return array<string, mixed> */
    public function claimLink(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'link_not_found', 'That backgammon invitation does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT l.*, g.public_id, g.status
                FROM backgammon_game_links l
                JOIN backgammon_games g ON g.id = l.game_id
                WHERE l.token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF l, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $link = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($link)) {
                throw new ApiException(404, 'link_not_found', 'That backgammon invitation does not exist.');
            }
            if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
                throw new ApiException(410, 'link_expired', 'That backgammon invitation has expired.');
            }
            if ($link['claimed_at'] !== null || $link['claimed_by_player_id'] !== null) {
                throw new ApiException(409, 'link_already_claimed', 'That backgammon invitation has already been claimed.');
            }
            if ((string) $link['status'] !== 'waiting') {
                throw new ApiException(409, 'game_not_active', 'That backgammon game is not waiting for a player.');
            }

            $game = $this->loadGame((string) $link['public_id'], true);
            $players = $this->loadPlayers((string) $game['id'], true);
            if ($this->ownedSeat($players, $identity) !== null) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a seat in this backgammon game.');
            }
            $seat = $this->seatByColor($players, (string) $link['seat_color']);
            if ($seat === null || $this->seatHasIdentity($seat)) {
                throw new ApiException(409, 'seat_unavailable', 'That backgammon seat has already been claimed.');
            }

            $seatStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_game_players
                SET user_id = :user_id,
                    guest_profile_id = :guest_profile_id,
                    display_name = :display_name,
                    joined_at = COALESCE(joined_at, now())
                WHERE id = :id
                  AND user_id IS NULL
                  AND guest_profile_id IS NULL
            SQL);
            $seatStatement->execute([
                'user_id' => $actor['user_id'],
                'guest_profile_id' => $actor['guest_profile_id'],
                'display_name' => $actor['display_name'],
                'id' => $seat['id'],
            ]);
            if ($seatStatement->rowCount() !== 1) {
                throw new ApiException(409, 'seat_unavailable', 'That backgammon seat has already been claimed.');
            }

            $claim = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_game_links
                SET claimed_by_player_id = :player_id,
                    claimed_at = now()
                WHERE id = :id
                  AND claimed_at IS NULL
            SQL);
            $claim->execute(['player_id' => $seat['id'], 'id' => $link['id']]);
            if ($claim->rowCount() !== 1) {
                throw new ApiException(409, 'link_already_claimed', 'That backgammon invitation has already been claimed.');
            }

            $backgammon = BackgammonGame::start($this->roller);
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_games
                SET status = 'active',
                    state = CAST(:state AS jsonb),
                    state_version = state_version + 1,
                    updated_at = now()
                WHERE id = :id
                  AND status = 'waiting'
                RETURNING *
            SQL);
            $update->execute([
                'state' => $this->encodeJson($this->normalizedState($backgammon)),
                'id' => $game['id'],
            ]);
            $updated = $update->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new ApiException(409, 'game_not_active', 'That backgammon game is no longer waiting for a player.');
            }

            $rejoinLink = $this->createRecoveryLink((string) $game['public_id'], $seat);
            $result = $this->presentGame(
                $updated,
                $this->loadPlayers((string) $game['id']),
                [],
                $identity,
                true,
                true,
                true,
            );
            $result['rejoin_link'] = $rejoinLink;

            return $result;
        });
    }

    /** @return array<string, mixed> */
    public function rejoinSeat(string $rawToken, array $identity, ?string $expectedPublicId = null): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'rejoin_not_found', 'That backgammon rejoin link does not exist.');
        }
        if ($expectedPublicId !== null && preg_match(self::UUID_PATTERN, $expectedPublicId) !== 1) {
            throw new ApiException(422, 'validation_failed', 'game_id must be a backgammon game id.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $expectedPublicId, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT p.*, g.public_id
                FROM backgammon_game_players p
                JOIN backgammon_games g ON g.id = p.game_id
                WHERE p.recovery_token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF p, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $seat = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($seat)) {
                throw new ApiException(404, 'rejoin_not_found', 'That backgammon rejoin link does not exist.');
            }
            $publicId = (string) $seat['public_id'];
            if ($expectedPublicId !== null && strcasecmp($publicId, $expectedPublicId) !== 0) {
                throw new ApiException(409, 'rejoin_game_mismatch', 'That backgammon rejoin link belongs to a different game.');
            }

            $players = $this->loadPlayers((string) $seat['game_id'], true);
            $owned = $this->ownedSeat($players, $identity);
            if ($owned !== null && (string) $owned['id'] !== (string) $seat['id']) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a different seat in this backgammon game.');
            }

            $updateSeat = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_game_players
                SET user_id = :user_id,
                    guest_profile_id = :guest_profile_id,
                    display_name = :display_name,
                    joined_at = COALESCE(joined_at, now())
                WHERE id = :id
            SQL);
            $updateSeat->execute([
                'user_id' => $actor['user_id'],
                'guest_profile_id' => $actor['guest_profile_id'],
                'display_name' => $actor['display_name'],
                'id' => $seat['id'],
            ]);

            $updateGame = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_games
                SET state_version = state_version + 1,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $updateGame->execute(['id' => $seat['game_id']]);
            $game = $updateGame->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The rejoined backgammon game could not be updated.');
            }

            $result = $this->presentGame(
                $game,
                $this->loadPlayers((string) $seat['game_id']),
                $this->loadTurns((string) $seat['game_id']),
                $identity,
                true,
                true,
                true,
            );
            $result['rejoin_link'] = $this->rejoinLink($publicId, $rawToken, (string) $seat['color']);

            return $result;
        });
    }

    /** @return array<string, mixed> */
    public function submitAction(string $publicId, array $input, array $identity): array
    {
        $type = $input['type'] ?? null;
        if (!is_string($type) || trim($type) === '') {
            throw new ApiException(422, 'validation_failed', 'type must name a backgammon action.');
        }
        $type = strtolower(trim($type));
        $expectedVersion = $input['expected_version'] ?? null;
        if ($type !== 'resign' && (!is_int($expectedVersion) || $expectedVersion < 0)) {
            throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
        }
        if ($type === 'resign' && $expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
            throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
        }

        return $this->transaction(function () use ($publicId, $input, $identity, $type, $expectedVersion): array {
            $game = $this->loadGame($publicId, true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null) {
                throw new ApiException(403, 'seat_required', 'A seat in this backgammon game is required.');
            }
            if ((string) $game['status'] !== 'active' || $game['state'] === null) {
                throw new ApiException(409, 'game_not_active', 'That backgammon game is not active.');
            }
            if ($expectedVersion !== null && $expectedVersion !== (int) $game['state_version']) {
                throw new ApiException(409, 'state_conflict', 'The backgammon game state has changed.');
            }

            $backgammon = BackgammonGame::fromState($this->decodeJson($game['state']));
            $previousTurnNumber = $backgammon->turnNumber();
            $color = Color::from((string) $seat['color']);
            try {
                switch ($type) {
                    case 'roll':
                        $backgammon->roll($color, $this->roller);
                        break;
                    case 'move':
                        $backgammon->move(
                            $color,
                            $this->point($input['from'] ?? null, 'from', 'bar'),
                            $this->point($input['to'] ?? null, 'to', 'off'),
                            $this->die($input['die'] ?? null),
                        );
                        break;
                    case 'undo':
                        $backgammon->undo($color);
                        break;
                    case 'end_turn':
                        $backgammon->endTurn($color);
                        break;
                    case 'resign':
                        $backgammon->resign($color);
                        break;
                    default:
                        throw new ApiException(422, 'validation_failed', 'That backgammon action type is not supported.');
                }
            } catch (BackgammonRuleException $error) {
                throw $this->ruleError($error);
            } catch (\InvalidArgumentException $error) {
                throw new ApiException(422, 'validation_failed', $error->getMessage());
            }

            if ($backgammon->turnNumber() > $previousTurnNumber) {
                $lastTurn = $backgammon->lastTurn();
                if ($lastTurn === null) {
                    throw new \RuntimeException('A completed backgammon turn has no turn record.');
                }
                $insertTurn = $this->pdo->prepare(<<<'SQL'
                    INSERT INTO backgammon_game_turns (game_id, turn_number, color, turn)
                    VALUES (:game_id, :turn_number, :color, CAST(:turn AS jsonb))
                SQL);
                $insertTurn->execute([
                    'game_id' => $game['id'],
                    'turn_number' => $lastTurn['number'],
                    'color' => $lastTurn['color'],
                    'turn' => $this->encodeJson($lastTurn),
                ]);
            }

            $finished = $backgammon->isFinished();
            $state = $this->normalizedState($backgammon);
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_games
                SET state = CAST(:state AS jsonb),
                    state_version = state_version + 1,
                    status = :status,
                    winner_color = :winner_color,
                    termination = :termination,
                    win_type = :win_type,
                    finished_at = CASE WHEN CAST(:finished AS integer) = 1 THEN COALESCE(finished_at, now()) ELSE finished_at END,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $update->execute([
                'state' => $this->encodeJson($state),
                'status' => $finished ? 'finished' : 'active',
                'winner_color' => $backgammon->winner()?->value,
                'termination' => $this->normalizedTermination($backgammon->termination()),
                'win_type' => $backgammon->winType(),
                'finished' => $finished ? 1 : 0,
                'id' => $game['id'],
            ]);
            $updated = $update->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new \RuntimeException('The backgammon action could not be saved.');
            }

            return $this->presentGame(
                $updated,
                $players,
                $this->loadTurns((string) $game['id']),
                $identity,
                true,
                true,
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
            $gameIds = $this->pdo->prepare(<<<'SQL'
                SELECT g.id
                FROM backgammon_games g
                WHERE EXISTS (
                    SELECT 1
                    FROM backgammon_game_players p
                    WHERE p.game_id = g.id
                      AND p.guest_profile_id = :guest_profile_id
                )
                ORDER BY g.id
                FOR UPDATE OF g
            SQL);
            $gameIds->execute(['guest_profile_id' => $guestProfileId]);
            $ids = $gameIds->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($ids) && $ids !== []) {
                [$placeholders, $params] = $this->placeholders($ids, 'game');
                $updateGames = $this->pdo->prepare(sprintf(
                    'UPDATE backgammon_games SET state_version = state_version + 1, updated_at = now() WHERE id IN (%s)',
                    implode(', ', $placeholders),
                ));
                foreach ($params as $placeholder => $id) {
                    $updateGames->bindValue($placeholder, $id, PDO::PARAM_STR);
                }
                $updateGames->execute();
            }

            $updatePlayers = $this->pdo->prepare(<<<'SQL'
                UPDATE backgammon_game_players
                SET display_name = :display_name
                WHERE guest_profile_id = :guest_profile_id
            SQL);
            $updatePlayers->execute([
                'display_name' => $displayName,
                'guest_profile_id' => $guestProfileId,
            ]);

            return [];
        });
    }

    /** @return array<string, mixed> */
    private function loadGame(string $publicId, bool $lock = false): array
    {
        if (preg_match(self::UUID_PATTERN, $publicId) !== 1) {
            throw new ApiException(404, 'game_not_found', 'That backgammon game does not exist.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM backgammon_games WHERE public_id = :public_id' . ($lock ? ' FOR UPDATE' : ''),
        );
        $statement->execute(['public_id' => $publicId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new ApiException(404, 'game_not_found', 'That backgammon game does not exist.');
        }

        return $game;
    }

    /** @return list<array<string, mixed>> */
    private function loadPlayers(string $gameId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM backgammon_game_players
            WHERE game_id = :game_id
            ORDER BY CASE color WHEN 'white' THEN 0 ELSE 1 END
        SQL . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['game_id' => $gameId]);
        $players = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($players) ? $players : [];
    }

    /** @param list<string> $gameIds @return array<string, list<array<string, mixed>>> */
    private function loadPlayersForGames(array $gameIds): array
    {
        if ($gameIds === []) {
            return [];
        }
        [$placeholders, $params] = $this->placeholders($gameIds, 'game');
        $statement = $this->pdo->prepare(sprintf(<<<'SQL'
            SELECT *
            FROM backgammon_game_players
            WHERE game_id IN (%s)
            ORDER BY game_id, CASE color WHEN 'white' THEN 0 ELSE 1 END
        SQL, implode(', ', $placeholders)));
        foreach ($params as $placeholder => $gameId) {
            $statement->bindValue($placeholder, $gameId, PDO::PARAM_STR);
        }
        $statement->execute();
        $result = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $player) {
            $result[(string) $player['game_id']][] = $player;
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function loadTurns(string $gameId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT turn FROM backgammon_game_turns WHERE game_id = :game_id ORDER BY turn_number',
        );
        $statement->execute(['game_id' => $gameId]);
        $turns = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $turns[] = $this->decodeJson($row['turn']);
        }

        return $turns;
    }

    /** @param array{user_id: ?string, guest_profile_id: ?string, display_name: string} $actor @return array<string, mixed> */
    private function insertPlayer(string $gameId, Color $color, array $actor): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO backgammon_game_players
                (game_id, color, user_id, guest_profile_id, display_name, joined_at)
            VALUES
                (:game_id, :color, :user_id, :guest_profile_id, :display_name, :joined_at)
            RETURNING *
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'color' => $color->value,
            'user_id' => $actor['user_id'],
            'guest_profile_id' => $actor['guest_profile_id'],
            'display_name' => $actor['display_name'],
            'joined_at' => $actor['user_id'] !== null || $actor['guest_profile_id'] !== null
                ? $this->timestamp(new DateTimeImmutable('now'))
                : null,
        ]);
        $seat = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($seat)) {
            throw new \RuntimeException('The backgammon player seat could not be created.');
        }

        return $seat;
    }

    /** @param array<string, mixed> $creatorSeat @return array<string, mixed> */
    private function createStoredLink(string $gameId, array $creatorSeat, Color $seatColor): array
    {
        $players = $this->loadPlayers($gameId);
        $seat = $this->seatByColor($players, $seatColor->value);
        if ($seat === null || $this->seatHasIdentity($seat)) {
            throw new ApiException(409, 'seat_unavailable', 'That backgammon seat has already been claimed.');
        }

        $rawToken = self::token();
        $expiresAt = gmdate(DATE_ATOM, time() + self::INVITE_TTL_SECONDS);
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO backgammon_game_links
                (game_id, token_hash, seat_color, created_by_player_id, expires_at)
            VALUES
                (:game_id, :token_hash, :seat_color, :created_by_player_id, :expires_at)
            RETURNING seat_color, expires_at
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'token_hash' => $this->tokenHash($rawToken),
            'seat_color' => $seatColor->value,
            'created_by_player_id' => $creatorSeat['id'],
            'expires_at' => $expiresAt,
        ]);
        $link = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new \RuntimeException('The backgammon invitation could not be created.');
        }

        return [
            'type' => 'play',
            'seat_color' => (string) $link['seat_color'],
            'url' => '/backgammon/?join=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'expires_at' => $link['expires_at'] !== null ? (string) $link['expires_at'] : null,
        ];
    }

    /** @param array<string, mixed> $seat @return array<string, mixed> */
    private function createRecoveryLink(string $publicId, array $seat): array
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE backgammon_game_players
            SET recovery_token_hash = :token_hash
            WHERE id = :id
        SQL);
        $statement->execute([
            'token_hash' => $this->tokenHash($rawToken),
            'id' => $seat['id'],
        ]);

        return $this->rejoinLink($publicId, $rawToken, (string) $seat['color']);
    }

    /** @return array<string, mixed> */
    private function rejoinLink(string $publicId, string $rawToken, string $seatColor): array
    {
        return [
            'url' => '/backgammon/game.php?id=' . rawurlencode($publicId) . '&rejoin=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'game_public_id' => $publicId,
            'seat_color' => $seatColor,
        ];
    }

    /**
     * @param list<array<string, mixed>> $players
     * @param list<array<string, mixed>> $turns
     * @return array<string, mixed>
     */
    private function presentGame(
        array $game,
        array $players,
        array $turns,
        array $identity,
        bool $includePosition,
        bool $includeLegalSteps,
        bool $includeTurns,
    ): array {
        $viewerSeat = $this->ownedSeat($players, $identity);
        $viewerColor = $viewerSeat !== null ? (string) $viewerSeat['color'] : null;
        $backgammon = null;
        $board = Board::initial();
        if ($game['state'] !== null) {
            $backgammon = BackgammonGame::fromState($this->decodeJson($game['state']));
            $board = $backgammon->board();
        }
        $controlsTurn = (string) $game['status'] === 'active'
            && $backgammon !== null
            && $viewerColor === $backgammon->sideToMove()->value;

        $result = [
            'id' => (string) $game['public_id'],
            'status' => (string) $game['status'],
            'state_version' => (int) $game['state_version'],
            'side_to_move' => $backgammon?->sideToMove()->value,
            'phase' => $backgammon?->phase(),
            'turn_number' => $backgammon?->turnNumber() ?? 0,
            'opening_roll' => $backgammon?->toState()['opening_roll'] ?? null,
            'pip_counts' => [
                'white' => $board->pipCount(Color::White),
                'black' => $board->pipCount(Color::Black),
            ],
            'winner_color' => $game['winner_color'] !== null ? (string) $game['winner_color'] : null,
            'termination' => $game['termination'] !== null ? (string) $game['termination'] : null,
            'win_type' => $game['win_type'] !== null ? (string) $game['win_type'] : null,
            'created_at' => (string) $game['created_at'],
            'updated_at' => (string) $game['updated_at'],
            'finished_at' => $game['finished_at'] !== null ? (string) $game['finished_at'] : null,
            'players' => array_map(fn (array $player): array => [
                'color' => (string) $player['color'],
                'display_name' => (string) $player['display_name'],
                'claimed' => $this->seatHasIdentity($player),
                'viewer_controls_seat' => $this->identityOwnsSeat($player, $identity),
            ], $players),
            'viewer' => [
                'seat_color' => $viewerColor,
                'owns_seat' => $viewerSeat !== null,
                'controls_current_turn' => $controlsTurn,
            ],
            'can_undo' => $controlsTurn && $backgammon !== null && $backgammon->canUndo(),
            'can_end_turn' => $controlsTurn && $backgammon !== null && $backgammon->canEndTurn(),
        ];

        if ($includePosition) {
            $state = $backgammon?->toState();
            $result['board'] = $board->toArray();
            $result['turn'] = $state['turn'] ?? null;
            $result['last_turn'] = $backgammon?->lastTurn();
            if ($includeLegalSteps) {
                $result['legal_steps'] = $controlsTurn && $backgammon !== null
                    ? array_map(static fn (Step $step): array => $step->toArray(), $backgammon->legalSteps())
                    : [];
            }
            if ($includeTurns) {
                $result['turns'] = $turns;
            }
        }

        return $result;
    }

    /** @return array{user_id: ?string, guest_profile_id: ?string, display_name: string} */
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

        throw new ApiException(401, 'identity_required', 'A user or guest identity is required for backgammon.');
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

    /** @param list<array<string, mixed>> $players */
    private function seatByColor(array $players, string $color): ?array
    {
        foreach ($players as $player) {
            if ((string) $player['color'] === $color) {
                return $player;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $players */
    private function firstEmptySeat(array $players): ?array
    {
        foreach ($players as $player) {
            if (!$this->seatHasIdentity($player)) {
                return $player;
            }
        }

        return null;
    }

    private function point(mixed $value, string $name, string $special): int|string
    {
        if ($value === $special) {
            return $special;
        }
        if (!is_int($value) || $value < 1 || $value > 24) {
            throw new ApiException(422, 'validation_failed', "{$name} must be a point from 1 through 24 or {$special}.");
        }

        return $value;
    }

    private function die(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > 6) {
            throw new ApiException(422, 'validation_failed', 'die must be an integer from 1 through 6.');
        }

        return $value;
    }

    private function ruleError(BackgammonRuleException $error): ApiException
    {
        return match ($error->ruleCode()) {
            'not_your_turn' => new ApiException(409, 'not_your_turn', $error->getMessage()),
            'game_finished' => new ApiException(409, 'game_not_active', $error->getMessage()),
            default => new ApiException(422, 'illegal_move', $error->getMessage(), ['rule' => $error->ruleCode()]),
        };
    }

    /** @return array<string, mixed> */
    private function normalizedState(BackgammonGame $backgammon): array
    {
        $state = $backgammon->toState();
        $state['termination'] = $this->normalizedTermination($backgammon->termination());

        return $state;
    }

    private function normalizedTermination(?string $termination): ?string
    {
        return $termination === 'resignation' ? 'resigned' : $termination;
    }

    /** @return array<string, mixed> */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stored backgammon JSON is not an object.');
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

    /** @param list<mixed> $values @return array{0: list<string>, 1: array<string, mixed>} */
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

    private function timestamp(DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d\TH:i:s.uP');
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
