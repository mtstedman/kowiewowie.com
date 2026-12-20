<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Checkers game - wowiekowie.com';
$metaDescription = 'Play an accessible online checkers game with invitations, clocks, takebacks, and durable seat links.';
$pageStyles = ['/assets/css/checkers.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell checkers-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="checkers-page checkers-game-page" data-checkers-game>
            <section class="checkers-hero" aria-labelledby="checkers-game-title">
                <p class="eyebrow"><a class="checkers-text-link" href="/checkers/">Checkers lobby</a></p>
                <h1 id="checkers-game-title">Checkers game.</h1>
                <p class="lede" id="checkers-game-summary">Loading the board and players...</p>
            </section>

            <p class="checkers-alert" id="checkers-game-error" role="alert" hidden></p>

            <section class="checkers-game-layout" aria-label="Checkers board and game details">
                <div class="checkers-board-panel checkers-panel">
                    <div class="checkers-status-row" aria-live="polite">
                        <span class="checkers-status-pill" id="checkers-turn-status">Loading</span>
                        <span class="checkers-status-pill" id="checkers-seat-status">Spectating</span>
                        <button class="checkers-button checkers-button-small" type="button" id="checkers-takeback-button" hidden>Request takeback</button>
                        <button class="checkers-button checkers-button-small" type="button" id="checkers-decline-takeback-button" hidden>Decline</button>
                        <button class="checkers-button checkers-button-small checkers-button-danger" type="button" id="checkers-resign-button" hidden>Resign</button>
                    </div>

                    <div class="checkers-board-frame">
                        <div class="checkers-board" id="checkers-board" role="grid" aria-label="Checkers board" aria-describedby="checkers-board-help"></div>
                    </div>
                    <p class="checkers-board-help" id="checkers-board-help">Use arrow keys, Home, and End to move between squares. Press Enter or Space to select a piece or landing square. Press Escape to cancel.</p>
                    <p class="checkers-message" id="checkers-board-message" role="status" aria-live="polite"></p>
                </div>

                <aside class="checkers-game-sidebar" aria-label="Checkers game details">
                    <section class="checkers-panel" aria-labelledby="checkers-players-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Players</p>
                            <h2 id="checkers-players-title">Seats and clocks</h2>
                        </div>
                        <dl class="checkers-game-meta">
                            <dt>Black</dt>
                            <dd><span id="checkers-black-player">Open seat</span><span class="checkers-clock" id="checkers-black-clock">0:00</span></dd>
                            <dt>Red</dt>
                            <dd><span id="checkers-red-player">Open seat</span><span class="checkers-clock" id="checkers-red-clock">0:00</span></dd>
                            <dt>You</dt>
                            <dd id="checkers-viewer-player">Spectator</dd>
                            <dt>Captured</dt>
                            <dd id="checkers-captured-counts">Black 0 · Red 0</dd>
                        </dl>
                    </section>

                    <section class="checkers-panel" id="checkers-result-section" aria-labelledby="checkers-result-title" hidden>
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Game over</p>
                            <h2 id="checkers-result-title">Result</h2>
                        </div>
                        <p class="checkers-result" id="checkers-result-text" aria-live="assertive"></p>
                    </section>

                    <section class="checkers-panel" id="checkers-invite-section" aria-labelledby="checkers-invite-title" hidden>
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Opponent</p>
                            <h2 id="checkers-invite-title">Invite a player</h2>
                        </div>
                        <label class="checkers-field" for="checkers-game-invite-url"><span>Play link</span><input id="checkers-game-invite-url" type="text" readonly></label>
                        <div class="checkers-button-row">
                            <button class="checkers-button" type="button" id="checkers-copy-game-invite-button">Copy invite</button>
                            <button class="checkers-button checkers-button-small" type="button" id="checkers-new-game-invite-button">New invite</button>
                        </div>
                        <p class="checkers-message" id="checkers-game-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="checkers-panel" id="checkers-links-section" aria-labelledby="checkers-links-title" hidden>
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Share and recover</p>
                            <h2 id="checkers-links-title">Game links</h2>
                        </div>
                        <label class="checkers-field" for="checkers-spectator-url"><span>Spectator link</span><input id="checkers-spectator-url" type="text" readonly placeholder="Create a read-only link"></label>
                        <div class="checkers-button-row">
                            <button class="checkers-button checkers-button-small" type="button" id="checkers-create-spectator-button">Create spectator link</button>
                            <button class="checkers-button checkers-button-small" type="button" id="checkers-copy-spectator-button" disabled>Copy</button>
                        </div>
                        <label class="checkers-field" for="checkers-game-rejoin-url"><span>Your rejoin link</span><input id="checkers-game-rejoin-url" type="text" readonly></label>
                        <button class="checkers-button checkers-button-small" type="button" id="checkers-copy-game-rejoin-button">Copy rejoin link</button>
                        <p class="checkers-message" id="checkers-links-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="checkers-panel" aria-labelledby="checkers-profile-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Guest badge</p>
                            <h2 id="checkers-profile-title">Display name and alerts</h2>
                        </div>
                        <form class="checkers-form checkers-profile-form" id="checkers-game-profile-form">
                            <label class="checkers-field" for="checkers-game-display-name"><span>Name</span><input id="checkers-game-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname"></label>
                            <button class="checkers-button checkers-button-small" type="submit" id="checkers-game-save-name-button">Save</button>
                        </form>
                        <label class="checkers-notification-control" for="checkers-turn-notifications"><input id="checkers-turn-notifications" type="checkbox"> <span>Notify me when it is my turn</span></label>
                        <p class="checkers-message" id="checkers-profile-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="checkers-panel" aria-labelledby="checkers-moves-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Moves</p>
                            <h2 id="checkers-moves-title">History</h2>
                        </div>
                        <ol class="checkers-move-list" id="checkers-move-list" aria-live="polite"><li>No moves yet.</li></ol>
                    </section>
                </aside>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/checkers-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/checkers-game.js') ?: time() ?>"></script>
</body>
</html>
