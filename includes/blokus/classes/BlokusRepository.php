<?php

declare(strict_types=1);

namespace Wowie\Api\Blokus;

use PDO;
use Throwable;
use Wowie\Api\ApiException;

final class BlokusRepository
{
    private const LINK_TTL_SECONDS = 30 * 86400;
    private const UUID_PATTERN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{game: array<string, mixed>, play_url: string, spectate_url: string, rejoin_token: string} */
    public function createGame(array $input, array $identity): array
    {
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($actor, $identity): array {
            $publicId = self::uuid();
            $statement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO blokus_games (public_id, status, state, state_version)
                VALUES (:public_id, 'waiting', CAST(:state AS jsonb), 0)
                RETURNING *
            SQL);
            $statement->execute([
                'public_id' => $publicId,
                'state' => $this->encodeJson(BlokusGame::start()->toState()),
            ]);
            $game = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The Blokus game could not be created.');
            }

            $seat = $this->insertPlayer((string) $game['id'], Color::Blue, $actor);
            $playToken = $this->createStoredLink((string) $game['id'], 'play', self::LINK_TTL_SECONDS);
            $spectateToken = $this->createStoredLink((string) $game['id'], 'spectate', self::LINK_TTL_SECONDS);
            $rejoinToken = $this->rotateRecoveryToken((string) $seat['id']);

