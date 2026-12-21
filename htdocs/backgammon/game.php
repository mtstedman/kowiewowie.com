<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Backgammon game - wowiekowie.com';
$metaDescription = 'Play an accessible live backgammon game, invite an opponent, or watch the board.';
$pageStyles = ['/assets/css/backgammon.css', '/assets/css/backgammon-game.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell backgammon-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="backgammon-page" data-backgammon-game>
            <section class="backgammon-hero" aria-labelledby="backgammon-game-title">
                <p class="eyebrow"><a class="backgammon-text-link" href="/backgammon/">Backgammon lobby</a></p>
                <h1 id="backgammon-game-title">Backgammon board.</h1>
                <p class="lede" id="backgammon-game-summary">Loading the board and players...</p>
            </section>

            <p class="backgammon-alert" id="backgammon-game-error" role="alert" hidden></p>

            <section class="backgammon-layout" aria-label="Backgammon board and game details">
                <section class="backgammon-panel" aria-labelledby="backgammon-board-title">
                    <div class="backgammon-heading">
                        <p class="eyebrow">Live board</p>
                        <h2 id="backgammon-board-title">Position</h2>
                    </div>
                    <div class="backgammon-status-row" aria-live="polite">
                        <span class="backgammon-status" id="backgammon-turn-status">Loading</span>
                        <span class="backgammon-status" id="backgammon-seat-status">Spectating</span>
                    </div>

                    <div class="backgammon-board-wrap">
                        <div class="backgammon-board" id="backgammon-board" role="grid" aria-label="Backgammon board" aria-describedby="backgammon-board-help"></div>
                    </div>
                    <p class="backgammon-state" id="backgammon-board-help">Use Left and Right along a row, Up and Down between rows, and Home or End for a row edge. The bar and bear-off tray are reachable. Press Enter or Space to choose and Escape to clear.</p>

                    <div class="backgammon-dice-tray" aria-labelledby="backgammon-dice-title">
                        <h3 id="backgammon-dice-title">Dice</h3>
                        <div class="backgammon-dice-row" id="backgammon-dice" aria-label="Current dice"></div>
                        <p class="backgammon-dice-text" id="backgammon-roll-text" role="status" aria-live="polite">No roll yet.</p>
                    </div>

                    <div class="backgammon-button-row" aria-label="Game actions">
                        <button class="backgammon-button backgammon-button-primary" id="backgammon-roll-button" type="button" hidden>Roll</button>
                        <button class="backgammon-button" id="backgammon-undo-button" type="button" hidden>Undo</button>
                        <button class="backgammon-button" id="backgammon-end-turn-button" type="button" hidden>End turn</button>
                        <button class="backgammon-button" id="backgammon-resign-button" type="button" hidden>Resign</button>
                    </div>
                    <p class="backgammon-message" id="backgammon-board-message" role="status" aria-live="polite"></p>
                </section>

                <aside class="backgammon-stack" aria-label="Backgammon game details">
                    <section class="backgammon-panel" aria-labelledby="backgammon-players-title">
                        <div class="backgammon-heading"><p class="eyebrow">Match</p><h2 id="backgammon-players-title">Players and race</h2></div>
                        <dl class="backgammon-game-meta">
                            <dt>White</dt><dd id="backgammon-white-player">Open seat</dd>
                            <dt>Black</dt><dd id="backgammon-black-player">Open seat</dd>
                            <dt>You</dt><dd id="backgammon-viewer-player">Spectator</dd>
                            <dt>Pip count</dt><dd id="backgammon-pip-counts">White 167 · Black 167</dd>
                            <dt>Borne off</dt><dd id="backgammon-off-counts">White 0 · Black 0</dd>
                            <dt>Opening roll</dt><dd id="backgammon-opening-roll">Waiting for opponent</dd>
                        </dl>
                    </section>

                    <section class="backgammon-panel" id="backgammon-result-section" aria-labelledby="backgammon-result-title" hidden>
                        <div class="backgammon-heading"><p class="eyebrow">Game over</p><h2 id="backgammon-result-title">Result</h2></div>
                        <p id="backgammon-result-text" aria-live="assertive"></p>
                    </section>

                    <section class="backgammon-panel" id="backgammon-invite-section" aria-labelledby="backgammon-invite-title" hidden>
                        <div class="backgammon-heading"><p class="eyebrow">Opponent</p><h2 id="backgammon-invite-title">Invitation</h2></div>
                        <label class="backgammon-field" for="backgammon-invite-url"><span>Play link</span><input id="backgammon-invite-url" type="text" readonly></label>
                        <div class="backgammon-button-row">
                            <button class="backgammon-button" id="backgammon-copy-invite-button" type="button">Copy invitation</button>
                            <button class="backgammon-button" id="backgammon-new-invite-button" type="button">Create new link</button>
                        </div>
                        <p class="backgammon-message" id="backgammon-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="backgammon-panel" id="backgammon-links-section" aria-labelledby="backgammon-links-title" hidden>
                        <div class="backgammon-heading"><p class="eyebrow">Share and recover</p><h2 id="backgammon-links-title">Game links</h2></div>
                        <label class="backgammon-field" for="backgammon-watch-url"><span>Read-only watch link</span><input id="backgammon-watch-url" type="text" readonly></label>
                        <button class="backgammon-button" id="backgammon-copy-watch-button" type="button">Copy watch link</button>
                        <div class="backgammon-link-box" id="backgammon-rejoin-row" hidden>
                            <label class="backgammon-field" for="backgammon-game-rejoin-url"><span>Your private rejoin link</span><input id="backgammon-game-rejoin-url" type="text" readonly></label>
                            <button class="backgammon-button" id="backgammon-copy-rejoin-button" type="button">Copy rejoin link</button>
                        </div>
                        <p class="backgammon-message" id="backgammon-links-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="backgammon-panel" aria-labelledby="backgammon-history-title">
                        <div class="backgammon-heading"><p class="eyebrow">Turns</p><h2 id="backgammon-history-title">History</h2></div>
                        <ol class="backgammon-games" id="backgammon-turn-history" aria-live="polite"><li>No completed turns yet.</li></ol>
                    </section>
                </aside>
            </section>
            <p class="public-visually-hidden" id="backgammon-announcer" role="status" aria-live="assertive"></p>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/backgammon-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/backgammon-game.js') ?: time() ?>"></script>
</body>
</html>
