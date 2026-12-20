<?php

declare(strict_types=1);

namespace Wowie\Api\Checkers;

use DateTimeImmutable;
use PDO;
use Throwable;
use Wowie\Api\ApiException;

final class CheckersRepository
{
    private const INVITE_TTL_SECONDS = 30 * 86400;
    private const UUID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, mixed> */
    public function createGame(array $input, array $identity): array
    {
        $requestedColor = $input['creator_color'] ?? 'black';
        if (!is_string($requestedColor) || !in_array(strtolower(trim($requestedColor)), ['black', 'red', 'random'], true)) {
            throw new ApiException(422, 'validation_failed', 'creator_color must be black, red or random.');
        }
        $requestedColor = strtolower(trim($requestedColor));
        $creatorColor = $requestedColor === 'random'
            ? (random_int(0, 1) === 0 ? Color::Black : Color::Red)
            : Color::from($requestedColor);
        $opponentColor = $creatorColor->opponent();
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($creatorColor, $opponentColor, $actor, $identity): array {
            $publicId = self::uuid();
            $gameState = CheckersGame::start()->toState();
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO checkers_games (public_id, status, state, state_version)
                VALUES (:public_id, 'waiting', CAST(:state AS jsonb), 0)
                RETURNING *
            SQL);
            $statement->execute([
                'public_id' => $publicId,
                'state' => $this->encodeJson($gameState),
            ]);
            $game = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The checkers game could not be created.');
            }

            $gameId = (string) $game['id'];
            $creatorSeat = $this->insertPlayer($gameId, $creatorColor, $actor);
            $this->insertPlayer($gameId, $opponentColor, [
                'user_id' => null,
                'guest_profile_id' => null,
                'display_name' => 'Open ' . ucfirst($opponentColor->value),
            ]);
            $rejoinLink = $this->createRecoveryLink($publicId, $creatorSeat);
            $inviteLink = $this->createStoredLink(
                $gameId,
                $creatorSeat,
                'play',
                $opponentColor,
                self::INVITE_TTL_SECONDS,
            );

