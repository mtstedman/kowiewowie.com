<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Clue game - wowiekowie.com';
$metaDescription = 'Play multiplayer Clue with a shared mansion board, private cards, turn guidance, and a local detective notebook.';
$pageStyles = ['/assets/css/clue.css', '/assets/css/clue-game.css'];
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell clue-page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="clue-page clue-game-page" data-clue-game data-phase="loading">
            <section class="clue-hero" aria-labelledby="clue-game-title">
                <p class="eyebrow"><a class="clue-text-link" href="/clue/">Clue lobby</a></p>
                <h1 id="clue-game-title">The mansion is waiting.</h1>
                <p class="lede" id="clue-game-summary">Loading the case...</p>
            </section>

            <p class="clue-alert" id="clue-game-error" role="alert" hidden></p>

            <section class="clue-game-layout" aria-label="Clue board and case details">
                <section class="clue-panel clue-board-panel" aria-labelledby="clue-board-title">
                    <div class="clue-heading">
                        <p class="eyebrow">Public mansion</p>
                        <h2 id="clue-board-title">Board</h2>
                    </div>
                    <div class="clue-status-row">
                        <span class="clue-status" id="clue-turn-status">Loading</span>
                        <span class="clue-status" id="clue-viewer-status">Spectating</span>
                    </div>
                    <div class="clue-board" id="clue-board" role="group" aria-label="Clue mansion board" aria-describedby="clue-board-help"></div>
                    <p class="clue-board-help" id="clue-board-help">Legal destinations are buttons. Use Tab to reach one, then Enter or Space to select it. The labelled destination control remains available below.</p>

                    <section class="clue-action-panel" id="clue-action-panel" aria-labelledby="clue-actions-title">
                        <div class="clue-heading"><p class="eyebrow">Your move</p><h2 id="clue-actions-title">Actions</h2></div>
                        <p id="clue-action-guidance">Waiting for the case...</p>

                        <div class="clue-button-row" id="clue-simple-actions">
                            <button class="clue-button clue-button-primary" id="clue-start-button" type="button" hidden>Start game</button>
                            <button class="clue-button clue-button-primary" id="clue-roll-button" type="button" hidden>Roll dice</button>
                            <button class="clue-button" id="clue-passage-button" type="button" hidden>Take secret passage</button>
                            <button class="clue-button" id="clue-end-turn-button" type="button" hidden>End turn</button>
                            <button class="clue-button clue-button-danger" id="clue-leave-button" type="button" hidden>Leave game</button>
                        </div>

                        <form class="clue-action-form" id="clue-move-form" hidden>
                            <label class="clue-field" for="clue-destination-select"><span>Legal destination</span><select id="clue-destination-select"></select></label>
                            <button class="clue-button clue-button-primary" id="clue-move-button" type="submit">Move</button>
                        </form>

                        <form class="clue-action-form" id="clue-suggest-form" hidden>
                            <div class="clue-action-fields">
                                <label class="clue-field" for="clue-suggest-suspect"><span>Suspect</span><select id="clue-suggest-suspect"></select></label>
                                <label class="clue-field" for="clue-suggest-weapon"><span>Weapon</span><select id="clue-suggest-weapon"></select></label>
                            </div>
                            <button class="clue-button clue-button-primary" id="clue-suggest-button" type="submit">Make suggestion</button>
                        </form>

                        <form class="clue-action-form" id="clue-show-card-form" hidden>
                            <label class="clue-field" for="clue-show-card-select"><span>Card to show privately</span><select id="clue-show-card-select"></select></label>
                            <button class="clue-button clue-button-primary" id="clue-show-card-button" type="submit">Show selected card</button>
                        </form>

                        <form class="clue-action-form clue-accusation" id="clue-accuse-form" hidden>
                            <p><strong>Final accusation:</strong> a wrong accusation eliminates your detective.</p>
                            <div class="clue-action-fields">
                                <label class="clue-field" for="clue-accuse-suspect"><span>Suspect</span><select id="clue-accuse-suspect"></select></label>
                                <label class="clue-field" for="clue-accuse-weapon"><span>Weapon</span><select id="clue-accuse-weapon"></select></label>
                                <label class="clue-field" for="clue-accuse-room"><span>Room</span><select id="clue-accuse-room"></select></label>
                            </div>
                            <button class="clue-button clue-button-danger" id="clue-accuse-button" type="submit">Review and accuse</button>
                        </form>
                        <p class="clue-message" id="clue-action-message" role="status" aria-live="polite"></p>
                    </section>
                </section>

                <aside class="clue-game-sidebar" aria-label="Case details">
                    <section class="clue-panel" id="clue-result-section" aria-labelledby="clue-result-title" hidden>
                        <div class="clue-heading"><p class="eyebrow">Case closed</p><h2 id="clue-result-title">Final result</h2></div>
                        <p class="clue-result" id="clue-result"></p>
                        <p id="clue-solution"></p>
                    </section>

                    <section class="clue-panel" aria-labelledby="clue-seats-title">
                        <div class="clue-heading"><p class="eyebrow">Detectives</p><h2 id="clue-seats-title">Seats</h2></div>
                        <ol class="clue-seat-list" id="clue-seat-list"><li>Loading seats...</li></ol>
                    </section>

                    <section class="clue-panel" id="clue-claim-section" aria-labelledby="clue-claim-title" hidden>
                        <div class="clue-heading"><p class="eyebrow">Invitation</p><h2 id="clue-claim-title">Claim a detective seat</h2></div>
                        <label class="clue-field" for="clue-claim-suspect"><span>Your suspect</span><select id="clue-claim-suspect"></select></label>
                        <button class="clue-button clue-button-primary" id="clue-claim-button" type="button">Claim invitation</button>
                        <p class="clue-message" id="clue-claim-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="clue-panel" id="clue-links-section" aria-labelledby="clue-links-title" hidden>
                        <div class="clue-heading"><p class="eyebrow">Invite and recover</p><h2 id="clue-links-title">Game links</h2></div>
                        <label class="clue-field" for="clue-invite-url"><span>Invitation link</span><input id="clue-invite-url" type="text" readonly></label>
                        <div class="clue-button-row">
                            <button class="clue-button" id="clue-create-invite" type="button">Create invitation</button>
                            <button class="clue-button" id="clue-copy-invite" type="button">Copy invitation</button>
                        </div>
                        <label class="clue-field" for="clue-spectate-url"><span>Spectator link</span><input id="clue-spectate-url" type="text" readonly></label>
                        <button class="clue-button" id="clue-copy-spectate" type="button">Copy spectator link</button>
                        <label class="clue-field" for="clue-rejoin-url"><span>Your private recovery link</span><input id="clue-rejoin-url" type="text" readonly></label>
                        <button class="clue-button" id="clue-copy-rejoin" type="button">Copy recovery link</button>
                        <p class="clue-message" id="clue-links-message" role="status" aria-live="polite"></p>
                    </section>

                    <section class="clue-panel" id="clue-hand-section" aria-labelledby="clue-hand-title" hidden>
                        <div class="clue-heading"><p class="eyebrow">Private</p><h2 id="clue-hand-title">Your hand</h2></div>
                        <ul class="clue-card-list" id="clue-hand"></ul>
                        <div id="clue-known-cards"></div>
                    </section>

                    <section class="clue-panel" id="clue-notebook-section" aria-labelledby="clue-notebook-title" hidden>
                        <div class="clue-heading"><p class="eyebrow">Private notes</p><h2 id="clue-notebook-title">Detective notebook</h2></div>
                        <p class="clue-local-note">These annotations stay only in this browser for this game and seat. They are never sent to the server.</p>
                        <div id="clue-notebook"></div>
                    </section>

                    <section class="clue-panel" aria-labelledby="clue-history-title">
                        <div class="clue-heading"><p class="eyebrow">Public record</p><h2 id="clue-history-title">Case history</h2></div>
                        <ol class="clue-history" id="clue-history" aria-live="polite"><li>No actions yet.</li></ol>
                    </section>
                </aside>
            </section>
            <p class="public-visually-hidden" id="clue-announcer" role="status" aria-live="assertive"></p>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>
    <script type="module" src="/assets/js/clue-game.js?v=<?= @filemtime(dirname(__DIR__) . '/assets/js/clue-game.js') ?: time() ?>"></script>
</body>
</html>
