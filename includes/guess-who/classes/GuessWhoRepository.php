<?php

declare(strict_types=1);

namespace Wowie\Api\GuessWho;

use DateTimeImmutable;
use PDO;
use Throwable;
use Wowie\Api\ApiException;

final class GuessWhoRepository
{
    private const INVITE_TTL_SECONDS = 30 * 86400;
    private const UUID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string, mixed> */
    public function createGame(array $input, array $identity): array
    {
        $requestedColor = $input['creator_color'] ?? 'red';
        if (!is_string($requestedColor) || !in_array(strtolower(trim($requestedColor)), ['red', 'blue', 'random'], true)) {
            throw new ApiException(422, 'validation_failed', 'creator_color must be red, blue or random.');
        }
        $requestedColor = strtolower(trim($requestedColor));
        $creatorColor = $requestedColor === 'random'
            ? (random_int(0, 1) === 0 ? SeatColor::Red : SeatColor::Blue)
            : SeatColor::from($requestedColor);
        $opponentColor = $creatorColor->opponent();
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($creatorColor, $opponentColor, $actor, $identity): array {
            $publicId = self::uuid();
            $gameState = GuessWhoGame::deal()->toState();
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO guess_who_games (public_id, status, state, state_version)
                VALUES (:public_id, 'waiting', CAST(:state AS jsonb), 0)
                RETURNING *
            SQL);
            $statement->execute([
                'public_id' => $publicId,
                'state' => $this->encodeJson($gameState),
            ]);
            $game = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The Guess Who game could not be created.');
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

            $result = $this->presentGame($game, $this->loadPlayers($gameId), $identity, true);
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
            FROM guess_who_games g
            WHERE EXISTS (
                SELECT 1
                FROM guess_who_game_players p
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
            $result[] = $this->presentGame($game, $playersByGame[$gameId] ?? [], $identity, false);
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
            $identity,
            !$unchanged,
        );
    }

    /** @return array<string, mixed> */
    public function askQuestion(string $publicId, array $input, array $identity): array
    {
        $questionId = $input['question_id'] ?? null;
        if (!is_string($questionId) || trim($questionId) === '') {
            throw new ApiException(422, 'validation_failed', 'question_id must be a non-empty string.');
        }
        $expectedVersion = $this->expectedVersion($input);

        return $this->transaction(function () use ($publicId, $questionId, $expectedVersion, $identity): array {
            [$game, $players, $seat] = $this->lockForSeat($publicId, $identity);
            $this->assertActive($game, 'Questions are only allowed while the Guess Who game is active.');
            $this->assertExpectedVersion($game, $expectedVersion);
            $guessWho = $this->decodeGame($game);
            $this->ruled(fn (): Turn => $guessWho->ask(SeatColor::from((string) $seat['color']), trim($questionId)));
            $updated = $this->persistGameState($game, $guessWho);

            return $this->presentGame($updated, $players, $identity, true);
        });
    }

    /** @return array<string, mixed> */
    public function guessCharacter(string $publicId, array $input, array $identity): array
    {
        $characterId = $input['character_id'] ?? null;
        if (!is_string($characterId) || trim($characterId) === '') {
            throw new ApiException(422, 'validation_failed', 'character_id must be a non-empty string.');
        }
        $expectedVersion = $this->expectedVersion($input);

        return $this->transaction(function () use ($publicId, $characterId, $expectedVersion, $identity): array {
            [$game, $players, $seat] = $this->lockForSeat($publicId, $identity);
            $this->assertActive($game, 'Guesses are only allowed while the Guess Who game is active.');
            $this->assertExpectedVersion($game, $expectedVersion);
            $guessWho = $this->decodeGame($game);
            $this->ruled(fn (): Turn => $guessWho->guess(SeatColor::from((string) $seat['color']), trim($characterId)));
            $updated = $this->persistGameState($game, $guessWho);

            return $this->presentGame($updated, $players, $identity, true);
        });
    }

    /** @return array<string, mixed> */
    public function resign(string $publicId, array $identity): array
    {
        return $this->transaction(function () use ($publicId, $identity): array {
            [$game, $players, $seat] = $this->lockForSeat($publicId, $identity);
            $this->assertActive($game, 'Only an active Guess Who game can be resigned.');
            $guessWho = $this->decodeGame($game);
            $this->ruled(function () use ($guessWho, $seat) {
                $guessWho->resign(SeatColor::from((string) $seat['color']));
                return null;
            });
            $updated = $this->persistGameState($game, $guessWho);

            return $this->presentGame($updated, $players, $identity, true);
        });
    }