            $result = $this->presentGame($game, $this->loadPlayers($gameId), [], $identity, true, true);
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
            FROM checkers_games g
            WHERE EXISTS (
                SELECT 1
                FROM checkers_game_players p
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

        $gameIds = array_map(static fn (array $game): string => (string) $game['id'], $games);
        $playersByGame = $this->loadPlayersForGames($gameIds);
        $result = [];
        foreach ($games as $game) {
            $gameId = (string) $game['id'];
            $result[] = $this->presentGame($game, $playersByGame[$gameId] ?? [], [], $identity, false, false);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function findGame(string $publicId, array $identity, ?int $sinceVersion = null): array
    {
        $game = $this->loadGame($publicId);
        $unchanged = $sinceVersion !== null && $sinceVersion === (int) $game['state_version'];
        $moves = $unchanged ? [] : $this->loadMoves((string) $game['id']);

        return $this->presentGame(
            $game,
            $this->loadPlayers((string) $game['id']),
            $moves,
            $identity,
            !$unchanged,
            !$unchanged,
            $unchanged,
        );
    }

    /** @return array<string, mixed> */
    public function submitMove(string $publicId, array $input, array $identity): array
    {
        $path = $input['path'] ?? null;
        if (!is_array($path) || !array_is_list($path) || count($path) < 2) {
            throw new ApiException(422, 'validation_failed', 'path must be a list containing at least two board squares.');
        }
        foreach ($path as $square) {
            if (!is_string($square) || preg_match('/^[a-h][1-8]$/', $square) !== 1) {
                throw new ApiException(422, 'validation_failed', 'Every path entry must be a board square such as c3.');
            }
        }
        $expectedVersion = $input['expected_version'] ?? null;
        if ($expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
            throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
        }

        return $this->transaction(function () use ($publicId, $path, $expectedVersion, $identity): array {
            [$game, $players, $seat] = $this->lockForSeat($publicId, $identity);
            $this->assertActive($game, 'Moves are only allowed while the checkers game is active.');
            if ($expectedVersion !== null && $expectedVersion !== (int) $game['state_version']) {
                throw new ApiException(409, 'state_conflict', 'The checkers game state has changed.');
            }

            $checkers = $this->decodeGame($game);
            $stateBefore = $checkers->toState();
            $move = $this->ruled(fn (): Move => $checkers->play(Color::from((string) $seat['color']), $path));
            $nextPly = $checkers->ply();

            $moveStatement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO checkers_game_moves (game_id, ply, color, move, state_before)
                VALUES (:game_id, :ply, :color, CAST(:move AS jsonb), CAST(:state_before AS jsonb))
            SQL);
            $moveStatement->execute([
                'game_id' => $game['id'],
                'ply' => $nextPly,
                'color' => $move->color->value,
                'move' => $this->encodeJson($move->toArray()),
                'state_before' => $this->encodeJson($stateBefore),
            ]);

            $now = new DateTimeImmutable('now');
            $clock = PlayClock::fromGame($game, Color::from((string) $stateBefore['side_to_move']), $now);
            $updated = $this->persistGameState($game, $checkers, $clock, $now);

            return $this->presentGame(
                $updated,
                $players,
                $this->loadMoves((string) $game['id']),
                $identity,
                true,
                true,
            );
        });
    }

    /** @return array<string, mixed> */
    public function resign(string $publicId, array $identity): array
    {
        return $this->transaction(function () use ($publicId, $identity): array {
            [$game, $players, $seat] = $this->lockForSeat($publicId, $identity);
            $this->assertActive($game, 'Only an active checkers game can be resigned.');
            $checkers = $this->decodeGame($game);
            $sideToMove = $checkers->sideToMove();
            $this->ruled(function () use ($checkers, $seat): Move|null {
                $checkers->resign(Color::from((string) $seat['color']));
                return null;
            });
            $now = new DateTimeImmutable('now');
            $clock = PlayClock::fromGame($game, $sideToMove, $now);
            $updated = $this->persistGameState($game, $checkers, $clock, $now);

            return $this->presentGame(
                $updated,
                $players,
                $this->loadMoves((string) $game['id']),
                $identity,
                true,
                true,
            );
        });
    }

    /** @return array<string, mixed> */
    public function requestTakeback(string $publicId, array $identity): array
    {
        return $this->transaction(function () use ($publicId, $identity): array {
            [$game, $players, $seat] = $this->lockForSeat($publicId, $identity);
            $this->assertTakebackAvailable($game);
            $requester = $game['takeback_color'] !== null ? (string) $game['takeback_color'] : null;
            if ($requester === null) {
                $statement = $this->pdo->prepare(<<<'SQL'
                    UPDATE checkers_games
                    SET takeback_color = :color,
                        takeback_requested_at = now(),
                        state_version = state_version + 1,
                        updated_at = now()
                    WHERE id = :id
                    RETURNING *
                SQL);
                $statement->execute(['color' => $seat['color'], 'id' => $game['id']]);
                $updated = $statement->fetch(PDO::FETCH_ASSOC);
                if (!is_array($updated)) {
                    throw new \RuntimeException('The checkers takeback request could not be saved.');
                }
            } elseif ($requester === (string) $seat['color']) {
                throw new ApiException(409, 'takeback_already_requested', 'That player has already requested a takeback.');
            } else {
                $updated = $this->acceptTakeback($game);
            }

            return $this->presentGame(
                $updated,
                $players,
                $this->loadMoves((string) $game['id']),
                $identity,
                true,
                true,
            );
        });
    }

    /** @return array<string, mixed> */
    public function cancelTakeback(string $publicId, array $identity): array
    {
        return $this->transaction(function () use ($publicId, $identity): array {
            [$game, $players] = $this->lockForSeat($publicId, $identity);
            $this->assertTakebackAvailable($game);
            $updated = $game;
            if ($game['takeback_color'] !== null) {
                $statement = $this->pdo->prepare(<<<'SQL'
                    UPDATE checkers_games
                    SET takeback_color = NULL,
                        takeback_requested_at = NULL,
                        state_version = state_version + 1,
                        updated_at = now()
                    WHERE id = :id
                    RETURNING *
                SQL);
                $statement->execute(['id' => $game['id']]);
                $updated = $statement->fetch(PDO::FETCH_ASSOC);
                if (!is_array($updated)) {
                    throw new \RuntimeException('The checkers takeback request could not be cancelled.');
                }
            }

            return $this->presentGame(
                $updated,
                $players,
                $this->loadMoves((string) $game['id']),
                $identity,
                true,
                true,
            );
        });
    }

    /** @return array<string, mixed> */
    public function createLink(string $publicId, array $input, array $identity): array
    {
        [$type, $expiresIn] = $this->normalizeLinkInput($input);

        return $this->transaction(function () use ($publicId, $identity, $type, $expiresIn): array {
            $game = $this->loadGame($publicId, true);
            if (!in_array((string) $game['status'], ['waiting', 'active'], true)) {
                throw new ApiException(409, 'game_finished', 'Finished checkers games cannot issue new links.');
            }
            $players = $this->loadPlayers((string) $game['id'], true);
            $creatorSeat = $this->ownedSeat($players, $identity);
            if ($creatorSeat === null) {
                throw new ApiException(403, 'seat_required', 'Only a seated player can create checkers links.');
            }
            $seatColor = null;
            if ($type === 'play') {
                $openSeat = $this->firstEmptySeat($players);
                if ($openSeat === null) {
                    throw new ApiException(409, 'seat_unavailable', 'This checkers game has no open seat.');
                }
                $seatColor = Color::from((string) $openSeat['color']);
            }

            return $this->createStoredLink((string) $game['id'], $creatorSeat, $type, $seatColor, $expiresIn);
        });
    }

    /** @return array<string, mixed> */
    public function claimLink(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '' || strlen($rawToken) > 512) {
            throw new ApiException(404, 'link_not_found', 'That checkers link does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT l.*, g.public_id, g.status
                FROM checkers_game_links l
                JOIN checkers_games g ON g.id = l.game_id
                WHERE l.token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF l, g
            SQL);
            $statement->execute(['token_hash' => hash('sha256', $rawToken)]);
            $link = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($link)) {
                throw new ApiException(404, 'link_not_found', 'That checkers link does not exist.');
            }
            if ($link['revoked_at'] !== null) {
                throw new ApiException(409, 'link_revoked', 'That checkers link has been revoked.');
            }
            if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
                throw new ApiException(410, 'link_expired', 'That checkers link has expired.');
            }
            if (!in_array((string) $link['status'], ['waiting', 'active'], true)) {
                throw new ApiException(409, 'game_finished', 'That checkers link belongs to a finished game.');
            }

