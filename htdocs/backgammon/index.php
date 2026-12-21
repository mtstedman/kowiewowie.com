<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Backgammon lobby - wowiekowie.com';
$metaDescription = 'Create a backgammon game, invite an opponent, and return to your saved seat on wowiekowie.com.';
$pageStyles = ['/assets/css/backgammon.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell backgammon-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="backgammon-page" data-backgammon-lobby>
            <section class="backgammon-hero" aria-labelledby="backgammon-title">
                <p class="eyebrow">Backgammon lobby</p>
                <h1 id="backgammon-title">Race home. Block the way.</h1>
                <p class="lede">Start a board, share an invitation, or return to your saved seat.</p>
            </section>

            <p class="backgammon-alert" id="backgammon-lobby-alert" role="alert" hidden></p>

            <section class="backgammon-layout" aria-label="Backgammon lobby">
                <div class="backgammon-stack">
                    <section class="backgammon-panel" aria-labelledby="backgammon-create-title">
                        <div class="backgammon-heading">
                            <p class="eyebrow">New match</p>
                            <h2 id="backgammon-create-title">Create a game</h2>
                        </div>
                        <p>Choose your checkers, then send the invitation to your opponent.</p>
                        <form class="backgammon-form backgammon-create-form" id="backgammon-create-form">
                            <label class="backgammon-field" for="backgammon-creator-color">
                                <span>Your color</span>
                                <select id="backgammon-creator-color" name="creator_color">
                                    <option value="white">White</option>
                                    <option value="black">Black</option>
                                    <option value="random" selected>Random</option>
                                </select>
                            </label>
                            <button class="backgammon-button backgammon-button-primary" id="backgammon-create-button" type="submit">Create game</button>
                        </form>

                        <div class="backgammon-link-box" id="backgammon-created-links" hidden>
                            <label class="backgammon-field" for="backgammon-created-invite">
                                <span>Invitation link</span>
                                <textarea id="backgammon-created-invite" rows="3" readonly></textarea>
                            </label>
                            <div class="backgammon-button-row">
                                <button class="backgammon-button" id="backgammon-copy-invite" type="button">Copy invitation</button>
                                <a class="backgammon-button backgammon-button-primary" id="backgammon-open-game" href="/backgammon/">Open game</a>
                            </div>
                        </div>
                        <p class="backgammon-message" id="backgammon-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="backgammon-panel" aria-labelledby="backgammon-games-title">
                        <div class="backgammon-heading">
                            <p class="eyebrow">Saved matches</p>
                            <h2 id="backgammon-games-title">Your games</h2>
                        </div>
                        <div class="backgammon-games" id="backgammon-games-list" aria-live="polite">
                            <p class="backgammon-state">Loading your games...</p>
                        </div>
                    </section>
                </div>

                <div class="backgammon-stack">
                    <aside class="backgammon-panel" aria-labelledby="backgammon-profile-title">
                        <div class="backgammon-heading">
                            <p class="eyebrow">Player profile</p>
                            <h2 id="backgammon-profile-title">Display name</h2>
                        </div>
                        <p class="backgammon-current-name">Playing as <strong id="backgammon-current-name">Guest player</strong></p>
                        <form class="backgammon-form" id="backgammon-profile-form">
                            <label class="backgammon-field" for="backgammon-display-name">
                                <span>Name</span>
                                <input id="backgammon-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" required>
                            </label>
                            <button class="backgammon-button" id="backgammon-save-profile" type="submit">Save name</button>
                        </form>
                        <p class="backgammon-message" id="backgammon-profile-message" role="status" aria-live="polite"></p>
                    </aside>

                    <section class="backgammon-panel" aria-labelledby="backgammon-rejoin-title">
                        <div class="backgammon-heading">
                            <p class="eyebrow">Seat recovery</p>
                            <h2 id="backgammon-rejoin-title">Use a rejoin link</h2>
                        </div>
                        <form class="backgammon-form" id="backgammon-rejoin-form">
                            <label class="backgammon-field" for="backgammon-rejoin-url">
                                <span>Rejoin link</span>
                                <input id="backgammon-rejoin-url" name="rejoin_url" type="url" inputmode="url" autocomplete="url" placeholder="https://wowiekowie.com/backgammon/game.php?id=...&amp;rejoin=..." required>
                            </label>
                            <button class="backgammon-button" id="backgammon-rejoin-button" type="submit">Rejoin game</button>
                        </form>
                        <p class="backgammon-message" id="backgammon-rejoin-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="backgammon-panel backgammon-rules" aria-labelledby="backgammon-rules-title">
                        <div class="backgammon-heading">
                            <p class="eyebrow">Quick rules</p>
                            <h2 id="backgammon-rules-title">How to play</h2>
                        </div>
                        <ul>
                            <li>White and Black travel in opposite directions around the board toward their own home boards.</li>
                            <li>Landing on a point with one opposing checker hits it and sends it to the bar.</li>
                            <li>A checker on the bar must re-enter before any other checker can move.</li>
                            <li>After all fifteen checkers reach home, bear them off with exact or permitted higher rolls.</li>
                            <li>Win a gammon when your opponent bears off none; a backgammon is worth even more when a checker remains on the bar or in your home board.</li>
                        </ul>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script type="module" src="/assets/js/backgammon-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/backgammon-index.js') ?: time() ?>"></script>
</body>
</html>
