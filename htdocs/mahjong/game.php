<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Mahjong game - wowiekowie.com';
$metaDescription = 'Play an accessible four-player Mahjong hand with original generated tile artwork.';
$pageStyles = ['/assets/css/mahjong.css', '/assets/css/mahjong-game.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell mahjong-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="mahjong-page" data-mahjong-game>
            <section class="mahjong-hero" aria-labelledby="mahjong-game-title">
                <p class="eyebrow"><a class="mahjong-text-link" href="/mahjong/">Mahjong lobby</a></p>
                <h1 id="mahjong-game-title">Mahjong table.</h1>
                <p class="lede" id="mahjong-game-summary">Loading the table and players...</p>
            </section>

            <p class="mahjong-alert" id="mahjong-game-error" role="alert" hidden></p>

            <section class="mahjong-game-layout" aria-label="Mahjong table and game details">
                <section class="mahjong-panel" aria-labelledby="mahjong-board-title">
                    <div class="mahjong-heading"><p class="eyebrow">Live table</p><h2 id="mahjong-board-title">Tiles</h2></div>
                    <div class="mahjong-status-row" aria-live="polite">
                        <span class="mahjong-status" id="mahjong-turn-status">Loading</span>
                        <span class="mahjong-status" id="mahjong-seat-status">Spectating</span>
                    </div>
                    <div class="mahjong-board-wrap">
                        <div class="mahjong-board" id="mahjong-board" aria-label="Mahjong table" aria-describedby="mahjong-board-help"></div>
                    </div>
                    <p class="mahjong-state" id="mahjong-board-help">In your hand, use the arrow keys to move between tiles, Enter or Space to select, and Escape to clear the selection.</p>
                    <div class="mahjong-action-grid" aria-label="Game actions">
                        <button class="mahjong-button mahjong-button-primary" id="mahjong-discard-button" type="button" hidden>Discard</button>
                        <button class="mahjong-button" id="mahjong-kong-button" type="button" hidden>Kong</button>
                        <button class="mahjong-button" id="mahjong-win-button" type="button" hidden>Win</button>
                        <button class="mahjong-button" id="mahjong-pung-button" type="button" hidden>Pung</button>
                        <button class="mahjong-button" id="mahjong-chow-button" type="button" hidden>Chow</button>
                        <button class="mahjong-button" id="mahjong-pass-button" type="button" hidden>Pass</button>
                        <button class="mahjong-button" id="mahjong-resign-button" type="button" hidden>Resign</button>
                    </div>
                    <p class="mahjong-message" id="mahjong-board-message" role="status" aria-live="polite"></p>
                </section>

                <aside class="mahjong-stack" aria-label="Mahjong game details">
                    <section class="mahjong-panel" aria-labelledby="mahjong-players-title">
                        <div class="mahjong-heading"><p class="eyebrow">Hand</p><h2 id="mahjong-players-title">Players and state</h2></div>
                        <dl class="mahjong-game-meta">
                            <dt>East</dt><dd id="mahjong-east-player">Open seat</dd>
                            <dt>South</dt><dd id="mahjong-south-player">Open seat</dd>
                            <dt>West</dt><dd id="mahjong-west-player">Open seat</dd>
                            <dt>North</dt><dd id="mahjong-north-player">Open seat</dd>
                            <dt>You</dt><dd id="mahjong-viewer-player">Spectator</dd>
                            <dt>Phase</dt><dd id="mahjong-phase">Waiting</dd>
                            <dt>Wall</dt><dd><span id="mahjong-wall-remaining">0</span> tiles</dd>
                        </dl>
                    </section>

                    <section class="mahjong-panel" id="mahjong-result-section" aria-labelledby="mahjong-result-title" hidden>
                        <div class="mahjong-heading"><p class="eyebrow">Hand over</p><h2 id="mahjong-result-title">Result</h2></div>
                        <p id="mahjong-result-text" aria-live="assertive"></p>
                    </section>

                    <section class="mahjong-panel" id="mahjong-invite-section" aria-labelledby="mahjong-invite-title" hidden>
                        <div class="mahjong-heading"><p class="eyebrow">Players</p><h2 id="mahjong-invite-title">Invitation</h2></div>
                        <label class="mahjong-field" for="mahjong-invite-url"><span>Reusable play link</span><input id="mahjong-invite-url" type="text" readonly></label>
                        <div class="mahjong-button-row"><button class="mahjong-button" id="mahjong-copy-invite-button" type="button">Copy invitation</button><button class="mahjong-button" id="mahjong-new-invite-button" type="button">Create new link</button></div>
                        <p class="mahjong-message" id="mahjong-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="mahjong-panel" aria-labelledby="mahjong-links-title">
                        <div class="mahjong-heading"><p class="eyebrow">Share and recover</p><h2 id="mahjong-links-title">Game links</h2></div>
                        <label class="mahjong-field" for="mahjong-watch-url"><span>Read-only watch link</span><input id="mahjong-watch-url" type="text" readonly></label>
                        <button class="mahjong-button" id="mahjong-copy-watch-button" type="button">Copy watch link</button>
                        <div class="mahjong-link-box" id="mahjong-rejoin-row" hidden>
                            <label class="mahjong-field" for="mahjong-game-rejoin-url"><span>Your private rejoin link</span><input id="mahjong-game-rejoin-url" type="text" readonly></label>
                            <button class="mahjong-button" id="mahjong-copy-rejoin-button" type="button">Copy rejoin link</button>
                        </div>
                        <p class="mahjong-message" id="mahjong-links-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="mahjong-panel" aria-labelledby="mahjong-history-title">
                        <div class="mahjong-heading"><p class="eyebrow">Actions</p><h2 id="mahjong-history-title">History</h2></div>
                        <ol class="mahjong-history" id="mahjong-history" aria-live="polite"><li>No moves yet.</li></ol>
                    </section>
                </aside>
            </section>
            <p class="public-visually-hidden" id="mahjong-announcer" role="status" aria-live="assertive"></p>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/mahjong-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/mahjong-game.js') ?: time() ?>"></script>
</body>
</html>
