<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Checkers - wowiekowie.com';
$metaDescription = 'Create a checkers game, invite an opponent, and return to your saved seat on wowiekowie.com.';
$pageStyles = ['/assets/css/checkers.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell checkers-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="checkers-page" data-checkers-lobby>
            <section class="checkers-hero" aria-labelledby="checkers-title">
                <p class="eyebrow">Checkers lobby</p>
                <h1 id="checkers-title">Checkers invite links.</h1>
                <p class="lede">Start a board, invite an opponent, or return to your seat with a rejoin link.</p>
            </section>

            <p class="checkers-alert" id="checkers-join-message" role="alert" hidden></p>

            <section class="checkers-layout" aria-label="Checkers lobby">
                <div class="checkers-stack">
                    <section class="checkers-panel" aria-labelledby="checkers-new-game-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">New game</p>
                            <h2 id="checkers-new-game-title">Start a board</h2>
                        </div>

                        <form class="checkers-form checkers-new-game-form" id="checkers-new-game-form">
                            <label class="checkers-field" for="checkers-creator-color">
                                <span>Your color</span>
                                <select id="checkers-creator-color" name="creator_color">
                                    <option value="black">Black (moves first)</option>
                                    <option value="red">Red</option>
                                    <option value="random" selected>Random</option>
                                </select>
                            </label>
                            <button class="checkers-button checkers-button-primary" type="submit" id="checkers-new-game-button">New game</button>
                        </form>

                        <div class="checkers-copy-box" id="checkers-invite-box" hidden>
                            <label class="checkers-field" for="checkers-invite-url">
                                <span>Invite link for your opponent</span>
                                <input id="checkers-invite-url" type="text" readonly>
                            </label>
                            <button class="checkers-button" type="button" id="checkers-copy-invite-button">Copy link</button>
                            <a class="checkers-button checkers-button-primary" id="checkers-open-game-link" href="/checkers/" hidden>Open game</a>
                        </div>

                        <p class="checkers-message" id="checkers-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="checkers-panel" aria-labelledby="checkers-games-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Your boards</p>
                            <h2 id="checkers-games-title">Your games</h2>
                        </div>
                        <div class="checkers-games-list" id="checkers-games-list" aria-live="polite">
                            <p class="checkers-state-message">Loading your games...</p>
                        </div>
                    </section>
                </div>

                <div class="checkers-stack">
                    <aside class="checkers-panel" aria-labelledby="checkers-profile-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Guest badge</p>
                            <h2 id="checkers-profile-title">Display name</h2>
                        </div>
                        <p class="checkers-current-name">Playing as <strong id="checkers-current-name">Guest player</strong></p>
                        <form class="checkers-form" id="checkers-profile-form">
                            <label class="checkers-field" for="checkers-display-name">
                                <span>Name</span>
                                <input id="checkers-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" placeholder="Guest player">
                            </label>
                            <button class="checkers-button" type="submit" id="checkers-save-name-button">Save name</button>
                        </form>
                        <p class="checkers-message" id="checkers-profile-message" role="status" aria-live="polite"></p>
                    </aside>

                    <section class="checkers-panel" aria-labelledby="checkers-rejoin-title">
                        <div class="checkers-section-heading">
                            <p class="eyebrow">Return to a seat</p>
                            <h2 id="checkers-rejoin-title">Paste a rejoin link</h2>
                        </div>
                        <form class="checkers-form" id="checkers-rejoin-form">
                            <label class="checkers-field" for="checkers-rejoin-url">
                                <span>Rejoin link</span>
                                <input id="checkers-rejoin-url" name="rejoin_url" type="url" inputmode="url" autocomplete="url" placeholder="https://wowiekowie.com/checkers/game.php?id=...&amp;rejoin=..." required>
                            </label>
                            <button class="checkers-button" type="submit" id="checkers-rejoin-button">Rejoin game</button>
                        </form>
                        <p class="checkers-message" id="checkers-rejoin-message" role="status" aria-live="polite"></p>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/checkers-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/checkers-index.js') ?: time() ?>"></script>
</body>
</html>
