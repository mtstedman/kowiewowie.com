<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Clue lobby - wowiekowie.com';
$metaDescription = 'Create a multiplayer Clue case for three to six detectives, claim an invitation, or recover your saved seat.';
$pageStyles = ['/assets/css/clue.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell clue-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="clue-page" data-clue-lobby>
            <section class="clue-hero" aria-labelledby="clue-title">
                <p class="eyebrow">Clue lobby</p>
                <h1 id="clue-title">Gather the suspects. Solve the case.</h1>
                <p class="lede">Open a table for three to six detectives, share an invitation, or recover your seat.</p>
            </section>

            <p class="clue-alert" id="clue-lobby-alert" role="alert" hidden></p>

            <section class="clue-layout" aria-label="Clue lobby">
                <div class="clue-stack">
                    <section class="clue-panel" aria-labelledby="clue-create-title">
                        <div class="clue-heading">
                            <p class="eyebrow">New case</p>
                            <h2 id="clue-create-title">Create a game</h2>
                        </div>
                        <p>Choose the table size and your suspect. The host can start once at least three detectives are seated.</p>
                        <form class="clue-form" id="clue-create-form">
                            <div class="clue-create-options">
                                <label class="clue-field" for="clue-max-players">
                                    <span>Seats</span>
                                    <select id="clue-max-players" name="max_players">
                                        <option value="3">3 detectives</option>
                                        <option value="4" selected>4 detectives</option>
                                        <option value="5">5 detectives</option>
                                        <option value="6">6 detectives</option>
                                    </select>
                                </label>
                                <label class="clue-field" for="clue-creator-suspect">
                                    <span>Your suspect</span>
                                    <select id="clue-creator-suspect" name="suspect">
                                        <option value="scarlett">Miss Scarlett</option>
                                        <option value="mustard">Colonel Mustard</option>
                                        <option value="white">Mrs. White</option>
                                        <option value="green">Mr. Green</option>
                                        <option value="peacock">Mrs. Peacock</option>
                                        <option value="plum">Professor Plum</option>
                                    </select>
                                </label>
                            </div>
                            <button class="clue-button clue-button-primary" id="clue-create-button" type="submit">Create case</button>
                        </form>
                        <div class="clue-link-box" id="clue-created-links" hidden>
                            <label class="clue-field" for="clue-created-invite">
                                <span>Invitation link</span>
                                <textarea id="clue-created-invite" rows="3" readonly></textarea>
                            </label>
                            <div class="clue-button-row">
                                <button class="clue-button" id="clue-copy-invite" type="button">Copy invitation</button>
                                <a class="clue-button clue-button-primary" id="clue-open-game" href="/clue/">Open game</a>
                            </div>
                        </div>
                        <p class="clue-message" id="clue-create-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="clue-panel" aria-labelledby="clue-games-title">
                        <div class="clue-heading">
                            <p class="eyebrow">Saved cases</p>
                            <h2 id="clue-games-title">Your games</h2>
                        </div>
                        <div class="clue-games" id="clue-games-list" aria-live="polite">
                            <p class="clue-state">Loading your games...</p>
                        </div>
                    </section>
                </div>

                <div class="clue-stack">
                    <aside class="clue-panel" aria-labelledby="clue-profile-title">
                        <div class="clue-heading">
                            <p class="eyebrow">Detective profile</p>
                            <h2 id="clue-profile-title">Display name</h2>
                        </div>
                        <p class="clue-current-name">Playing as <strong id="clue-current-name">Guest detective</strong></p>
                        <form class="clue-form" id="clue-profile-form">
                            <label class="clue-field" for="clue-display-name">
                                <span>Name</span>
                                <input id="clue-display-name" name="display_name" type="text" minlength="1" maxlength="40" autocomplete="nickname" required>
                            </label>
                            <button class="clue-button" id="clue-save-profile" type="submit">Save name</button>
                        </form>
                        <p class="clue-message" id="clue-profile-message" role="status" aria-live="polite"></p>
                    </aside>

                    <section class="clue-panel" aria-labelledby="clue-invite-title">
                        <div class="clue-heading">
                            <p class="eyebrow">Join a case</p>
                            <h2 id="clue-invite-title">Claim an invitation</h2>
                        </div>
                        <form class="clue-form" id="clue-invite-form">
                            <label class="clue-field" for="clue-invite-value">
                                <span>Invitation link or token</span>
                                <input id="clue-invite-value" type="text" autocomplete="off" required>
                            </label>
                            <label class="clue-field" for="clue-invite-suspect">
                                <span>Your suspect</span>
                                <select id="clue-invite-suspect" name="suspect">
                                    <option value="scarlett">Miss Scarlett</option>
                                    <option value="mustard">Colonel Mustard</option>
                                    <option value="white">Mrs. White</option>
                                    <option value="green">Mr. Green</option>
                                    <option value="peacock">Mrs. Peacock</option>
                                    <option value="plum">Professor Plum</option>
                                </select>
                            </label>
                            <button class="clue-button clue-button-primary" id="clue-claim-invite" type="submit">Claim suspect</button>
                        </form>
                        <p class="clue-message" id="clue-invite-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="clue-panel" aria-labelledby="clue-recovery-title">
                        <div class="clue-heading">
                            <p class="eyebrow">Seat recovery</p>
                            <h2 id="clue-recovery-title">Recover a seat</h2>
                        </div>
                        <form class="clue-form" id="clue-recovery-form">
                            <label class="clue-field" for="clue-recovery-value">
                                <span>Recovery link or token</span>
                                <input id="clue-recovery-value" type="text" autocomplete="off" required>
                            </label>
                            <button class="clue-button" id="clue-recover-seat" type="submit">Recover seat</button>
                        </form>
                        <p class="clue-message" id="clue-recovery-message" role="status" aria-live="polite"></p>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/clue-index.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/clue-index.js') ?: time() ?>"></script>
</body>
</html>
