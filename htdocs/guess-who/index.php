<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Guess Who? - wowiekowie.com';
$metaDescription = 'Create a multiplayer Guess Who game, invite an opponent, and return to your saved seat on wowiekowie.com.';
$pageStyles = ['/assets/css/guess-who.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell guess-who-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="guess-who-page" data-guess-who-lobby>
            <section class="guess-who-hero" aria-labelledby="guess-who-title">
                <p class="eyebrow">Guess Who lobby</p>
                <h1 id="guess-who-title">Mystery faces, shared by invite.</h1>
                <p class="lede">Start a board, invite an opponent, or return to your seat with a rejoin link.</p>
            </section>

            <p class="guess-who-alert" id="guess-who-join-message" role="alert" hidden></p>

            <section class="guess-who-layout" aria-label="Guess Who lobby">
                <div class="guess-who-stack">
                    <section class="guess-who-panel" aria-labelledby="guess-who-new-game-title">
                        <div class="guess-who-section-heading">
                            <p class="eyebrow">New game</p>
                            <h2 id="guess-who-new-game-title">Deal the characters</h2>
                        </div>

                        <form class="guess-who-form guess-who-new-game-form" id="guess-who-new-game-form">
                            <label class="guess-who-field" for="guess-who-creator-color">
                                <span>Your board</span>
                                <select id="guess-who-creator-color" name="creator_color">
                                    <option value="red">Red</option>
                                    <option value="blue">Blue</option>
                                    <option value="random" selected>Random</option>
                                </select>
                            </label>
                            <button class="guess-who-button guess-who-button-primary" type="submit" id="guess-who-new-game-button">New game</button>
                        </form>

                        <div class="guess-who-copy-box" id="guess-who-invite-box" hidden>
                            <label class="guess-who-field" for="guess-who-invite-url">
                                <span>Invite link for your opponent</span>
                                <input id="guess-who-invite-url" type="text" readonly>
                            </label>
                            <button class="guess-who-button" type="button" id="guess-who-copy-invite-button">Copy link</button>
                            <a class="guess-who-button guess-who-button-primary" id="guess-who-open-game-link" href="/guess-who/" hidden>Open game</a>
                        </div>

                        <p class="guess-who-message" id="guess-who-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="guess-who-panel" aria-labelledby="guess-who-games-title">
                        <div class="guess-who-section-heading">
                            <p class="eyebrow">Your boards</p>
                            <h2 id="guess-who-games-title">Your games</h2>
                        </div>
                        <div class="guess-who-games-list" id="guess-who-games-list" aria-live="polite">
                            <p class="guess-who-state-message">Loading your games...</p>
                        </div>
                    </section>
                </div>

                <div class="guess-who-stack">
                    <aside class="guess-who-panel" aria-labelledby="guess-who-profile-title">
                        <div class="guess-who-section-heading">
                            <p class="eyebrow">Player card</p>
                            <h2 id="guess-who-profile-title">Display name</h2>
                        </div>
                        <p class="guess-who-current-name">Playing as <strong id="guess-who-current-name">Guest player</strong></p>
                        <form class="guess-who-form" id="guess-who-profile-form">
                            <label class="guess-who-field" for="guess-who-display-name">
                                <span>Name</span>
                                <input id="guess-who-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" placeholder="Guest player">
                            </label>
                            <button class="guess-who-button" type="submit" id="guess-who-save-name-button">Save name</button>
                        </form>
                        <p class="guess-who-message" id="guess-who-profile-message" role="status" aria-live="polite"></p>
                    </aside>

                    <section class="guess-who-panel" aria-labelledby="guess-who-rejoin-title">
                        <div class="guess-who-section-heading">
                            <p class="eyebrow">Return to a seat</p>
                            <h2 id="guess-who-rejoin-title">Paste a rejoin link</h2>
                        </div>
                        <form class="guess-who-form" id="guess-who-rejoin-form">
                            <label class="guess-who-field" for="guess-who-rejoin-url">
                                <span>Rejoin link</span>
                                <input id="guess-who-rejoin-url" name="rejoin_url" type="url" inputmode="url" autocomplete="url" placeholder="https://wowiekowie.com/guess-who/game.php?id=...&amp;rejoin=..." required>
                            </label>
                            <button class="guess-who-button" type="submit" id="guess-who-rejoin-button">Rejoin game</button>
                        </form>
                        <p class="guess-who-message" id="guess-who-rejoin-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="guess-who-panel guess-who-detail-section" aria-labelledby="guess-who-how-to-title">
                        <div class="guess-who-section-heading">
                            <p class="eyebrow">Quick rules</p>
                            <h2 id="guess-who-how-to-title">How to play</h2>
                        </div>
                        <ol class="guess-who-rules">
                            <li>Each player is dealt a secret character at random.</li>
                            <li>Ask one yes-or-no question on each turn.</li>
                            <li>Characters ruled out by the answer flip down automatically.</li>
                            <li>Guess when you are ready, but a wrong guess loses the game.</li>
                        </ol>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/guess-who-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/guess-who-index.js') ?: time() ?>"></script>
</body>
</html>
