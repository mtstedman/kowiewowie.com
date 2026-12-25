<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $roots = [
        'Wowie\\Api\\Auth\\' => __DIR__ . '/../includes/auth/classes/',
        'Wowie\\Api\\Content\\' => __DIR__ . '/../includes/content/classes/',
        'Wowie\\Api\\Http\\' => __DIR__ . '/../includes/http/classes/',
        'Wowie\\Api\\Database\\' => __DIR__ . '/../includes/database/classes/',
        'Wowie\\Api\\Chess\\' => __DIR__ . '/../includes/chess/classes/',
        'Wowie\\Api\\Checkers\\' => __DIR__ . '/../includes/checkers/classes/',
        'Wowie\\Api\\GuessWho\\' => __DIR__ . '/../includes/guess-who/classes/',
        'Wowie\\Api\\Blokus\\' => __DIR__ . '/../includes/blokus/classes/',
        'Wowie\\Api\\Trivia\\' => __DIR__ . '/../includes/trivia/classes/',
        'Wowie\\Api\\Collectibles\\' => __DIR__ . '/../includes/collectibles/classes/',
        'Wowie\\Api\\Poe2\\' => __DIR__ . '/../includes/poe2/classes/',
        'Wowie\\Api\\Risk\\' => __DIR__ . '/../includes/risk/classes/',
        'Wowie\\Api\\Stratego\\' => __DIR__ . '/../includes/stratego/classes/',
        'Wowie\\Api\\Wedding\\' => __DIR__ . '/../includes/wedding/classes/',
        'Wowie\\Api\\Clue\\' => __DIR__ . '/../includes/clue/classes/',
        'Wowie\\Api\\Backgammon\\' => __DIR__ . '/../includes/backgammon/classes/',
        'Wowie\\Api\\Hearthmere\\' => __DIR__ . '/../includes/hearthmere/classes/',
        'Wowie\\Api\\Mahjong\\' => __DIR__ . '/../includes/mahjong/classes/',
        'Wowie\\Api\\' => __DIR__ . '/../includes/api/classes/',
    ];

    foreach ($roots as $prefix => $root) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $relative = substr($class, strlen($prefix));
        $path = $root . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path)) {
            require $path;
        }
        return;
    }
});

require_once __DIR__ . '/../includes/content/functions/validation.php';
require_once __DIR__ . '/../includes/content/functions/slug.php';