            $game = $this->loadGame((string) $link['public_id'], true);
            $players = $this->loadPlayers((string) $link['game_id'], true);
            if ((string) $link['link_type'] === 'spectate') {
                return $this->presentGame(
                    $game,
                    $players,
                    $this->loadMoves((string) $game['id']),
                    $identity,
                    true,
                    true,
                );
            }
            if ($link['claimed_at'] !== null || $link['claimed_by_player_id'] !== null) {
                throw new ApiException(409, 'link_already_claimed', 'That checkers play link has already been claimed.');
            }
            if ($this->ownedSeat($players, $identity) !== null) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a seat in this game.');
            }

            $seat = $link['seat_color'] !== null ? $this->seatByColor($players, (string) $link['seat_color']) : null;
            if ($seat === null || $this->seatHasIdentity($seat)) {
                throw new ApiException(409, 'seat_unavailable', 'That checkers seat has already been claimed.');
            }
            $seatStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE checkers_game_players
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
                throw new ApiException(409, 'seat_unavailable', 'That checkers seat has already been claimed.');
            }

            $claimStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE checkers_game_links
                SET claimed_by_player_id = :player_id,
                    claimed_at = now()
                WHERE id = :id
            SQL);
            $claimStatement->execute(['player_id' => $seat['id'], 'id' => $link['id']]);
            $rejoinLink = $this->createRecoveryLink((string) $link['public_id'], $seat);

            $gameStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE checkers_games
                SET status = 'active',
                    clock_turn_started_at = CASE WHEN status = 'waiting' THEN now() ELSE clock_turn_started_at END,
                    state_version = state_version + 1,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $gameStatement->execute(['id' => $link['game_id']]);
            $updated = $gameStatement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new \RuntimeException('The claimed checkers game could not be activated.');
            }
            $players = $this->loadPlayers((string) $link['game_id']);
            $result = $this->presentGame($updated, $players, $this->loadMoves((string) $link['game_id']), $identity, true, true);
            $result['rejoin_link'] = $rejoinLink;

            return $result;
        });
    }

    /** @return array<string, mixed> */
    public function rejoinSeat(string $rawToken, array $identity, ?string $expectedPublicId = null): array
    {
        $rawToken = trim($rawToken);
        if (preg_match('/^[A-Za-z0-9_-]{20,512}$/', $rawToken) !== 1) {
            throw new ApiException(404, 'rejoin_not_found', 'That checkers rejoin link does not exist.');
        }
        if ($expectedPublicId !== null && trim($expectedPublicId) !== '' && preg_match(self::UUID_PATTERN, $expectedPublicId) !== 1) {
            throw new ApiException(409, 'rejoin_game_mismatch', 'That checkers rejoin link belongs to a different game.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $expectedPublicId, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT p.*, g.public_id
                FROM checkers_game_players p
                JOIN checkers_games g ON g.id = p.game_id
                WHERE p.recovery_token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF p, g
            SQL);
            $statement->execute(['token_hash' => hash('sha256', $rawToken)]);
            $seat = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($seat)) {
                throw new ApiException(404, 'rejoin_not_found', 'That checkers rejoin link does not exist.');
            }
            $publicId = (string) $seat['public_id'];
            if ($expectedPublicId !== null && trim($expectedPublicId) !== '' && strtolower(trim($expectedPublicId)) !== strtolower($publicId)) {
                throw new ApiException(409, 'rejoin_game_mismatch', 'That checkers rejoin link belongs to a different game.');
            }

            $players = $this->loadPlayers((string) $seat['game_id'], true);
            $owned = $this->ownedSeat($players, $identity);
            if ($owned !== null && (string) $owned['id'] !== (string) $seat['id']) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a different seat in this game.');
            }

            $updateSeat = $this->pdo->prepare(<<<'SQL'
                UPDATE checkers_game_players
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
                UPDATE checkers_games
                SET state_version = state_version + 1,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $updateGame->execute(['id' => $seat['game_id']]);
            $game = $updateGame->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The rejoined checkers game could not be updated.');
            }

            $result = $this->presentGame(
                $game,
                $this->loadPlayers((string) $seat['game_id']),
                $this->loadMoves((string) $seat['game_id']),
                $identity,
                true,
                true,
            );
            $result['rejoin_link'] = $this->rejoinLink($publicId, $rawToken, (string) $seat['color']);

            return $result;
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
                FROM checkers_games g
                WHERE EXISTS (
                    SELECT 1
                    FROM checkers_game_players p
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
                $update = $this->pdo->prepare(sprintf(
                    'UPDATE checkers_games SET state_version = state_version + 1, updated_at = now() WHERE id IN (%s)',
                    implode(', ', $placeholders),
                ));
                foreach ($params as $placeholder => $id) {
                    $update->bindValue($placeholder, $id, PDO::PARAM_STR);
                }
                $update->execute();
            }

            $statement = $this->pdo->prepare(<<<'SQL'
                UPDATE checkers_game_players
                SET display_name = :display_name
                WHERE guest_profile_id = :guest_profile_id
            SQL);
            $statement->execute(['display_name' => $displayName, 'guest_profile_id' => $guestProfileId]);

            return [];
        });
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array<string, mixed>} */
    private function lockForSeat(string $publicId, array $identity): array
    {
        $game = $this->loadGame($publicId, true);
        $players = $this->loadPlayers((string) $game['id'], true);
        $seat = $this->ownedSeat($players, $identity);
        if ($seat === null) {
            throw new ApiException(403, 'seat_required', 'A seat in this checkers game is required.');
        }

        return [$game, $players, $seat];
    }

    /** @param callable(): Move|null $operation */
    private function ruled(callable $operation): Move|null
    {
        try {
            return $operation();
        } catch (CheckersRuleException $error) {
            throw match ($error->ruleCode()) {
                'not_your_turn' => new ApiException(409, 'not_your_turn', $error->getMessage()),
                'game_finished' => new ApiException(409, 'game_not_active', $error->getMessage()),
                default => new ApiException(422, 'illegal_move', $error->getMessage(), ['rule' => $error->ruleCode()]),
            };
        }
    }

    /** @param array<string, mixed> $game */
    private function assertActive(array $game, string $message): void
    {
        if ((string) $game['status'] !== 'active') {
            throw new ApiException(409, 'game_not_active', $message);
        }
    }

    /** @param array<string, mixed> $game */
    private function assertTakebackAvailable(array $game): void
    {
        $this->assertActive($game, 'Takebacks are only available while the checkers game is active.');
        if ($this->decodeGame($game)->ply() <= 0) {
            throw new ApiException(409, 'takeback_unavailable', 'There is no move to take back in this game.');
        }
    }

    /** @param array<string, mixed> $game @return array<string, mixed> */
    private function acceptTakeback(array $game): array
    {
        $moveStatement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM checkers_game_moves
            WHERE game_id = :game_id
            ORDER BY ply DESC
            LIMIT 1
            FOR UPDATE
        SQL);
        $moveStatement->execute(['game_id' => $game['id']]);
        $move = $moveStatement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($move)) {
            throw new ApiException(409, 'takeback_unavailable', 'There is no move to take back in this game.');
        }
        $stateBefore = $this->decodeJson($move['state_before']);
        $restored = CheckersGame::fromState($stateBefore);
        $current = $this->decodeGame($game);
        $now = new DateTimeImmutable('now');
        $clock = PlayClock::fromGame($game, $current->sideToMove(), $now);

        $delete = $this->pdo->prepare('DELETE FROM checkers_game_moves WHERE id = :id');
        $delete->execute(['id' => $move['id']]);
        if ($delete->rowCount() !== 1) {
            throw new \RuntimeException('The latest checkers move could not be removed.');
        }

        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE checkers_games
            SET state = CAST(:state AS jsonb),
                status = 'active',
                winner_color = NULL,
                termination = NULL,
                black_clock_ms = :black_clock_ms,
                red_clock_ms = :red_clock_ms,
                clock_turn_started_at = :clock_turn_started_at,
                takeback_color = NULL,
                takeback_requested_at = NULL,
                finished_at = NULL,
                state_version = state_version + 1,
                updated_at = now()
            WHERE id = :id
            RETURNING *
        SQL);
        $statement->execute([
            'state' => $this->encodeJson($restored->toState()),
            'black_clock_ms' => $clock->blackMilliseconds,
            'red_clock_ms' => $clock->redMilliseconds,
            'clock_turn_started_at' => $this->timestamp($now),
            'id' => $game['id'],
        ]);
        $updated = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($updated)) {
            throw new \RuntimeException('The checkers takeback could not be applied.');
        }

        return $updated;
    }

    /** @param array<string, mixed> $game @return array<string, mixed> */
    private function persistGameState(array $game, CheckersGame $checkers, PlayClock $clock, DateTimeImmutable $now): array
    {
        $finished = $checkers->isFinished();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE checkers_games
            SET state = CAST(:state AS jsonb),
                status = :status,
                winner_color = :winner_color,
                termination = :termination,
                black_clock_ms = :black_clock_ms,
                red_clock_ms = :red_clock_ms,
                clock_turn_started_at = :clock_turn_started_at,
                takeback_color = NULL,
                takeback_requested_at = NULL,
                finished_at = CASE WHEN CAST(:finished AS integer) = 1 THEN COALESCE(finished_at, now()) ELSE NULL END,
                state_version = state_version + 1,
                updated_at = now()
            WHERE id = :id
            RETURNING *
        SQL);
        $statement->execute([
            'state' => $this->encodeJson($checkers->toState()),
            'status' => $finished ? 'finished' : 'active',
            'winner_color' => $checkers->winner()?->value,
            'termination' => $checkers->termination(),
            'black_clock_ms' => $clock->blackMilliseconds,
            'red_clock_ms' => $clock->redMilliseconds,
            'clock_turn_started_at' => $finished ? null : $this->timestamp($now),
            'finished' => $finished ? 1 : 0,
            'id' => $game['id'],
        ]);
        $updated = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($updated)) {
            throw new \RuntimeException('The checkers game state could not be saved.');
        }

        return $updated;
    }

    /** @return array<string, mixed> */
    private function loadGame(string $publicId, bool $lock = false): array
    {
        if (preg_match(self::UUID_PATTERN, $publicId) !== 1) {
            throw new ApiException(404, 'game_not_found', 'That checkers game does not exist.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM checkers_games WHERE public_id = :public_id' . ($lock ? ' FOR UPDATE' : ''),
        );
        $statement->execute(['public_id' => $publicId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new ApiException(404, 'game_not_found', 'That checkers game does not exist.');
        }

        return $game;
    }

    /** @return list<array<string, mixed>> */
    private function loadPlayers(string $gameId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM checkers_game_players
            WHERE game_id = :game_id
            ORDER BY CASE color WHEN 'black' THEN 0 ELSE 1 END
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
            FROM checkers_game_players
            WHERE game_id IN (%s)
            ORDER BY game_id, CASE color WHEN 'black' THEN 0 ELSE 1 END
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
    private function loadMoves(string $gameId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM checkers_game_moves WHERE game_id = :game_id ORDER BY ply');
        $statement->execute(['game_id' => $gameId]);
        $moves = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $move = Move::fromArray($this->decodeJson($row['move']))->toArray();
            $move['ply'] = (int) $row['ply'];
            $move['played_at'] = (string) $row['played_at'];
            $moves[] = $move;
        }

        return $moves;
    }

    /** @param array{user_id: ?string, guest_profile_id: ?string, display_name: string} $actor @return array<string, mixed> */
    private function insertPlayer(string $gameId, Color $color, array $actor): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO checkers_game_players (game_id, color, user_id, guest_profile_id, display_name, joined_at)
            VALUES (:game_id, :color, :user_id, :guest_profile_id, :display_name, :joined_at)
            RETURNING *
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'color' => $color->value,
            'user_id' => $actor['user_id'],
            'guest_profile_id' => $actor['guest_profile_id'],
            'display_name' => $actor['display_name'],
            'joined_at' => $actor['user_id'] !== null || $actor['guest_profile_id'] !== null ? $this->timestamp(new DateTimeImmutable('now')) : null,
        ]);
        $seat = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($seat)) {
            throw new \RuntimeException('The checkers player seat could not be created.');
        }

        return $seat;
    }

    /** @param array<string, mixed> $creatorSeat @return array<string, mixed> */
    private function createStoredLink(
        string $gameId,
        array $creatorSeat,
        string $type,
        ?Color $seatColor,
        ?int $expiresIn,
    ): array {
        if ($type === 'play') {
            $players = $this->loadPlayers($gameId);
            $seat = $seatColor !== null ? $this->seatByColor($players, $seatColor->value) : null;
            if ($seat === null || $this->seatHasIdentity($seat)) {
                throw new ApiException(409, 'seat_unavailable', 'That checkers seat has already been claimed.');
            }
        }
        $rawToken = self::token();
        $expiresAt = $expiresIn !== null ? gmdate(DATE_ATOM, time() + $expiresIn) : null;
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO checkers_game_links (game_id, token_hash, link_type, seat_color, created_by_player_id, expires_at)
            VALUES (:game_id, :token_hash, :link_type, :seat_color, :created_by_player_id, :expires_at)
            RETURNING link_type, seat_color, expires_at
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'token_hash' => hash('sha256', $rawToken),
            'link_type' => $type,
            'seat_color' => $seatColor?->value,
            'created_by_player_id' => $creatorSeat['id'],
            'expires_at' => $expiresAt,
        ]);
        $link = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new \RuntimeException('The checkers link could not be created.');
        }

        return [
            'type' => (string) $link['link_type'],
            'seat_color' => $link['seat_color'] !== null ? (string) $link['seat_color'] : null,
            'url' => '/checkers/?join=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'expires_at' => $link['expires_at'] !== null ? (string) $link['expires_at'] : null,
        ];
    }

    /** @param array<string, mixed> $seat @return array<string, mixed> */
    private function createRecoveryLink(string $publicId, array $seat): array
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE checkers_game_players
            SET recovery_token_hash = :token_hash
            WHERE id = :id
        SQL);
        $statement->execute(['token_hash' => hash('sha256', $rawToken), 'id' => $seat['id']]);

        return $this->rejoinLink($publicId, $rawToken, (string) $seat['color']);
    }

    /** @return array<string, mixed> */
    private function rejoinLink(string $publicId, string $rawToken, string $seatColor): array
    {
        return [
            'url' => '/checkers/game.php?id=' . rawurlencode($publicId) . '&rejoin=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'game_public_id' => $publicId,
            'seat_color' => $seatColor,
        ];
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

        throw new ApiException(401, 'identity_required', 'A user or guest identity is required for checkers.');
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

    /** @return array{0: string, 1: ?int} */
    private function normalizeLinkInput(array $input): array
    {
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        if (!in_array($type, ['play', 'spectate'], true)) {
            throw new ApiException(422, 'validation_failed', 'type must be play or spectate.');
        }
        $expiresIn = $input['expires_in_seconds'] ?? null;
        if ($expiresIn !== null) {
            if (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > 2_592_000) {
                throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
            }
        }

        return [$type, $expiresIn];
    }

    /**
     * @param list<array<string, mixed>> $players
     * @param list<array<string, mixed>> $moves
     * @return array<string, mixed>
     */
    private function presentGame(
        array $game,
        array $players,
        array $moves,
        array $identity,
        bool $includeMoveHistory,
        bool $includeLegalMoves,
        bool $omitPosition = false,
    ): array {
        $checkers = $this->decodeGame($game);
        $viewerSeat = $this->ownedSeat($players, $identity);
        $viewerColor = $viewerSeat !== null ? (string) $viewerSeat['color'] : null;
        $controlsTurn = (string) $game['status'] === 'active'
            && $viewerColor === $checkers->sideToMove()->value;
        $requestedColor = $game['takeback_color'] !== null ? (string) $game['takeback_color'] : null;
        $now = new DateTimeImmutable('now');

        $result = [
            'id' => (string) $game['public_id'],
            'status' => (string) $game['status'],
            'state_version' => (int) $game['state_version'],
            'current_ply' => $checkers->ply(),
            'side_to_move' => $checkers->sideToMove()->value,
            'winner_color' => $checkers->winner()?->value,
            'termination' => $checkers->termination(),
            'created_at' => (string) $game['created_at'],
            'updated_at' => (string) $game['updated_at'],
            'finished_at' => $game['finished_at'] !== null ? (string) $game['finished_at'] : null,
            'captured' => $checkers->capturedCounts(),
            'clock' => PlayClock::fromGame($game, $checkers->sideToMove(), $now)->toArray(),
            'takeback' => [
                'pending' => $requestedColor !== null,
                'requested_by_color' => $requestedColor,
                'requested_at' => $game['takeback_requested_at'] !== null ? (string) $game['takeback_requested_at'] : null,
                'viewer_requested' => $viewerColor !== null && $requestedColor === $viewerColor,
                'viewer_can_accept' => $viewerColor !== null && $requestedColor !== null && $requestedColor !== $viewerColor,
            ],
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
        ];

        if (!$omitPosition) {
            $result['board'] = ['pieces' => $checkers->board()->toArray()];
            $result['last_move'] = $checkers->lastMove()?->toArray();
            if ($includeLegalMoves) {
                $result['legal_moves'] = $controlsTurn
                    ? array_map(static fn (Move $move): array => $move->toArray(), $checkers->legalMoves())
                    : [];
            }
            if ($includeMoveHistory) {
                $result['moves'] = $moves;
            }
        }

        return $result;
    }

    private function decodeGame(array $game): CheckersGame
    {
        return CheckersGame::fromState($this->decodeJson($game['state'] ?? null));
    }

    /** @return array<string, mixed> */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stored checkers JSON is not an object.');
        }

        return $decoded;
    }

    private function encodeJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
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