    /** @return array<string, mixed> */
    public function createLink(string $publicId, array $input, array $identity): array
    {
        [$type, $expiresIn] = $this->normalizeLinkInput($input);

        return $this->transaction(function () use ($publicId, $identity, $type, $expiresIn): array {
            $game = $this->loadGame($publicId, true);
            if (!in_array((string) $game['status'], ['waiting', 'active'], true)) {
                throw new ApiException(409, 'game_finished', 'Finished Guess Who games cannot issue new links.');
            }
            $players = $this->loadPlayers((string) $game['id'], true);
            $creatorSeat = $this->ownedSeat($players, $identity);
            if ($creatorSeat === null) {
                throw new ApiException(403, 'seat_required', 'Only a seated player can create Guess Who links.');
            }
            $seatColor = null;
            if ($type === 'play') {
                $openSeat = $this->firstEmptySeat($players);
                if ($openSeat === null) {
                    throw new ApiException(409, 'seat_unavailable', 'This Guess Who game has no open seat.');
                }
                $seatColor = SeatColor::from((string) $openSeat['color']);
            }

            return $this->createStoredLink((string) $game['id'], $creatorSeat, $type, $seatColor, $expiresIn);
        });
    }

    /** @return array<string, mixed> */
    public function claimLink(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '' || strlen($rawToken) > 512) {
            throw new ApiException(404, 'link_not_found', 'That Guess Who link does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT l.*, g.public_id, g.status
                FROM guess_who_game_links l
                JOIN guess_who_games g ON g.id = l.game_id
                WHERE l.token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF l, g
            SQL);
            $statement->execute(['token_hash' => hash('sha256', $rawToken)]);
            $link = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($link)) {
                throw new ApiException(404, 'link_not_found', 'That Guess Who link does not exist.');
            }
            if ($link['revoked_at'] !== null) {
                throw new ApiException(409, 'link_revoked', 'That Guess Who link has been revoked.');
            }
            if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
                throw new ApiException(410, 'link_expired', 'That Guess Who link has expired.');
            }
            if (!in_array((string) $link['status'], ['waiting', 'active'], true)) {
                throw new ApiException(409, 'game_finished', 'That Guess Who link belongs to a finished game.');
            }

            $game = $this->loadGame((string) $link['public_id'], true);
            $players = $this->loadPlayers((string) $link['game_id'], true);
            if ((string) $link['link_type'] === 'spectate') {
                return $this->presentGame($game, $players, $identity, true);
            }
            if ($link['claimed_at'] !== null || $link['claimed_by_player_id'] !== null) {
                throw new ApiException(409, 'link_already_claimed', 'That Guess Who play link has already been claimed.');
            }
            if ($this->ownedSeat($players, $identity) !== null) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a seat in this game.');
            }

            $seat = $link['seat_color'] !== null ? $this->seatByColor($players, (string) $link['seat_color']) : null;
            if ($seat === null || $this->seatHasIdentity($seat)) {
                throw new ApiException(409, 'seat_unavailable', 'That Guess Who seat has already been claimed.');
            }
            $seatStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE guess_who_game_players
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
                throw new ApiException(409, 'seat_unavailable', 'That Guess Who seat has already been claimed.');
            }

            $claimStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE guess_who_game_links
                SET claimed_by_player_id = :player_id,
                    claimed_at = now()
                WHERE id = :id
            SQL);
            $claimStatement->execute(['player_id' => $seat['id'], 'id' => $link['id']]);
            $rejoinLink = $this->createRecoveryLink((string) $link['public_id'], $seat);

            $gameStatement = $this->pdo->prepare(<<<'SQL'
                UPDATE guess_who_games
                SET status = 'active',
                    state_version = state_version + 1,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $gameStatement->execute(['id' => $link['game_id']]);
            $updated = $gameStatement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new \RuntimeException('The claimed Guess Who game could not be activated.');
            }
            $result = $this->presentGame(
                $updated,
                $this->loadPlayers((string) $link['game_id']),
                $identity,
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
        if (preg_match('/^[A-Za-z0-9_-]{20,512}$/', $rawToken) !== 1) {
            throw new ApiException(404, 'rejoin_not_found', 'That Guess Who rejoin link does not exist.');
        }
        if ($expectedPublicId !== null && trim($expectedPublicId) !== '' && preg_match(self::UUID_PATTERN, $expectedPublicId) !== 1) {
            throw new ApiException(409, 'rejoin_game_mismatch', 'That Guess Who rejoin link belongs to a different game.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $expectedPublicId, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT p.*, g.public_id
                FROM guess_who_game_players p
                JOIN guess_who_games g ON g.id = p.game_id
                WHERE p.recovery_token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF p, g
            SQL);
            $statement->execute(['token_hash' => hash('sha256', $rawToken)]);
            $seat = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($seat)) {
                throw new ApiException(404, 'rejoin_not_found', 'That Guess Who rejoin link does not exist.');
            }
            $publicId = (string) $seat['public_id'];
            if ($expectedPublicId !== null && trim($expectedPublicId) !== '' && strtolower(trim($expectedPublicId)) !== strtolower($publicId)) {
                throw new ApiException(409, 'rejoin_game_mismatch', 'That Guess Who rejoin link belongs to a different game.');
            }

            $players = $this->loadPlayers((string) $seat['game_id'], true);
            $owned = $this->ownedSeat($players, $identity);
            if ($owned !== null && (string) $owned['id'] !== (string) $seat['id']) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a different seat in this game.');
            }

            $updateSeat = $this->pdo->prepare(<<<'SQL'
                UPDATE guess_who_game_players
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
                UPDATE guess_who_games
                SET state_version = state_version + 1,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $updateGame->execute(['id' => $seat['game_id']]);
            $game = $updateGame->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The rejoined Guess Who game could not be updated.');
            }

            $result = $this->presentGame(
                $game,
                $this->loadPlayers((string) $seat['game_id']),
                $identity,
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
                FROM guess_who_games g
                WHERE EXISTS (
                    SELECT 1
                    FROM guess_who_game_players p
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
                    'UPDATE guess_who_games SET state_version = state_version + 1, updated_at = now() WHERE id IN (%s)',
                    implode(', ', $placeholders),
                ));
                foreach ($params as $placeholder => $id) {
                    $update->bindValue($placeholder, $id, PDO::PARAM_STR);
                }
                $update->execute();
            }

            $statement = $this->pdo->prepare(<<<'SQL'
                UPDATE guess_who_game_players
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
            throw new ApiException(403, 'seat_required', 'A seat in this Guess Who game is required.');
        }

        return [$game, $players, $seat];
    }

    private function expectedVersion(array $input): ?int
    {
        $expectedVersion = $input['expected_version'] ?? null;
        if ($expectedVersion !== null && (!is_int($expectedVersion) || $expectedVersion < 0)) {
            throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
        }

        return $expectedVersion;
    }

    /** @param array<string, mixed> $game */
    private function assertExpectedVersion(array $game, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $expectedVersion !== (int) $game['state_version']) {
            throw new ApiException(409, 'state_conflict', 'The Guess Who game state has changed.');
        }
    }

    private function ruled(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (GuessWhoRuleException $error) {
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

    /** @param array<string, mixed> $game @return array<string, mixed> */
    private function persistGameState(array $game, GuessWhoGame $guessWho): array
    {
        $finished = $guessWho->isFinished();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE guess_who_games
            SET state = CAST(:state AS jsonb),
                status = :status,
                winner_color = :winner_color,
                termination = :termination,
                finished_at = CASE WHEN CAST(:finished AS integer) = 1 THEN COALESCE(finished_at, now()) ELSE NULL END,
                state_version = state_version + 1,
                updated_at = now()
            WHERE id = :id
            RETURNING *
        SQL);
        $statement->execute([
            'state' => $this->encodeJson($guessWho->toState()),
            'status' => $finished ? 'finished' : 'active',
            'winner_color' => $guessWho->winner()?->value,
            'termination' => $guessWho->termination(),
            'finished' => $finished ? 1 : 0,
            'id' => $game['id'],
        ]);
        $updated = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($updated)) {
            throw new \RuntimeException('The Guess Who game state could not be saved.');
        }

        return $updated;
    }

    /** @return array<string, mixed> */
    private function loadGame(string $publicId, bool $lock = false): array
    {
        if (preg_match(self::UUID_PATTERN, $publicId) !== 1) {
            throw new ApiException(404, 'game_not_found', 'That Guess Who game does not exist.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM guess_who_games WHERE public_id = :public_id' . ($lock ? ' FOR UPDATE' : ''),
        );
        $statement->execute(['public_id' => $publicId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new ApiException(404, 'game_not_found', 'That Guess Who game does not exist.');
        }

        return $game;
    }

    /** @return list<array<string, mixed>> */
    private function loadPlayers(string $gameId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM guess_who_game_players
            WHERE game_id = :game_id
            ORDER BY CASE color WHEN 'red' THEN 0 ELSE 1 END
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
            FROM guess_who_game_players
            WHERE game_id IN (%s)
            ORDER BY game_id, CASE color WHEN 'red' THEN 0 ELSE 1 END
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

    /** @param array{user_id: ?string, guest_profile_id: ?string, display_name: string} $actor @return array<string, mixed> */
    private function insertPlayer(string $gameId, SeatColor $color, array $actor): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO guess_who_game_players (game_id, color, user_id, guest_profile_id, display_name, joined_at)
            VALUES (:game_id, :color, :user_id, :guest_profile_id, :display_name, :joined_at)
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
            throw new \RuntimeException('The Guess Who player seat could not be created.');
        }

        return $seat;
    }

    /** @param array<string, mixed> $creatorSeat @return array<string, mixed> */
    private function createStoredLink(
        string $gameId,
        array $creatorSeat,
        string $type,
        ?SeatColor $seatColor,
        ?int $expiresIn,
    ): array {
        if ($type === 'play') {
            $players = $this->loadPlayers($gameId);
            $seat = $seatColor !== null ? $this->seatByColor($players, $seatColor->value) : null;
            if ($seat === null || $this->seatHasIdentity($seat)) {
                throw new ApiException(409, 'seat_unavailable', 'That Guess Who seat has already been claimed.');
            }
        }
        $rawToken = self::token();
        $expiresAt = $expiresIn !== null ? gmdate(DATE_ATOM, time() + $expiresIn) : null;
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO guess_who_game_links (game_id, token_hash, link_type, seat_color, created_by_player_id, expires_at)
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
            throw new \RuntimeException('The Guess Who link could not be created.');
        }

        return [
            'type' => (string) $link['link_type'],
            'seat_color' => $link['seat_color'] !== null ? (string) $link['seat_color'] : null,
            'url' => '/guess-who/?join=' . rawurlencode($rawToken),
            'token' => $rawToken,
            'expires_at' => $link['expires_at'] !== null ? (string) $link['expires_at'] : null,
        ];
    }

    /** @param array<string, mixed> $seat @return array<string, mixed> */
    private function createRecoveryLink(string $publicId, array $seat): array
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE guess_who_game_players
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
            'url' => '/guess-who/game.php?id=' . rawurlencode($publicId) . '&rejoin=' . rawurlencode($rawToken),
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

        throw new ApiException(401, 'identity_required', 'A user or guest identity is required for Guess Who.');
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
        if ($expiresIn !== null && (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > 2_592_000)) {
            throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
        }

        return [$type, $expiresIn];
    }

    /**
     * @param list<array<string, mixed>> $players
     * @return array<string, mixed>
     */
    private function presentGame(array $game, array $players, array $identity, bool $includeDetails): array
    {
        $guessWho = $this->decodeGame($game);
        $viewerSeat = $this->ownedSeat($players, $identity);
        $viewerColor = $viewerSeat !== null ? (string) $viewerSeat['color'] : null;
        $controlsTurn = (string) $game['status'] === 'active'
            && $viewerColor === $guessWho->sideToMove()->value;

        $result = [
            'id' => (string) $game['public_id'],
            'status' => (string) $game['status'],
            'state_version' => (int) $game['state_version'],
            'current_ply' => $guessWho->ply(),
            'side_to_move' => $guessWho->sideToMove()->value,
            'winner_color' => $guessWho->winner()?->value,
            'termination' => $guessWho->termination(),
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
        ];

        if ($includeDetails) {
            $result['characters'] = array_map(
                static fn (Character $character): array => $character->toArray(),
                CharacterRoster::standard()->all(),
            );
            $result['questions'] = array_map(
                static fn (Question $question): array => $question->toArray(),
                QuestionCatalogue::standard()->all(),
            );
            $result['turns'] = array_map(
                static fn (Turn $turn): array => $turn->toArray(),
                $guessWho->turns(),
            );
            $result['remaining'] = [
                'red' => $guessWho->remainingFor(SeatColor::Red),
                'blue' => $guessWho->remainingFor(SeatColor::Blue),
            ];
            $redSecret = null;
            $blueSecret = null;
            if ($guessWho->isFinished()) {
                $redSecret = $guessWho->secretFor(SeatColor::Red)->id;
                $blueSecret = $guessWho->secretFor(SeatColor::Blue)->id;
            } elseif ($viewerColor === SeatColor::Red->value) {
                $redSecret = $guessWho->secretFor(SeatColor::Red)->id;
            } elseif ($viewerColor === SeatColor::Blue->value) {
                $blueSecret = $guessWho->secretFor(SeatColor::Blue)->id;
            }
            $result['secrets'] = ['red' => $redSecret, 'blue' => $blueSecret];
        }

        return $result;
    }

    private function decodeGame(array $game): GuessWhoGame
    {
        return GuessWhoGame::fromState($this->decodeJson($game['state'] ?? null));
    }

    /** @return array<string, mixed> */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stored Guess Who JSON is not an object.');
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

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20),
        );
    }
}
