<?php

declare(strict_types=1);

namespace Wowie\Api\Hearthmere;

use PDO;
use Throwable;
use Wowie\Api\ApiException;

final class HearthmereRepository
{
    private const INVITE_TTL_SECONDS = 30 * 86400;
    private const UUID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    private readonly Randomizer $randomizer;

    public function __construct(private readonly PDO $pdo, ?Randomizer $randomizer = null)
    {
        $this->randomizer = $randomizer ?? new SecureRandomizer();
    }

    /** @return array{game: array<string, mixed>, play_url: string, rejoin_token: string} */
    public function createGame(array $input, array $identity): array
    {
        $maxPlayers = $input['max_players'] ?? null;
        if (!is_int($maxPlayers) || $maxPlayers < 2 || $maxPlayers > 4) {
            throw new ApiException(422, 'validation_failed', 'max_players must be 2, 3, or 4.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($maxPlayers, $actor, $identity): array {
            $publicId = self::uuid();
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO hearthmere_games (public_id, status, max_players, state, state_version)
                VALUES (:public_id, 'waiting', :max_players, NULL, 0)
                RETURNING *
            SQL);
            $statement->execute(['public_id' => $publicId, 'max_players' => $maxPlayers]);
            $game = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The Hearthmere game could not be created.');
            }

            $player = $this->insertPlayer((string) $game['id'], 0, $actor);
            $host = $this->pdo->prepare(<<<'SQL'
                UPDATE hearthmere_games
                SET host_player_id = :host_player_id, updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $host->execute(['host_player_id' => $player['id'], 'id' => $game['id']]);
            $game = $host->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The Hearthmere host could not be saved.');
            }

            $inviteToken = $this->createStoredLink((string) $game['id'], self::INVITE_TTL_SECONDS);
            $rejoinToken = $this->rotateRecoveryToken((string) $player['id']);

            return $this->seatBundle(
                $game,
                $this->loadPlayers((string) $game['id']),
                $identity,
                $inviteToken,
                $rejoinToken,
            );
        });
    }

    /** @return list<array<string, mixed>> */
    public function listGamesForIdentity(array $identity): array
    {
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
            FROM hearthmere_games g
            WHERE EXISTS (
                SELECT 1
                FROM hearthmere_game_players p
                WHERE p.game_id = g.id AND (%s)
            )
            ORDER BY CASE WHEN g.status IN ('waiting', 'active') THEN 0 ELSE 1 END,
                     g.updated_at DESC,
                     g.created_at DESC
        SQL, implode(' OR ', $conditions)));
        $statement->execute($params);
        $games = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($games)) {
            return [];
        }

        $result = [];
        foreach ($games as $game) {
            $result[] = $this->presentGame(
                $game,
                $this->loadPlayers((string) $game['id']),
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
        $includeView = $sinceVersion === null || $sinceVersion !== (int) $game['state_version'];
        $result = $this->presentGame(
            $game,
            $this->loadPlayers((string) $game['id']),
            $identity,
            $includeView,
        );
        if (!$includeView) {
            $result['unchanged'] = true;
        }

        return $result;
    }

    /** @return array{play_url: string} */
    public function createLink(string $publicId, array $input, array $identity): array
    {
        $expiresIn = $input['expires_in_seconds'] ?? self::INVITE_TTL_SECONDS;
        if (!is_int($expiresIn) || $expiresIn < 1 || $expiresIn > self::INVITE_TTL_SECONDS) {
            throw new ApiException(422, 'validation_failed', 'expires_in_seconds must be between 1 and 2592000.');
        }

        return $this->transaction(function () use ($publicId, $expiresIn, $identity): array {
            $game = $this->loadGame($publicId, true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null || (string) $seat['id'] !== (string) ($game['host_player_id'] ?? '')) {
                throw new ApiException(403, 'host_required', 'Only the Hearthmere host may create invitation links.');
            }
            if ((string) $game['status'] !== 'waiting') {
                throw new ApiException(409, 'game_not_active', 'That Hearthmere game is not accepting players.');
            }
            if (count($players) >= (int) $game['max_players']) {
                throw new ApiException(409, 'game_full', 'That Hearthmere game has no free seats.');
            }

            return $this->linkUrl(
                (string) $game['public_id'],
                $this->createStoredLink((string) $game['id'], $expiresIn),
            );
        });
    }

    /** @return array{game: array<string, mixed>, play_url: string, rejoin_token: string} */
    public function claimLink(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'link_not_found', 'That Hearthmere invitation does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT l.*, g.public_id, g.status, g.max_players
                FROM hearthmere_game_links l
                JOIN hearthmere_games g ON g.id = l.game_id
                WHERE l.token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF l, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $link = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($link)) {
                throw new ApiException(404, 'link_not_found', 'That Hearthmere invitation does not exist.');
            }
            $this->assertLinkUsable($link);
            if ((string) $link['status'] !== 'waiting') {
                throw new ApiException(409, 'game_not_active', 'That Hearthmere game is not accepting players.');
            }

            $game = $this->loadGame((string) $link['public_id'], true);
            $players = $this->loadPlayers((string) $game['id'], true);
            if ($this->ownedSeat($players, $identity) !== null) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies a seat in this Hearthmere game.');
            }
            if (count($players) >= (int) $game['max_players']) {
                throw new ApiException(409, 'game_full', 'That Hearthmere game has no free seats.');
            }

            $taken = array_map(static fn (array $player): int => (int) $player['seat_number'], $players);
            $seatNumber = 0;
            while (in_array($seatNumber, $taken, true)) {
                $seatNumber++;
            }
            if ($seatNumber >= (int) $game['max_players']) {
                throw new ApiException(409, 'game_full', 'That Hearthmere game has no free seats.');
            }

            $player = $this->insertPlayer((string) $game['id'], $seatNumber, $actor);
            $rejoinToken = $this->rotateRecoveryToken((string) $player['id']);
            $game = $this->incrementVersion((string) $game['id']);

            return $this->seatBundle(
                $game,
                $this->loadPlayers((string) $game['id']),
                $identity,
                $rawToken,
                $rejoinToken,
            );
        });
    }

    /** @return array{game: array<string, mixed>, rejoin_token: string} */
    public function rejoinSeat(string $rawToken, array $identity, ?string $expectedPublicId = null): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'rejoin_not_found', 'That Hearthmere recovery credential does not exist.');
        }
        if ($expectedPublicId !== null && preg_match(self::UUID_PATTERN, $expectedPublicId) !== 1) {
            throw new ApiException(422, 'validation_failed', 'game_id must be a Hearthmere game id.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $expectedPublicId, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT p.*, g.public_id
                FROM hearthmere_game_players p
                JOIN hearthmere_games g ON g.id = p.game_id
                WHERE p.rejoin_token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF p, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $seat = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($seat)) {
                throw new ApiException(404, 'rejoin_not_found', 'That Hearthmere recovery credential does not exist.');
            }
            if ($expectedPublicId !== null && strcasecmp((string) $seat['public_id'], $expectedPublicId) !== 0) {
                throw new ApiException(409, 'rejoin_game_mismatch', 'That recovery credential belongs to another Hearthmere game.');
            }

            $players = $this->loadPlayers((string) $seat['game_id'], true);
            $owned = $this->ownedSeat($players, $identity);
            if ($owned !== null && (string) $owned['id'] !== (string) $seat['id']) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies another seat in this Hearthmere game.');
            }

            $nextToken = self::token();
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE hearthmere_game_players
                SET user_id = :user_id,
                    guest_profile_id = :guest_profile_id,
                    display_name = :display_name,
                    rejoin_token_hash = :rejoin_token_hash,
                    joined_at = COALESCE(joined_at, now())
                WHERE id = :id
            SQL);
            $update->execute([
                'user_id' => $actor['user_id'],
                'guest_profile_id' => $actor['guest_profile_id'],
                'display_name' => $actor['display_name'],
                'rejoin_token_hash' => $this->tokenHash($nextToken),
                'id' => $seat['id'],
            ]);
            $game = $this->incrementVersion((string) $seat['game_id']);
            $players = $this->loadPlayers((string) $seat['game_id']);

            return [
                'game' => $this->presentGame($game, $players, $identity, true),
                'rejoin_token' => $nextToken,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function submitAction(string $publicId, array $input, array $identity): array
    {
        $type = $input['type'] ?? null;
        $expectedVersion = $input['expected_version'] ?? null;
        if (!is_string($type) || trim($type) === '') {
            throw new ApiException(422, 'validation_failed', 'type must name a Hearthmere action.');
        }
        if (!is_int($expectedVersion) || $expectedVersion < 0) {
            throw new ApiException(422, 'validation_failed', 'expected_version must be a nonnegative integer.');
        }
        $type = strtolower(trim($type));

        return $this->transaction(function () use ($publicId, $input, $identity, $type, $expectedVersion): array {
            $game = $this->loadGame($publicId, true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null) {
                throw new ApiException(403, 'seat_required', 'A seat in this Hearthmere game is required.');
            }
            if ($expectedVersion !== (int) $game['state_version']) {
                throw new ApiException(409, 'state_conflict', 'The Hearthmere game state has changed.');
            }

            if ((string) $game['status'] === 'waiting') {
                if ($type === 'start') {
                    return $this->startGame($game, $players, $seat, $identity);
                }
                if ($type === 'leave') {
                    return $this->leaveWaitingGame($game, $players, $seat, $identity);
                }
                throw new ApiException(409, 'game_not_active', 'That Hearthmere game has not started.');
            }
            if ((string) $game['status'] !== 'active') {
                throw new ApiException(409, 'game_not_active', 'That Hearthmere game is not active.');
            }
            if ($type === 'start') {
                throw new ApiException(409, 'game_not_active', 'That Hearthmere game has already started.');
            }

            $hearthmere = HearthmereGame::fromState($this->decodeJson($game['state'] ?? null), $this->randomizer);
            try {
                $hearthmere->act((int) $seat['seat_number'], $type, $input);
            } catch (HearthmereRuleException $error) {
                throw $this->ruleError($error);
            }

            $view = $hearthmere->viewFor(null);
            $finished = ($view['phase'] ?? null) === 'finished';
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE hearthmere_games
                SET state = CAST(:state AS jsonb),
                    state_version = state_version + 1,
                    status = :status,
                    finished_at = CASE WHEN :finished = 1 THEN COALESCE(finished_at, now()) ELSE finished_at END,
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $update->execute([
                'state' => $this->encodeJson($hearthmere->toState()),
                'status' => $finished ? 'finished' : 'active',
                'finished' => $finished ? 1 : 0,
                'id' => $game['id'],
            ]);
            $updated = $update->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new \RuntimeException('The Hearthmere action could not be saved.');
            }

            return $this->presentGame($updated, $players, $identity, true);
        });
    }

    public function updateGuestProfileSeatDisplayName(string $guestProfileId, string $displayName): void
    {
        $displayName = trim($displayName);
        if ($displayName === '' || preg_match_all('/./us', $displayName) > 40) {
            throw new ApiException(422, 'validation_failed', 'display_name must contain between 1 and 40 characters.');
        }
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE hearthmere_game_players
            SET display_name = :display_name
            WHERE guest_profile_id = :guest_profile_id
        SQL);
        $statement->execute(['display_name' => $displayName, 'guest_profile_id' => $guestProfileId]);
    }

    /** @return array<string, mixed> */
    private function startGame(array $game, array $players, array $seat, array $identity): array
    {
        if ((string) $seat['id'] !== (string) ($game['host_player_id'] ?? '')) {
            throw new ApiException(403, 'host_required', 'Only the Hearthmere host may start the game.');
        }
        if (count($players) < 2) {
            throw new ApiException(409, 'game_not_active', 'Hearthmere requires at least two seated players.');
        }
        if (count($players) > (int) $game['max_players']) {
            throw new ApiException(409, 'game_full', 'That Hearthmere game has too many players.');
        }

        foreach ($players as $nextSeat => $player) {
            if ((int) $player['seat_number'] === $nextSeat) {
                continue;
            }
            $renumber = $this->pdo->prepare(<<<'SQL'
                UPDATE hearthmere_game_players
                SET seat_number = :seat_number
                WHERE id = :id
            SQL);
            $renumber->execute(['seat_number' => $nextSeat, 'id' => $player['id']]);
        }
        $players = $this->loadPlayers((string) $game['id'], true);
        $hearthmere = HearthmereGame::start(count($players), $this->randomizer);
        $update = $this->pdo->prepare(<<<'SQL'
            UPDATE hearthmere_games
            SET status = 'active',
                state = CAST(:state AS jsonb),
                state_version = state_version + 1,
                started_at = COALESCE(started_at, now()),
                updated_at = now()
            WHERE id = :id
            RETURNING *
        SQL);
        $update->execute(['state' => $this->encodeJson($hearthmere->toState()), 'id' => $game['id']]);
        $updated = $update->fetch(PDO::FETCH_ASSOC);
        if (!is_array($updated)) {
            throw new \RuntimeException('The Hearthmere game could not be started.');
        }

        return $this->presentGame($updated, $players, $identity, true);
    }

    /** @return array<string, mixed> */
    private function leaveWaitingGame(array $game, array $players, array $seat, array $identity): array
    {
        $isHost = (string) $seat['id'] === (string) ($game['host_player_id'] ?? '');
        if ($isHost) {
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE hearthmere_games
                SET status = 'abandoned',
                    host_player_id = NULL,
                    state_version = state_version + 1,
                    finished_at = COALESCE(finished_at, now()),
                    updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $update->execute(['id' => $game['id']]);
        } else {
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE hearthmere_games
                SET state_version = state_version + 1, updated_at = now()
                WHERE id = :id
                RETURNING *
            SQL);
            $update->execute(['id' => $game['id']]);
        }
        $updated = $update->fetch(PDO::FETCH_ASSOC);
        if (!is_array($updated)) {
            throw new \RuntimeException('The Hearthmere seat could not be left.');
        }

        $delete = $this->pdo->prepare('DELETE FROM hearthmere_game_players WHERE id = :id');
        $delete->execute(['id' => $seat['id']]);
        $players = $this->loadPlayers((string) $game['id'], true);

        return $this->presentGame($updated, $players, $identity, true);
    }

    /** @param array<string, mixed> $link */
    private function assertLinkUsable(array $link): void
    {
        if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
            throw new ApiException(410, 'link_expired', 'That Hearthmere invitation has expired.');
        }
    }

    /** @return array<string, mixed> */
    private function loadGame(string $publicId, bool $lock = false): array
    {
        if (preg_match(self::UUID_PATTERN, $publicId) !== 1) {
            throw new ApiException(404, 'game_not_found', 'That Hearthmere game does not exist.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM hearthmere_games WHERE public_id = :public_id' . ($lock ? ' FOR UPDATE' : ''),
        );
        $statement->execute(['public_id' => $publicId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new ApiException(404, 'game_not_found', 'That Hearthmere game does not exist.');
        }

        return $game;
    }

    /** @return list<array<string, mixed>> */
    private function loadPlayers(string $gameId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM hearthmere_game_players
            WHERE game_id = :game_id
            ORDER BY seat_number
        SQL . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['game_id' => $gameId]);
        $players = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($players) ? $players : [];
    }

    /** @param array{user_id: ?string, guest_profile_id: ?string, display_name: string} $actor @return array<string, mixed> */
    private function insertPlayer(string $gameId, int $seatNumber, array $actor): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO hearthmere_game_players
                (game_id, seat_number, user_id, guest_profile_id, display_name, joined_at)
            VALUES
                (:game_id, :seat_number, :user_id, :guest_profile_id, :display_name, now())
            RETURNING *
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'seat_number' => $seatNumber,
            'user_id' => $actor['user_id'],
            'guest_profile_id' => $actor['guest_profile_id'],
            'display_name' => $actor['display_name'],
        ]);
        $player = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($player)) {
            throw new \RuntimeException('The Hearthmere player seat could not be created.');
        }

        return $player;
    }

    private function createStoredLink(string $gameId, int $expiresIn): string
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO hearthmere_game_links (game_id, token_hash, expires_at)
            VALUES (:game_id, :token_hash, :expires_at)
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'token_hash' => $this->tokenHash($rawToken),
            'expires_at' => gmdate(DATE_ATOM, time() + $expiresIn),
        ]);

        return $rawToken;
    }

    private function rotateRecoveryToken(string $playerId): string
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE hearthmere_game_players
            SET rejoin_token_hash = :token_hash
            WHERE id = :id
        SQL);
        $statement->execute(['token_hash' => $this->tokenHash($rawToken), 'id' => $playerId]);

        return $rawToken;
    }

    /** @return array<string, mixed> */
    private function incrementVersion(string $gameId): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE hearthmere_games
            SET state_version = state_version + 1, updated_at = now()
            WHERE id = :id
            RETURNING *
        SQL);
        $statement->execute(['id' => $gameId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new \RuntimeException('The Hearthmere game version could not be updated.');
        }

        return $game;
    }

    /** @return array{game: array<string, mixed>, play_url: string, rejoin_token: string} */
    private function seatBundle(
        array $game,
        array $players,
        array $identity,
        string $playToken,
        string $rejoinToken,
    ): array {
        return [
            'game' => $this->presentGame($game, $players, $identity, true),
            'play_url' => $this->linkUrl((string) $game['public_id'], $playToken)['play_url'],
            'rejoin_token' => $rejoinToken,
        ];
    }

    /** @return array{play_url: string} */
    private function linkUrl(string $publicId, string $token): array
    {
        return [
            'play_url' => '/hearthmere/game.php?game=' . rawurlencode($publicId)
                . '&invite=' . rawurlencode($token),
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

        throw new ApiException(401, 'identity_required', 'A user or guest identity is required for Hearthmere.');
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
        if (($seat['user_id'] ?? null) !== null && isset($identity['user']['id'])
            && (string) $seat['user_id'] === (string) $identity['user']['id']) {
            return true;
        }

        return ($seat['guest_profile_id'] ?? null) !== null
            && isset($identity['guest_profile']['id'])
            && (string) $seat['guest_profile_id'] === (string) $identity['guest_profile']['id'];
    }

    /** @param list<array<string, mixed>> $players */
    private function hostSeat(array $game, array $players): ?int
    {
        $hostId = $game['host_player_id'] ?? null;
        if ($hostId === null) {
            return null;
        }
        foreach ($players as $player) {
            if ((string) $player['id'] === (string) $hostId) {
                return (int) $player['seat_number'];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function presentGame(array $game, array $players, array $identity, bool $includeView): array
    {
        $seat = $this->ownedSeat($players, $identity);
        $seatNumber = $seat === null ? null : (int) $seat['seat_number'];
        $result = [
            'id' => (string) $game['public_id'],
            'status' => (string) $game['status'],
            'version' => (int) $game['state_version'],
            'max_players' => (int) $game['max_players'],
            'host_seat' => $this->hostSeat($game, $players),
            'viewer_seat' => $seatNumber,
            'seats' => array_map(static fn (array $player): array => [
                'seat' => (int) $player['seat_number'],
                'display_name' => (string) $player['display_name'],
            ], $players),
        ];
        if ($includeView) {
            $result['view'] = null;
            if ($game['state'] !== null) {
                $hearthmere = HearthmereGame::fromState($this->decodeJson($game['state']), $this->randomizer);
                $result['view'] = $hearthmere->viewFor($seatNumber);
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Stored Hearthmere JSON is not an object.');
        }

        return $decoded;
    }

    private function encodeJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function ruleError(HearthmereRuleException $error): ApiException
    {
        return match ($error->ruleCode()) {
            'not_your_turn' => new ApiException(409, 'not_your_turn', $error->getMessage()),
            'game_finished' => new ApiException(409, 'game_not_active', $error->getMessage()),
            default => new ApiException(422, 'illegal_action', $error->getMessage(), ['rule' => $error->ruleCode()]),
        };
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
