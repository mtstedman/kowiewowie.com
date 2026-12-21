<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Hearthmere game - wowiekowie.com';
$metaDescription = 'Play Hearthmere around a lantern-lit island with accessible board targets, private hands, trades, tidings, and seat recovery.';
$pageStyles = ['/assets/css/hearthmere.css', '/assets/css/hearthmere-game.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="hearthmere-page hearthmere-game-page" data-hearthmere-game data-phase="loading">
            <section class="hearthmere-hero" aria-labelledby="hearthmere-game-title">
                <p class="eyebrow"><a class="hearthmere-text-link" href="/hearthmere/">Hearthmere lobby</a></p>
                <h1 id="hearthmere-game-title">The lanterns are gathering at the mere.</h1>
                <p class="hearthmere-lede" id="hearthmere-game-summary">Loading the settlement...</p>
            </section>

            <p class="hearthmere-alert" id="hearthmere-game-error" role="alert" hidden></p>

            <section class="hearthmere-game-layout" aria-label="Hearthmere board and game details">
                <section class="hearthmere-panel hearthmere-board-panel" aria-labelledby="hearthmere-board-title">
                    <div class="hearthmere-heading"><p class="eyebrow">Misty island</p><h2 id="hearthmere-board-title">Hearthmere board</h2></div>
                    <div class="hearthmere-status-row">
                        <span class="hearthmere-status" id="hearthmere-turn-status">Loading</span>
                        <span class="hearthmere-status" id="hearthmere-viewer-status">Spectating</span>
                        <span class="hearthmere-dice" id="hearthmere-dice" aria-label="Dice have not been rolled">—</span>
                    </div>
                    <div class="hearthmere-board-scroll" id="hearthmere-board-scroll" tabindex="0" aria-label="Scrollable Hearthmere island">
                        <div class="hearthmere-board" id="hearthmere-board" role="group" aria-label="Hearthmere island board" aria-describedby="hearthmere-board-help"></div>
                    </div>
                    <p class="hearthmere-board-help" id="hearthmere-board-help">Offered hexes, vertices, and edges are focusable. Use Tab, then Enter or Space to select. The equivalent labelled target controls remain available below the board.</p>

                    <section class="hearthmere-action-panel" id="hearthmere-action-panel" aria-labelledby="hearthmere-actions-title">
                        <div class="hearthmere-heading"><p class="eyebrow">Your move</p><h2 id="hearthmere-actions-title">Actions</h2></div>
                        <p id="hearthmere-action-guidance">Waiting for the shore...</p>
                        <div class="hearthmere-button-row" id="hearthmere-simple-actions">
                            <button class="hearthmere-button hearthmere-button-primary" id="hearthmere-start-button" type="button" hidden>Start game</button>
                            <button class="hearthmere-button hearthmere-button-primary" id="hearthmere-roll-button" type="button" hidden>Roll dice</button>
                            <button class="hearthmere-button" id="hearthmere-build-trail-button" type="button" hidden>Build trail</button>
                            <button class="hearthmere-button" id="hearthmere-build-cottage-button" type="button" hidden>Build cottage</button>
                            <button class="hearthmere-button" id="hearthmere-build-hall-button" type="button" hidden>Build hall</button>
                            <button class="hearthmere-button" id="hearthmere-buy-tiding-button" type="button" hidden>Buy tiding</button>
                            <button class="hearthmere-button" id="hearthmere-end-turn-button" type="button" hidden>End turn</button>
                            <button class="hearthmere-button hearthmere-button-danger" id="hearthmere-leave-button" type="button" hidden>Leave game</button>
                        </div>
                        <form class="hearthmere-target-form" id="hearthmere-target-form" hidden>
                            <p id="hearthmere-target-instructions"></p>
                            <label class="hearthmere-field" for="hearthmere-target-select"><span>Board target</span><select id="hearthmere-target-select"></select></label>
                            <label class="hearthmere-field" id="hearthmere-secondary-field" for="hearthmere-secondary-select" hidden><span id="hearthmere-secondary-label">Second choice</span><select id="hearthmere-secondary-select"></select></label>
                            <div class="hearthmere-button-row">
                                <button class="hearthmere-button hearthmere-button-primary" id="hearthmere-confirm-target" type="submit">Confirm</button>
                                <button class="hearthmere-button" id="hearthmere-cancel-target" type="button">Cancel selection</button>
                            </div>
                        </form>
                        <p class="hearthmere-message" id="hearthmere-action-message" role="status" aria-live="polite"></p>
                    </section>
                </section>

                <aside class="hearthmere-game-sidebar" aria-label="Hearthmere game details">
                    <section class="hearthmere-panel" id="hearthmere-result-section" aria-labelledby="hearthmere-result-title" hidden>
                        <div class="hearthmere-heading"><p class="eyebrow">Final lantern</p><h2 id="hearthmere-result-title">Final result</h2></div>
                        <p class="hearthmere-result" id="hearthmere-result"></p>
                    </section>

                    <section class="hearthmere-panel" aria-labelledby="hearthmere-seats-title">
                        <div class="hearthmere-heading"><p class="eyebrow">Settlers</p><h2 id="hearthmere-seats-title">Seats</h2></div>
                        <ol class="hearthmere-seat-list" id="hearthmere-seat-list"><li>Loading seats...</li></ol>
                    </section>

                    <section class="hearthmere-panel" id="hearthmere-links-section" aria-labelledby="hearthmere-links-title" hidden>
                        <div class="hearthmere-heading"><p class="eyebrow">Invite and recover</p><h2 id="hearthmere-links-title">Game links</h2></div>
                        <label class="hearthmere-field" for="hearthmere-game-invite"><span>Invitation link</span><input id="hearthmere-game-invite" type="text" readonly></label>
                        <div class="hearthmere-button-row">
                            <button class="hearthmere-button" id="hearthmere-create-invite" type="button">Create invitation</button>
                            <button class="hearthmere-button" id="hearthmere-copy-invite" type="button">Copy invitation</button>
                        </div>
                        <label class="hearthmere-field" for="hearthmere-game-spectate"><span>Spectator link</span><input id="hearthmere-game-spectate" type="text" readonly></label>
                        <button class="hearthmere-button" id="hearthmere-copy-spectate" type="button">Copy spectator link</button>
                        <label class="hearthmere-field" for="hearthmere-game-recovery"><span>Your private recovery link</span><input id="hearthmere-game-recovery" type="text" readonly></label>
                        <button class="hearthmere-button" id="hearthmere-copy-recovery" type="button">Copy recovery link</button>
                        <p class="hearthmere-message" id="hearthmere-links-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="hearthmere-panel" id="hearthmere-hand-section" aria-labelledby="hearthmere-hand-title" hidden>
                        <div class="hearthmere-heading"><p class="eyebrow">Private</p><h2 id="hearthmere-hand-title">Your hand and trades</h2></div>
                        <div id="hearthmere-hand"></div>
                    </section>

                    <section class="hearthmere-panel" aria-labelledby="hearthmere-log-title">
                        <div class="hearthmere-heading"><p class="eyebrow">Village chronicle</p><h2 id="hearthmere-log-title">Log</h2></div>
                        <ol class="hearthmere-log" id="hearthmere-log" aria-live="polite"><li>No actions yet.</li></ol>
                    </section>
                </aside>
            </section>
            <p class="public-visually-hidden" id="hearthmere-announcer" role="status" aria-live="assertive"></p>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/hearthmere-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/hearthmere-game.js') ?: time() ?>"></script>
</body>
</html>
