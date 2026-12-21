<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Blokus game - wowiekowie.com';
$metaDescription = 'Play accessible four-player Blokus with invite, spectator, and seat recovery links.';
$pageStyles = ['/assets/css/blokus.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell blokus-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="blokus-page blokus-game-page" data-blokus-game>
            <section class="blokus-hero" aria-labelledby="blokus-game-title">
                <p class="eyebrow"><a class="blokus-text-link" href="/blokus/">Blokus lobby</a></p>
                <h1 id="blokus-game-title">Blokus game.</h1>
                <p class="lede" id="blokus-game-summary">Loading the board and seats...</p>
            </section>

            <p class="blokus-alert" id="blokus-game-error" role="alert" hidden></p>
            <p class="blokus-live" id="blokus-live-status" role="status" aria-live="polite"></p>

            <section class="blokus-game-layout" aria-label="Blokus board and game details">
                <section class="blokus-panel blokus-board-panel" aria-labelledby="blokus-board-title">
                    <div class="blokus-heading"><p class="eyebrow">20 by 20 board</p><h2 id="blokus-board-title">Place a piece</h2></div>
                    <div class="blokus-status-row">
                        <span class="blokus-pill" id="blokus-turn-status">Loading</span>
                        <span class="blokus-pill" id="blokus-viewer-status">Spectator</span>
                    </div>
                    <div class="blokus-placement-controls" aria-label="Placement controls">
                        <button class="blokus-button" id="blokus-rotate-button" type="button">Rotate clockwise</button>
                        <button class="blokus-button" id="blokus-reflect-button" type="button" aria-pressed="false">Reflect</button>
                        <button class="blokus-button" id="blokus-clear-button" type="button">Clear preview</button>
                        <button class="blokus-button blokus-button-primary" id="blokus-confirm-button" type="button">Confirm placement</button>
                        <label class="blokus-zoom" for="blokus-board-zoom"><span>Cell size</span><input id="blokus-board-zoom" type="range" min="24" max="44" step="2" value="28"></label>
                    </div>
                    <div class="blokus-board-scroll" id="blokus-board-scroll" tabindex="0" aria-label="Scrollable Blokus board area">
                        <div class="blokus-board" id="blokus-board" role="grid" aria-label="Blokus board, columns A through T and rows 1 through 20" aria-describedby="blokus-board-help"></div>
                    </div>
                    <p class="blokus-board-help" id="blokus-board-help">Choose one of your pieces, then click or tap its anchor square. Keyboard users can move with arrow keys and press Enter or Space to position the preview. Rotate or reflect it, then confirm. The server decides whether the placement is legal.</p>
                    <p class="blokus-message" id="blokus-board-message" role="status" aria-live="polite"></p>
                </section>

                <aside class="blokus-sidebar" aria-label="Blokus game details">
                    <section class="blokus-panel" aria-labelledby="blokus-seats-title">
                        <div class="blokus-heading"><p class="eyebrow">Players</p><h2 id="blokus-seats-title">Four seats</h2></div>
                        <ol class="blokus-seat-list" id="blokus-seat-list"></ol>
                        <p class="blokus-meta" id="blokus-skipped-colors">Skipped colors: none</p>
                    </section>

                    <section class="blokus-panel" aria-labelledby="blokus-pieces-title">
                        <div class="blokus-heading"><p class="eyebrow">Your supply</p><h2 id="blokus-pieces-title">Remaining pieces</h2></div>
                        <div class="blokus-piece-list" id="blokus-piece-list" role="listbox" aria-label="Remaining Blokus pieces"></div>
                    </section>

                    <section class="blokus-panel" id="blokus-result-section" aria-labelledby="blokus-result-title" hidden>
                        <div class="blokus-heading"><p class="eyebrow">Game over</p><h2 id="blokus-result-title">Final scores</h2></div>
                        <dl class="blokus-scores" id="blokus-score-list"></dl>
                        <p class="blokus-result" id="blokus-winners"></p>
                    </section>

                    <section class="blokus-panel" aria-labelledby="blokus-links-title">
                        <div class="blokus-heading"><p class="eyebrow">Share and recover</p><h2 id="blokus-links-title">Game links</h2></div>
                        <label class="blokus-field" for="blokus-game-invite"><span>Invite next player</span><input id="blokus-game-invite" type="text" readonly></label>
                        <button class="blokus-button" id="blokus-copy-game-invite" type="button">Copy invite</button>
                        <label class="blokus-field" for="blokus-game-spectate"><span>Spectator link</span><input id="blokus-game-spectate" type="text" readonly></label>
                        <button class="blokus-button" id="blokus-copy-game-spectate" type="button">Copy spectator link</button>
                        <label class="blokus-field" for="blokus-game-recovery"><span>Your recovery link</span><input id="blokus-game-recovery" type="text" readonly></label>
                        <button class="blokus-button" id="blokus-copy-game-recovery" type="button">Copy recovery link</button>
                        <p class="blokus-message" id="blokus-links-message" role="status" aria-live="polite"></p>
                    </section>
                </aside>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/blokus-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/blokus-game.js') ?: time() ?>"></script>
</body>
</html>