            return $this->joinResponse($game, $this->loadPlayers((string) $game['id']), $identity, $playToken, $spectateToken, $rejoinToken);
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
            FROM blokus_games g
            WHERE EXISTS (
                SELECT 1
                FROM blokus_game_players p
                WHERE p.game_id = g.id
                  AND (%s)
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
            $result[] = $this->presentGame($game, $this->loadPlayers((string) $game['id']), $identity, false);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function findGame(
        string $publicId,
        array $identity,
        ?int $sinceVersion = null,
        ?string $spectateToken = null,
    ): array {
        $game = $this->loadGame($publicId);
        $players = $this->loadPlayers((string) $game['id']);
        $seat = $this->ownedSeat($players, $identity);
        if ($seat === null) {
            $this->authorizeSpectator((string) $game['id'], $spectateToken);
        }
        $includeState = $sinceVersion === null || $sinceVersion !== (int) $game['state_version'];

        return $this->presentGame($game, $players, $identity, $includeState, $seat === null);
    }

    /** @return array{game: array<string, mixed>, play_url: string, spectate_url: string, rejoin_token: string} */
    public function claimLink(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'link_not_found', 'That Blokus invitation does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT l.*, g.public_id, g.status
                FROM blokus_game_links l
                JOIN blokus_games g ON g.id = l.game_id
                WHERE l.token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF l, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $link = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($link) || (string) $link['purpose'] !== 'play') {
                throw new ApiException(404, 'link_not_found', 'That Blokus invitation does not exist.');
            }
            $this->assertLinkUsable($link);
            if ((string) $link['status'] === 'finished') {
                throw new ApiException(409, 'game_finished', 'That Blokus game has finished.');
            }

            $game = $this->loadGame((string) $link['public_id'], true);
            $players = $this->loadPlayers((string) $link['game_id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null) {
                if (count($players) >= count(Color::cases())) {
                    throw new ApiException(409, 'game_full', 'That Blokus game already has four players.');
                }
                $color = Color::cases()[count($players)];
                $seat = $this->insertPlayer((string) $game['id'], $color, $actor);
                $players = $this->loadPlayers((string) $game['id']);
                if (count($players) === count(Color::cases())) {
                    $activate = $this->pdo->prepare(<<<'SQL'
                        UPDATE blokus_games
                        SET status = 'active', started_at = COALESCE(started_at, now()), updated_at = now()
                        WHERE id = :id AND status = 'waiting'
                        RETURNING *
                    SQL);
                    $activate->execute(['id' => $game['id']]);
                    $activated = $activate->fetch(PDO::FETCH_ASSOC);
                    if (is_array($activated)) {
                        $game = $activated;
                    }
                }
            }

            $rejoinToken = $this->rotateRecoveryToken((string) $seat['id']);
            $spectateToken = $this->createStoredLink((string) $game['id'], 'spectate', self::LINK_TTL_SECONDS);

            return $this->joinResponse($game, $players, $identity, $rawToken, $spectateToken, $rejoinToken);
        });
    }

    /** @return array{game: array<string, mixed>, rejoin_token: string} */
    public function rejoinSeat(string $rawToken, array $identity): array
    {
        $rawToken = trim($rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(404, 'rejoin_not_found', 'That Blokus recovery credential does not exist.');
        }
        $actor = $this->seatActor($identity);

        return $this->transaction(function () use ($rawToken, $identity, $actor): array {
            $statement = $this->pdo->prepare(<<<'SQL'
                SELECT p.*, g.public_id
                FROM blokus_game_players p
                JOIN blokus_games g ON g.id = p.game_id
                WHERE p.rejoin_token_hash = :token_hash
                LIMIT 1
                FOR UPDATE OF p, g
            SQL);
            $statement->execute(['token_hash' => $this->tokenHash($rawToken)]);
            $seat = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($seat)) {
                throw new ApiException(404, 'rejoin_not_found', 'That Blokus recovery credential does not exist.');
            }

            $players = $this->loadPlayers((string) $seat['game_id'], true);
            $owned = $this->ownedSeat($players, $identity);
            if ($owned !== null && (string) $owned['id'] !== (string) $seat['id']) {
                throw new ApiException(409, 'identity_already_seated', 'That identity already occupies another color in this game.');
            }

            $nextToken = self::token();
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE blokus_game_players
                SET user_id = :user_id,
                    guest_profile_id = :guest_profile_id,
                    display_name = :display_name,
                    rejoin_token_hash = :rejoin_token_hash
                WHERE id = :id
            SQL);
            $update->execute([
                'user_id' => $actor['user_id'],
                'guest_profile_id' => $actor['guest_profile_id'],
                'display_name' => $actor['display_name'],
                'rejoin_token_hash' => $this->tokenHash($nextToken),
                'id' => $seat['id'],
            ]);
            $touch = $this->pdo->prepare('UPDATE blokus_games SET updated_at = now() WHERE id = :id RETURNING *');
            $touch->execute(['id' => $seat['game_id']]);
            $game = $touch->fetch(PDO::FETCH_ASSOC);
            if (!is_array($game)) {
                throw new \RuntimeException('The rejoined Blokus game could not be updated.');
            }

            return [
                'game' => $this->presentGame($game, $this->loadPlayers((string) $seat['game_id']), $identity, true),
                'rejoin_token' => $nextToken,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function submitMove(string $publicId, array $input, array $identity): array
    {
        $pieceId = $input['piece_id'] ?? null;
        $rotation = $input['rotation'] ?? null;
        $reflected = $input['reflected'] ?? null;
        $x = $input['x'] ?? null;
        $y = $input['y'] ?? null;
        $expectedVersion = $input['expected_version'] ?? null;
        if (!is_string($pieceId) || trim($pieceId) === ''
            || !is_int($rotation) || $rotation < 0 || $rotation > 3
            || !is_bool($reflected) || !is_int($x) || !is_int($y)
            || !is_int($expectedVersion) || $expectedVersion < 0) {
            throw new ApiException(422, 'validation_failed', 'A move requires piece_id, rotation 0 through 3, reflected, integer x/y, and a nonnegative expected_version.');
        }
        $pieceId = trim($pieceId);

        return $this->transaction(function () use ($publicId, $pieceId, $rotation, $reflected, $x, $y, $expectedVersion, $identity): array {
            $game = $this->loadGame($publicId, true);
            $players = $this->loadPlayers((string) $game['id'], true);
            $seat = $this->ownedSeat($players, $identity);
            if ($seat === null) {
                throw new ApiException(403, 'seat_required', 'A seat in this Blokus game is required.');
            }
            if ((string) $game['status'] !== 'active') {
                throw new ApiException(409, 'game_not_active', 'Moves are only allowed while the Blokus game is active.');
            }
            if ($expectedVersion !== (int) $game['state_version']) {
                throw new ApiException(409, 'state_conflict', 'The Blokus game state has changed.');
            }

            $blokus = BlokusGame::fromState($this->decodeJson($game['state'] ?? null));
            $stateBefore = $blokus->toState();
            $placement = new Placement($pieceId, $rotation, $reflected, $x, $y);
            try {
                $color = Color::from((string) $seat['color']);
                $blokus->place($color, $placement);
            } catch (BlokusRuleException $error) {
                throw match ($error->ruleCode()) {
                    'not_your_turn' => new ApiException(409, 'not_your_turn', $error->getMessage()),
                    'game_finished' => new ApiException(409, 'game_not_active', $error->getMessage()),
                    default => new ApiException(422, 'illegal_move', $error->getMessage(), ['rule' => $error->ruleCode()]),
                };
            }

            $move = [
                'piece_id' => $pieceId,
                'rotation' => $rotation,
                'reflected' => $reflected,
                'x' => $x,
                'y' => $y,
            ];
            $moveStatement = $this->pdo->prepare(<<<'SQL'
                INSERT INTO blokus_game_moves (game_id, turn, color, placement, state_before)
                VALUES (:game_id, :turn, :color, CAST(:placement AS jsonb), CAST(:state_before AS jsonb))
            SQL);
            $moveStatement->execute([
                'game_id' => $game['id'],
                'turn' => (int) $stateBefore['turn'],
                'color' => (string) $seat['color'],
                'placement' => $this->encodeJson($move),
                'state_before' => $this->encodeJson($stateBefore),
            ]);

            $nextState = $blokus->toState();
            $finished = $blokus->isFinished();
            $update = $this->pdo->prepare(<<<'SQL'
                UPDATE blokus_games
                SET state = CAST(:state AS jsonb),
                    state_version = state_version + 1,
                    status = :status,
                    updated_at = now(),
                    finished_at = CASE WHEN :finished = 1 THEN now() ELSE finished_at END
                WHERE id = :id
                RETURNING *
            SQL);
            $update->execute([
                'state' => $this->encodeJson($nextState),
                'status' => $finished ? 'finished' : 'active',
                'finished' => $finished ? 1 : 0,
                'id' => $game['id'],
            ]);
            $updated = $update->fetch(PDO::FETCH_ASSOC);
            if (!is_array($updated)) {
                throw new \RuntimeException('The Blokus game state could not be saved.');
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
            UPDATE blokus_game_players
            SET display_name = :display_name
            WHERE guest_profile_id = :guest_profile_id
        SQL);
        $statement->execute(['display_name' => $displayName, 'guest_profile_id' => $guestProfileId]);
    }

    /** @param array<string, mixed> $link */
    private function assertLinkUsable(array $link): void
    {
        if ($link['revoked_at'] !== null) {
            throw new ApiException(409, 'link_revoked', 'That Blokus link has been revoked.');
        }
        if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
            throw new ApiException(410, 'link_expired', 'That Blokus link has expired.');
        }
    }

    private function authorizeSpectator(string $gameId, ?string $rawToken): void
    {
        $rawToken = trim((string) $rawToken);
        if (!$this->validToken($rawToken)) {
            throw new ApiException(403, 'spectator_token_required', 'A valid Blokus spectator credential is required.');
        }
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM blokus_game_links
            WHERE game_id = :game_id AND token_hash = :token_hash AND purpose = 'spectate'
            LIMIT 1
        SQL);
        $statement->execute(['game_id' => $gameId, 'token_hash' => $this->tokenHash($rawToken)]);
        $link = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($link)) {
            throw new ApiException(403, 'spectator_token_required', 'A valid Blokus spectator credential is required.');
        }
        $this->assertLinkUsable($link);
    }

    /** @return array<string, mixed> */
    private function loadGame(string $publicId, bool $lock = false): array
    {
        if (preg_match(self::UUID_PATTERN, $publicId) !== 1) {
            throw new ApiException(404, 'game_not_found', 'That Blokus game does not exist.');
        }
        $statement = $this->pdo->prepare(
            'SELECT * FROM blokus_games WHERE public_id = :public_id' . ($lock ? ' FOR UPDATE' : ''),
        );
        $statement->execute(['public_id' => $publicId]);
        $game = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($game)) {
            throw new ApiException(404, 'game_not_found', 'That Blokus game does not exist.');
        }

        return $game;
    }

    /** @return list<array<string, mixed>> */
    private function loadPlayers(string $gameId, bool $lock = false): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM blokus_game_players
            WHERE game_id = :game_id
            ORDER BY CASE color
                WHEN 'blue' THEN 0 WHEN 'yellow' THEN 1 WHEN 'red' THEN 2 ELSE 3 END
        SQL . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute(['game_id' => $gameId]);
        $players = $statement->fetchAll(PDO::FETCH_ASSOC);

        return is_array($players) ? $players : [];
    }

    /** @param array{user_id: ?string, guest_profile_id: ?string, display_name: string} $actor @return array<string, mixed> */
    private function insertPlayer(string $gameId, Color $color, array $actor): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO blokus_game_players (game_id, color, user_id, guest_profile_id, display_name)
            VALUES (:game_id, :color, :user_id, :guest_profile_id, :display_name)
            RETURNING *
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'color' => $color->value,
            'user_id' => $actor['user_id'],
            'guest_profile_id' => $actor['guest_profile_id'],
            'display_name' => $actor['display_name'],
        ]);
        $seat = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($seat)) {
            throw new \RuntimeException('The Blokus player seat could not be created.');
        }

        return $seat;
    }

    private function createStoredLink(string $gameId, string $purpose, ?int $expiresIn): string
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            INSERT INTO blokus_game_links (game_id, token_hash, purpose, expires_at)
            VALUES (:game_id, :token_hash, :purpose, :expires_at)
        SQL);
        $statement->execute([
            'game_id' => $gameId,
            'token_hash' => $this->tokenHash($rawToken),
            'purpose' => $purpose,
            'expires_at' => $expiresIn === null ? null : gmdate(DATE_ATOM, time() + $expiresIn),
        ]);

        return $rawToken;
    }

    private function rotateRecoveryToken(string $seatId): string
    {
        $rawToken = self::token();
        $statement = $this->pdo->prepare(<<<'SQL'
            UPDATE blokus_game_players
            SET rejoin_token_hash = :token_hash
            WHERE id = :id
        SQL);
        $statement->execute(['token_hash' => $this->tokenHash($rawToken), 'id' => $seatId]);

        return $rawToken;
    }

    /** @return array{game: array<string, mixed>, play_url: string, spectate_url: string, rejoin_token: string} */
    private function joinResponse(
        array $game,
        array $players,
        array $identity,
        string $playToken,
        string $spectateToken,
        string $rejoinToken,
    ): array {
        $base = '/blokus/game.php?game=' . rawurlencode((string) $game['public_id']);

        return [
            'game' => $this->presentGame($game, $players, $identity, true),
            'play_url' => $base . '&invite=' . rawurlencode($playToken),
            'spectate_url' => $base . '&spectate=' . rawurlencode($spectateToken),
            'rejoin_token' => $rejoinToken,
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

        throw new ApiException(401, 'identity_required', 'A user or guest identity is required for Blokus.');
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

    /** @return array<string, mixed> */
    private function presentGame(
        array $game,
        array $players,
        array $identity,
        bool $includeState,
        bool $spectator = false,
    ): array {
        $seat = $this->ownedSeat($players, $identity);
        $result = [
            'id' => (string) $game['public_id'],
            'status' => (string) $game['status'],
            'state_version' => (int) $game['state_version'],
            'players' => array_map(static fn (array $player): array => [
                'color' => (string) $player['color'],
                'display_name' => (string) $player['display_name'],
            ], $players),
            'viewer' => [
                'color' => $seat !== null ? (string) $seat['color'] : null,
                'spectator' => $seat === null && $spectator,
            ],
        ];
        if ($includeState) {
            $result['state'] = $this->decodeJson($game['state'] ?? null);
            $result['piece_catalog'] = Piece::catalog();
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
            throw new \RuntimeException('Stored Blokus JSON is not an object.');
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
