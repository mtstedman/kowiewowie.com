<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Guess Who game - wowiekowie.com';
$metaDescription = 'Play a two-player Guess Who game, ask questions, flip portraits, and make your guess.';
$pageStyles = ['/assets/css/guess-who.css', '/assets/css/guess-who-game.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell guess-who-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="guess-who-page guess-who-game-page" data-guess-who-game data-phase="loading">
            <section class="guess-who-hero" aria-labelledby="guess-who-game-title">
                <p class="eyebrow"><a class="guess-who-text-link" href="/guess-who/">Guess Who lobby</a></p>
                <h1 id="guess-who-game-title">Guess Who game.</h1>
                <p class="lede" id="guess-who-game-summary">Loading the mystery board...</p>
            </section>

            <p class="guess-who-alert" id="guess-who-game-error" role="alert" hidden></p>

            <section class="guess-who-game-layout" aria-label="Guess Who board and game details">
                <div class="guess-who-board-panel guess-who-panel">
                    <div class="guess-who-status-row" aria-live="polite">
                        <span class="guess-who-status-pill" id="guess-who-turn-status">Loading</span>
                        <span class="guess-who-status-pill" id="guess-who-game-status">Loading</span>
                        <span class="guess-who-status-pill" id="guess-who-seat-status">Spectating</span>
                        <button class="guess-who-button guess-who-button-small guess-who-button-danger" type="button" id="guess-who-resign-button" hidden>Resign</button>
                    </div>

                    <div class="guess-who-board-toolbar" id="guess-who-spectator-board-controls" hidden>
                        <span>Viewing board</span>
                        <div class="guess-who-button-row" role="group" aria-label="Choose a board to view">
                            <button class="guess-who-button guess-who-button-small" type="button" id="guess-who-view-red-button">Red</button>
                            <button class="guess-who-button guess-who-button-small" type="button" id="guess-who-view-blue-button">Blue</button>
                        </div>
                    </div>

                    <div class="guess-who-board" id="guess-who-board" role="group" aria-label="Guess Who character board" aria-describedby="guess-who-board-help"></div>
                    <p class="guess-who-board-help" id="guess-who-board-help">Use arrow keys, Home, and End to move through portraits. Press Enter or Space to select a standing character.</p>
                    <p class="guess-who-message" id="guess-who-board-message" role="status" aria-live="polite"></p>

                    <div class="guess-who-guess-controls" id="guess-who-guess-controls" hidden>
                        <button class="guess-who-button guess-who-button-primary" type="button" id="guess-who-guess-button" disabled>Guess selected character</button>
                        <div class="guess-who-confirm" id="guess-who-guess-confirm" hidden>
                            <p id="guess-who-guess-confirm-text">A wrong guess loses the game. Are you sure?</p>
                            <div class="guess-who-button-row">
                                <button class="guess-who-button guess-who-button-danger" type="button" id="guess-who-confirm-guess-button">Confirm guess</button>
                                <button class="guess-who-button" type="button" id="guess-who-cancel-guess-button">Cancel</button>
                            </div>
                        </div>
                    </div>
                </div>

                <aside class="guess-who-game-sidebar" aria-label="Guess Who game details">
                    <section class="guess-who-detail-section" id="guess-who-result-section" aria-labelledby="guess-who-result-title" hidden>
                        <div class="guess-who-section-heading"><p class="eyebrow">Game over</p><h2 id="guess-who-result-title">Result</h2></div>
                        <p class="guess-who-result" id="guess-who-result-text" aria-live="assertive"></p>
                        <div class="guess-who-secret-grid" id="guess-who-revealed-secrets"></div>
                    </section>

                    <section class="guess-who-detail-section" id="guess-who-secret-section" aria-labelledby="guess-who-secret-title" hidden>
                        <div class="guess-who-section-heading"><p class="eyebrow">Keep it hidden</p><h2 id="guess-who-secret-title">Your secret character</h2></div>
                        <div id="guess-who-own-secret"></div>
                    </section>

                    <section class="guess-who-detail-section" id="guess-who-questions-section" aria-labelledby="guess-who-questions-title" hidden>
                        <div class="guess-who-section-heading"><p class="eyebrow">Ask</p><h2 id="guess-who-questions-title">Questions</h2></div>
                        <div class="guess-who-question-groups" id="guess-who-question-groups"></div>
                    </section>

                    <section class="guess-who-detail-section" aria-labelledby="guess-who-players-title">
                        <div class="guess-who-section-heading"><p class="eyebrow">Players</p><h2 id="guess-who-players-title">Seats</h2></div>
                        <dl class="guess-who-meta">
                            <dt>Red</dt><dd id="guess-who-red-player">Open seat</dd>
                            <dt>Blue</dt><dd id="guess-who-blue-player">Open seat</dd>
                            <dt>You</dt><dd id="guess-who-viewer-player">Spectator</dd>
                        </dl>
                    </section>

                    <section class="guess-who-detail-section" id="guess-who-invite-section" aria-labelledby="guess-who-invite-title" hidden>
                        <div class="guess-who-section-heading"><p class="eyebrow">Opponent</p><h2 id="guess-who-invite-title">Invite a player</h2></div>
                        <label class="guess-who-field" for="guess-who-game-invite-url"><span>Play link</span><input id="guess-who-game-invite-url" type="text" readonly></label>
                        <div class="guess-who-button-row">
                            <button class="guess-who-button" type="button" id="guess-who-copy-invite-button">Copy invite</button>
                            <button class="guess-who-button guess-who-button-small" type="button" id="guess-who-new-invite-button">New link</button>
                        </div>
                        <p class="guess-who-message" id="guess-who-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="guess-who-detail-section" id="guess-who-links-section" aria-labelledby="guess-who-links-title" hidden>
                        <div class="guess-who-section-heading"><p class="eyebrow">Share and recover</p><h2 id="guess-who-links-title">Game links</h2></div>
                        <label class="guess-who-field" for="guess-who-spectator-url"><span>Spectator link</span><input id="guess-who-spectator-url" type="text" readonly placeholder="Create a read-only link"></label>
                        <div class="guess-who-button-row">
                            <button class="guess-who-button guess-who-button-small" type="button" id="guess-who-create-spectator-button">Create spectator link</button>
                            <button class="guess-who-button guess-who-button-small" type="button" id="guess-who-copy-spectator-button" disabled>Copy</button>
                        </div>
                        <label class="guess-who-field" for="guess-who-game-rejoin-url"><span>Your rejoin link</span><input id="guess-who-game-rejoin-url" type="text" readonly></label>
                        <button class="guess-who-button guess-who-button-small" type="button" id="guess-who-copy-rejoin-button">Copy rejoin link</button>
                        <p class="guess-who-message" id="guess-who-links-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="guess-who-detail-section" aria-labelledby="guess-who-profile-title">
                        <div class="guess-who-section-heading"><p class="eyebrow">Player card</p><h2 id="guess-who-profile-title">Display name and alerts</h2></div>
                        <form class="guess-who-form guess-who-profile-form" id="guess-who-game-profile-form">
                            <label class="guess-who-field" for="guess-who-game-display-name"><span>Name</span><input id="guess-who-game-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname"></label>
                            <button class="guess-who-button guess-who-button-small" type="submit" id="guess-who-save-name-button">Save</button>
                        </form>
                        <label class="guess-who-notification-control" for="guess-who-turn-notifications"><input id="guess-who-turn-notifications" type="checkbox"> <span>Notify me when it is my turn</span></label>
                        <p class="guess-who-message" id="guess-who-profile-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="guess-who-detail-section" aria-labelledby="guess-who-history-title">
                        <div class="guess-who-section-heading"><p class="eyebrow">Turns</p><h2 id="guess-who-history-title">Question and guess history</h2></div>
                        <ol class="guess-who-history" id="guess-who-turn-history" aria-live="polite"><li>No turns yet.</li></ol>
                    </section>
                </aside>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/guess-who-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/guess-who-game.js') ?: time() ?>"></script>
</body>
</html>
