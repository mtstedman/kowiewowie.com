<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Blokus lobby - wowiekowie.com';
$metaDescription = 'Create or join a four-player Blokus game and recover your saved seat.';
$pageStyles = ['/assets/css/blokus.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell blokus-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="blokus-page" data-blokus-lobby>
            <section class="blokus-hero" aria-labelledby="blokus-title">
                <p class="eyebrow">Four-player board game</p>
                <h1 id="blokus-title">Blokus lobby.</h1>
                <p class="lede">Start in blue, invite three players, or return to a saved seat.</p>
            </section>

            <p class="blokus-alert" id="blokus-lobby-alert" role="alert" hidden></p>

            <section class="blokus-lobby-layout" aria-label="Blokus lobby">
                <div class="blokus-stack">
                    <section class="blokus-panel" aria-labelledby="blokus-create-title">
                        <div class="blokus-heading"><p class="eyebrow">New table</p><h2 id="blokus-create-title">Create a game</h2></div>
                        <p>Blue moves first. The game starts automatically when all four colors are seated.</p>
                        <button class="blokus-button blokus-button-primary" id="blokus-create-button" type="button">Create game</button>
                        <div class="blokus-link-box" id="blokus-created-links" hidden>
                            <label class="blokus-field" for="blokus-created-invite"><span>Invite link for the next player</span><input id="blokus-created-invite" type="text" readonly></label>
                            <div class="blokus-button-row">
                                <button class="blokus-button" id="blokus-copy-created-invite" type="button">Copy invite</button>
                                <a class="blokus-button blokus-button-primary" id="blokus-open-created-game" href="/blokus/">Open game</a>
                            </div>
                        </div>
                        <p class="blokus-message" id="blokus-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="blokus-panel" aria-labelledby="blokus-games-title">
                        <div class="blokus-heading"><p class="eyebrow">Saved tables</p><h2 id="blokus-games-title">Your games</h2></div>
                        <div class="blokus-games" id="blokus-games-list" aria-live="polite"><p class="blokus-state">Loading your games...</p></div>
                    </section>
                </div>

                <div class="blokus-stack">
                    <section class="blokus-panel" aria-labelledby="blokus-profile-title">
                        <div class="blokus-heading"><p class="eyebrow">Player profile</p><h2 id="blokus-profile-title">Display name</h2></div>
                        <p class="blokus-current-name">Playing as <strong id="blokus-current-name">Guest player</strong></p>
                        <form class="blokus-form" id="blokus-profile-form">
                            <label class="blokus-field" for="blokus-display-name"><span>Name</span><input id="blokus-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" required></label>
                            <button class="blokus-button" id="blokus-save-profile" type="submit">Save name</button>
                        </form>
                        <p class="blokus-message" id="blokus-profile-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="blokus-panel" aria-labelledby="blokus-join-title">
                        <div class="blokus-heading"><p class="eyebrow">Claim a color</p><h2 id="blokus-join-title">Use an invite</h2></div>
                        <form class="blokus-form" id="blokus-invite-form">
                            <label class="blokus-field" for="blokus-invite-value"><span>Invite link or token</span><input id="blokus-invite-value" type="text" autocomplete="off" required></label>
                            <button class="blokus-button blokus-button-primary" id="blokus-claim-invite" type="submit">Claim next seat</button>
                        </form>
                        <p class="blokus-message" id="blokus-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="blokus-panel" aria-labelledby="blokus-recovery-title">
                        <div class="blokus-heading"><p class="eyebrow">Seat recovery</p><h2 id="blokus-recovery-title">Recover a seat</h2></div>
                        <form class="blokus-form" id="blokus-recovery-form">
                            <label class="blokus-field" for="blokus-recovery-value"><span>Recovery link or token</span><input id="blokus-recovery-value" type="text" autocomplete="off" required></label>
                            <button class="blokus-button" id="blokus-recover-seat" type="submit">Recover seat</button>
                        </form>
                        <p class="blokus-message" id="blokus-recovery-message" role="status" aria-live="polite"></p>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/blokus-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/blokus-index.js') ?: time() ?>"></script>
</body>
</html>
