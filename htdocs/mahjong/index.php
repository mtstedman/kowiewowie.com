<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Mahjong lobby - wowiekowie.com';
$metaDescription = 'Create a four-player mahjong table, invite friends, and return to your saved seat on wowiekowie.com.';
$pageStyles = ['/assets/css/mahjong.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell mahjong-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="mahjong-page" data-mahjong-lobby>
            <section class="mahjong-hero" aria-labelledby="mahjong-title">
                <p class="eyebrow">Mahjong lobby</p>
                <h1 id="mahjong-title">Gather four winds. Build a winning hand.</h1>
                <p class="lede">Open a table, invite three players, or return to your saved seat.</p>
                <img class="mahjong-hero-image" src="/assets/img/games/mahjong-hall.png" alt="Illustrated mahjong table mid-game" width="2816" height="1584" loading="lazy" decoding="async">
            </section>

            <p class="mahjong-alert" id="mahjong-lobby-alert" role="alert" hidden></p>

            <section class="mahjong-layout" aria-label="Mahjong lobby">
                <div class="mahjong-stack">
                    <section class="mahjong-panel" aria-labelledby="mahjong-create-title">
                        <div class="mahjong-heading">
                            <p class="eyebrow">New table</p>
                            <h2 id="mahjong-create-title">Create a game</h2>
                        </div>
                        <p>You will take the East seat. Share one invitation with up to three other players.</p>
                        <form class="mahjong-form mahjong-create-form" id="mahjong-create-form">
                            <button class="mahjong-button mahjong-button-primary" id="mahjong-create-button" type="submit">Create game</button>
                        </form>

                        <div class="mahjong-link-box" id="mahjong-created-links" hidden>
                            <label class="mahjong-field" for="mahjong-created-invite">
                                <span>Invitation link</span>
                                <textarea id="mahjong-created-invite" rows="3" readonly></textarea>
                            </label>
                            <div class="mahjong-button-row">
                                <button class="mahjong-button" id="mahjong-copy-invite" type="button">Copy invitation</button>
                                <a class="mahjong-button mahjong-button-primary" id="mahjong-open-game" href="/mahjong/">Open game</a>
                            </div>
                        </div>
                        <p class="mahjong-message" id="mahjong-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="mahjong-panel" aria-labelledby="mahjong-games-title">
                        <div class="mahjong-heading">
                            <p class="eyebrow">Saved tables</p>
                            <h2 id="mahjong-games-title">Your games</h2>
                        </div>
                        <div class="mahjong-games" id="mahjong-games-list" aria-live="polite">
                            <p class="mahjong-state">Loading your games...</p>
                        </div>
                    </section>
                </div>

                <div class="mahjong-stack">
                    <aside class="mahjong-panel" aria-labelledby="mahjong-profile-title">
                        <div class="mahjong-heading">
                            <p class="eyebrow">Player profile</p>
                            <h2 id="mahjong-profile-title">Display name</h2>
                        </div>
                        <p class="mahjong-current-name">Playing as <strong id="mahjong-current-name">Guest player</strong></p>
                        <form class="mahjong-form" id="mahjong-profile-form">
                            <label class="mahjong-field" for="mahjong-display-name">
                                <span>Name</span>
                                <input id="mahjong-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" required>
                            </label>
                            <button class="mahjong-button" id="mahjong-save-profile" type="submit">Save name</button>
                        </form>
                        <p class="mahjong-message" id="mahjong-profile-message" role="status" aria-live="polite"></p>
                    </aside>

                    <section class="mahjong-panel" aria-labelledby="mahjong-rejoin-title">
                        <div class="mahjong-heading">
                            <p class="eyebrow">Seat recovery</p>
                            <h2 id="mahjong-rejoin-title">Use a rejoin link</h2>
                        </div>
                        <form class="mahjong-form" id="mahjong-rejoin-form">
                            <label class="mahjong-field" for="mahjong-rejoin-url">
                                <span>Rejoin link</span>
                                <input id="mahjong-rejoin-url" name="rejoin_url" type="url" inputmode="url" autocomplete="url" placeholder="https://wowiekowie.com/mahjong/game.php?id=...&amp;rejoin=..." required>
                            </label>
                            <button class="mahjong-button" id="mahjong-rejoin-button" type="submit">Rejoin game</button>
                        </form>
                        <p class="mahjong-message" id="mahjong-rejoin-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="mahjong-panel mahjong-rules" aria-labelledby="mahjong-rules-title">
                        <div class="mahjong-heading">
                            <p class="eyebrow">Quick rules</p>
                            <h2 id="mahjong-rules-title">How to play</h2>
                        </div>
                        <ul>
                            <li>Each player begins with thirteen tiles; East begins with fourteen and discards first.</li>
                            <li>On your turn, draw a tile and discard one unless you claim a legal set.</li>
                            <li>Build four sets and a pair, using concealed tiles or claimed chows, pungs, and kongs.</li>
                            <li>The first player to complete a legal hand declares mahjong and wins the hand.</li>
                        </ul>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/mahjong-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/mahjong-index.js') ?: time() ?>"></script>
</body>
</html>
