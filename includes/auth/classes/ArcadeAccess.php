<?php

declare(strict_types=1);

namespace Wowie\Api\Auth;

use PDO;
use Wowie\Api\Config;

/** A read-only arcade credential bound to one browser refresh session. */
final class ArcadeAccess
{
    public const COOKIE = '__Secure-wowie_arcade';
    private const ATTRIBUTES = 'Path=/games/; HttpOnly; Secure; SameSite=Lax';

    private static function signature(Config $config, string $id): string
    {
        return hash_hmac('sha256', 'wowie:arcade:v1:' . $id, $config->require('WOWIE_JWT_SECRET'));
    }

    public static function issue(PDO $pdo, Config $config, string $refreshToken, int $lifetime): string
    {
        $query = $pdo->prepare('SELECT id FROM refresh_tokens WHERE token_hash = :hash');
        $query->execute(['hash' => hash('sha256', $refreshToken)]);
        $id = $query->fetchColumn();
        if (!is_string($id) || $id === '') {
            throw new \RuntimeException('Arcade session could not be established.');
        }

        return self::COOKIE . '=' . $id . '.' . self::signature($config, $id)
            . '; Max-Age=' . $lifetime . '; ' . self::ATTRIBUTES;
    }

    public static function expire(): string
    {
        return self::COOKIE . '=; Max-Age=0; ' . self::ATTRIBUTES;
    }

    public static function sessionId(Config $config, string $cookie): ?string
    {
        if (!preg_match('/\A([a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12})\.([a-f0-9]{64})\z/', $cookie, $parts)) {
            return null;
        }

        return hash_equals(self::signature($config, $parts[1]), $parts[2]) ? $parts[1] : null;
    }

    public static function active(PDO $pdo, string $id): bool
    {
        $query = $pdo->prepare(<<<'SQL'
            SELECT 1 FROM refresh_tokens rt JOIN users u ON u.id = rt.user_id
            WHERE rt.id = :id AND rt.revoked_at IS NULL AND rt.expires_at > CURRENT_TIMESTAMP
              AND u.status = 'active'
        SQL);
        $query->execute(['id' => $id]);

        return $query->fetchColumn() !== false;
    }
}
