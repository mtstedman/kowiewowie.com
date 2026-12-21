<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Hearthmere lobby - wowiekowie.com';
$metaDescription = 'Create a two to four player Hearthmere table, join by invitation, or recover your seat.';
$pageStyles = ['/assets/css/hearthmere.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="hearthmere-page" data-hearthmere-lobby>
            <section class="hearthmere-hero" aria-labelledby="hearthmere-title">
                <p class="eyebrow">Hearthmere lobby</p>
                <h1 id="hearthmere-title">Raise a village beside the misty mere.</h1>
                <p class="hearthmere-lede">Gather two to four settlers, share a lantern-lit invitation, and grow your holdings to ten renown.</p>
            </section>

            <p class="hearthmere-alert" id="hearthmere-lobby-alert" role="alert" hidden></p>

            <section class="hearthmere-layout" aria-label="Hearthmere lobby">
                <div class="hearthmere-stack">
                    <section class="hearthmere-panel" aria-labelledby="hearthmere-create-title">
                        <div class="hearthmere-heading">
                            <p class="eyebrow">New settlement</p>
                            <h2 id="hearthmere-create-title">Create a game</h2>
                        </div>
                        <p>Choose the number of seats. The host can begin when at least two settlers have joined.</p>
                        <form class="hearthmere-form" id="hearthmere-create-form">
                            <label class="hearthmere-field" for="hearthmere-max-players">
                                <span>Seats</span>
                                <select id="hearthmere-max-players" name="max_players">
                                    <option value="2">2 settlers</option>
                                    <option value="3">3 settlers</option>
                                    <option value="4" selected>4 settlers</option>
                                </select>
                            </label>
                            <button class="hearthmere-button hearthmere-button-primary" id="hearthmere-create-button" type="submit">Create settlement</button>
                        </form>
                        <div class="hearthmere-link-box" id="hearthmere-created-links" hidden>
                            <label class="hearthmere-field" for="hearthmere-created-invite">
                                <span>Invitation link</span>
                                <textarea id="hearthmere-created-invite" rows="3" readonly></textarea>
                            </label>
                            <div class="hearthmere-button-row">
                                <button class="hearthmere-button" id="hearthmere-copy-invite" type="button">Copy invitation</button>
                                <a class="hearthmere-button hearthmere-button-primary" id="hearthmere-open-game" href="/hearthmere/">Open game</a>
                            </div>
                        </div>
                        <p class="hearthmere-message" id="hearthmere-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="hearthmere-panel" aria-labelledby="hearthmere-games-title">
                        <div class="hearthmere-heading">
                            <p class="eyebrow">Saved shores</p>
                            <h2 id="hearthmere-games-title">Your games</h2>
                        </div>
                        <div class="hearthmere-games" id="hearthmere-games-list" aria-live="polite" aria-busy="true">
                            <p class="hearthmere-state">Loading your games...</p>
                        </div>
                    </section>
                </div>

                <div class="hearthmere-stack">
                    <aside class="hearthmere-panel" aria-labelledby="hearthmere-profile-title">
                        <div class="hearthmere-heading">
                            <p class="eyebrow">Settler profile</p>
                            <h2 id="hearthmere-profile-title">Display name</h2>
                        </div>
                        <p class="hearthmere-current-name">Playing as <strong id="hearthmere-current-name">Guest settler</strong></p>
                        <form class="hearthmere-form" id="hearthmere-profile-form">
                            <label class="hearthmere-field" for="hearthmere-display-name">
                                <span>Name</span>
                                <input id="hearthmere-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" required>
                            </label>
                            <button class="hearthmere-button" id="hearthmere-save-profile" type="submit">Save name</button>
                        </form>
                        <p class="hearthmere-message" id="hearthmere-profile-message" role="status" aria-live="polite"></p>
                    </aside>

                    <section class="hearthmere-panel" aria-labelledby="hearthmere-invite-title">
                        <div class="hearthmere-heading">
                            <p class="eyebrow">Join the table</p>
                            <h2 id="hearthmere-invite-title">Accept an invitation</h2>
                        </div>
                        <form class="hearthmere-form" id="hearthmere-invite-form">
                            <label class="hearthmere-field" for="hearthmere-invite-value">
                                <span>Invitation link</span>
                                <input id="hearthmere-invite-value" type="text" inputmode="url" autocomplete="off" required>
                            </label>
                            <button class="hearthmere-button hearthmere-button-primary" id="hearthmere-claim-invite" type="submit">Claim a seat</button>
                        </form>
                        <p class="hearthmere-message" id="hearthmere-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="hearthmere-panel" aria-labelledby="hearthmere-recovery-title">
                        <div class="hearthmere-heading">
                            <p class="eyebrow">Seat recovery</p>
                            <h2 id="hearthmere-recovery-title">Recover a seat</h2>
                        </div>
                        <form class="hearthmere-form" id="hearthmere-recovery-form">
                            <label class="hearthmere-field" for="hearthmere-recovery-value">
                                <span>Recovery link</span>
                                <input id="hearthmere-recovery-value" type="text" inputmode="url" autocomplete="off" required>
                            </label>
                            <button class="hearthmere-button" id="hearthmere-recover-seat" type="submit">Recover seat</button>
                        </form>
                        <p class="hearthmere-message" id="hearthmere-recovery-message" role="status" aria-live="polite"></p>
                    </section>
                </div>
            </section>

            <section class="hearthmere-panel hearthmere-rules" aria-labelledby="hearthmere-rules-title">
                <div class="hearthmere-heading">
                    <p class="eyebrow">A lakeside primer</p>
                    <h2 id="hearthmere-rules-title">How to play</h2>
                </div>
                <div class="hearthmere-rules-grid">
                    <div><h3>Gather goods</h3><p>Numbered terrain produces birch, peat, salt, barley or copper for neighboring cottages; halls collect two. The fogged hex produces nothing.</p></div>
                    <div><h3>Build the village</h3><p>A trail costs one birch and one salt. A cottage costs one birch, two peat and one barley. Upgrade your cottage to a hall for one salt, one barley and three copper. Supplies are limited to 14 trails, five cottages and four halls per settler.</p></div>
                    <div><h3>Weather the fog</h3><p>On a seven, anyone holding more than eight goods returns half to the bank. The roller then moves the fog and, when eligible neighbors are present, takes one random good from a chosen neighbor.</p></div>
                    <div><h3>Make trades</h3><p>Offer goods to the other settlers and choose an accepted exchange to complete. Bank trades begin at four alike for one; a general dock improves that to three, while a matching dock trades its good two for one.</p></div>
                    <div><h3>Read the tidings</h3><p>For one salt, one barley and one copper, draw a tiding. From your next turn onward, play at most one per turn: Lantern Watch moves the fog, Trailblazers lays one or two free trails, Bounty takes exactly two available goods, and Toll collects one named good from each rival who has it. Festivals stay hidden as renown.</p></div>
                    <div><h3>Win renown</h3><p>Cottages are worth one renown and halls two. The longest trail of at least five and the most Lantern Watches after at least three each award two. Reach ten renown on your turn to win.</p></div>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/hearthmere-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/hearthmere-index.js') ?: time() ?>"></script>
</body>
</html>
