<?php

declare(strict_types=1);

require __DIR__ . '/support/public-page.php';

$root = dirname(__DIR__);
$securityContractPages = [
    'htdocs/index.php' => '/',
    'htdocs/decks/index.php' => '/decks/',
    'htdocs/decks/deck.php' => '/decks/deck.php',
    'htdocs/decks/guides.php' => '/decks/guides.php',
    'htdocs/decks/guide.php' => '/decks/guide.php',
    'htdocs/chess/index.php' => '/chess/',
    'htdocs/chess/game.php' => '/chess/game.php',
    'htdocs/checkers/index.php' => '/checkers/',
    'htdocs/checkers/game.php' => '/checkers/game.php',
    'htdocs/guess-who/index.php' => '/guess-who/',
    'htdocs/guess-who/game.php' => '/guess-who/game.php',
    'htdocs/clue/index.php' => '/clue/',
    'htdocs/clue/game.php' => '/clue/game.php?game=00000000-0000-4000-8000-000000000000',
    'htdocs/hearthmere/index.php' => '/hearthmere/',
    'htdocs/hearthmere/game.php' => '/hearthmere/game.php?game=00000000-0000-4000-8000-000000000000',
    'htdocs/backgammon/index.php' => '/backgammon/',
    'htdocs/backgammon/game.php' => '/backgammon/game.php?id=00000000-0000-4000-8000-000000000000',
    'htdocs/mahjong/index.php' => '/mahjong/',
    'htdocs/mahjong/game.php' => '/mahjong/game.php?id=00000000-0000-4000-8000-000000000000',
    'htdocs/trivia/index.php' => '/trivia/', 
    'htdocs/trivia/game.php' => '/trivia/game.php',
    'htdocs/crabs/index.php' => '/crabs/',
    'htdocs/dongs/index.php' => '/dongs/',
    'htdocs/games/index.php' => '/games/',
    'htdocs/games/game.php' => '/games/game.php',
    'htdocs/music/index.php' => '/music/',
    'htdocs/books/index.php' => '/books/',
    'htdocs/recipes/index.php' => '/recipes/',
    'htdocs/recipes/recipe.php' => '/recipes/recipe.php',
    'htdocs/videos/index.php' => '/videos/',
    'htdocs/videos/video.php' => '/videos/video.php',
    'htdocs/wedding-registry/index.php' => '/wedding-registry/',
];

foreach ($securityContractPages as $scriptPath => $requestUri) {
    $html = render_public_page($root, $scriptPath, $requestUri);
    public_ux_assert(
        strpos($html, '<script src="/assets/js/public-shell.js?v=') !== false,
        $scriptPath . ' must load the external public shell script.'
    );
    public_ux_assert(
        !preg_match('/<script\b(?![^>]*\bsrc=)[^>]*>/i', $html),
        $scriptPath . ' must not render inline script bodies.'
    );
    public_ux_assert(
        !preg_match('/\s+on[a-z]+\s*=/i', $html),
        $scriptPath . ' must not render inline event handlers.'
    );
}

$booksScript = file_get_contents($root . '/htdocs/assets/js/books-index.js');
public_ux_assert(is_string($booksScript), 'Unable to read Books renderer script.');
public_ux_assert(
    strpos($booksScript, 'innerHTML') === false
        && strpos($booksScript, 'outerHTML') === false
        && strpos($booksScript, 'insertAdjacentHTML') === false
        && strpos($booksScript, 'document.write') === false,
    'Books renderer must not inject saved content as HTML.'
);
public_ux_assert(
    strpos($booksScript, "url.protocol !== 'https:'") !== false
        && strpos($booksScript, 'AMAZON_HOSTS.has(') !== false,
    'Books renderer must defensively restrict cover and Amazon URLs to HTTPS and exact Amazon hosts.'
);
public_ux_assert(
    strpos($booksScript, "link.rel = 'noopener noreferrer'") !== false,
    'Books renderer new-tab links must use safe rel attributes.'
);

fwrite(STDOUT, 'Public page security regressions passed.' . PHP_EOL);
