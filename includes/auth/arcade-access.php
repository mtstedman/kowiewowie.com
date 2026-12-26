<?php

declare(strict_types=1);

use Wowie\Api\Auth\ArcadeAccess;
use Wowie\Api\Config;
use Wowie\Api\Database\Database;

// Only the internal nginx subrequest invokes this file, outside both document roots.
$root = dirname(__DIR__, 2);
require $root . '/api/bootstrap.php';
header('Cache-Control: private, no-store');
http_response_code(403);

try {
    $cookie = $_COOKIE[ArcadeAccess::COOKIE] ?? null;
    if (is_string($cookie) && $cookie !== '') {
        $config = Config::load($root);
        $id = ArcadeAccess::sessionId($config, $cookie);
        if ($id !== null && ArcadeAccess::active(Database::connect($config), $id)) {
            http_response_code(204);
            exit;
        }
    }
} catch (Throwable) {
    error_log('Arcade session verification unavailable.');
    http_response_code(503);
    exit;
}

// Only a page navigation should redirect. Modules, manifests and downloads
// must never receive a successful login page in place of the requested bytes.
$uri = $_SERVER['REQUEST_URI'] ?? '';
$path = explode('?', $uri, 2)[0];
if (preg_match('~\A/games/[a-z0-9-]+(?:/|/[a-z0-9-]+\.html)?\z~', $path)) {
    $return = strlen($uri) <= 1024 ? $uri : $path;
    header('X-Arcade-Return: ' . rawurlencode($return));
    http_response_code(401);
}
