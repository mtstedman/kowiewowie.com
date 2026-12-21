<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Board games - wowiekowie.com';
$metaDescription = 'Board games and per-game strategy notes from wowiekowie.com.';
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body>
    <div class="page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main>
            <section class="hero hero-compact">
                <p class="eyebrow">Board game shelf</p>
                <h1>Tabletop notes for the next "wait, how do we win?"</h1>
                <p class="lede">A small library of games with strategy notes kept tidy for each box on the shelf.</p>
            </section>

            <section class="foundation games-hub" aria-labelledby="games-title">
                <div class="section-heading">
                    <p class="eyebrow">Games shelf</p>
                    <h2 id="games-title">Pick a table.</h2>
                </div>

                <div class="games-curated feature-grid" aria-label="Interactive games">
                    <article class="games-feature-card"><span class="feature-number">Game arcade</span><h3>A small shelf of adventures</h3><p>Pick a game, settle in, and make an evening of it.</p><a class="text-link" href="/games/arcade/" aria-label="Open the game arcade">Open the arcade <span aria-hidden="true">-&gt;</span></a></article>

                    <article class="games-feature-card">
                        <span class="feature-number">Live board</span>
                        <h3>Chess</h3>
                        <p>Create guest challenge links, copy invites, and return to saved boards.</p>
                        <a class="text-link" href="/chess/" aria-label="Play Chess">Play chess <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Room game</span>
                        <h3>Murder Trivia Party</h3>
                        <p>Answer together, face the Killing Floor, and race the ghosts for the final body.</p>
                        <a class="text-link" href="/trivia/" aria-label="Play Murder Trivia Party">Play trivia <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Tactical map</span>
                        <h3>Risk</h3>
                        <p>Reinforce, attack, fortify, and outlast the table on a compact command map.</p>
                        <a class="text-link" href="/risk/" aria-label="Play Risk">Play risk <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Hidden ranks</span>
                        <h3>Stratego</h3>
                        <p>Invite an opponent with a link, deploy your army in secret, and capture their flag.</p>
                        <a class="text-link" href="/stratego/" aria-label="Play Stratego">Play stratego <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Jumping pieces</span>
                        <h3>Checkers</h3>
                        <p>Create an invite link, choose black or red, and jump your way across the board.</p>
                        <a class="text-link" href="/checkers/" aria-label="Play Checkers">Play checkers <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Mystery faces</span>
                        <h3>Guess Who</h3>
                        <p>Invite a friend, ask yes-or-no questions, and narrow the board to their secret character.</p>
                        <a class="text-link" href="/guess-who/" aria-label="Play Guess Who">Play Guess Who <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Four-player strategy</span>
                        <h3>Blokus</h3>
                        <p>Invite three players, fit colorful pieces corner to corner, and compete for the most space.</p>
                        <a class="text-link" href="/blokus/" aria-label="Play Blokus">Play Blokus <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Mansion mystery</span>
                        <h3>Clue</h3>
                        <p>Gather three to six detectives, share invitations, and solve the mansion mystery together.</p>
                        <a class="text-link" href="/clue/" aria-label="Play Clue">Play Clue <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Breeding planner</span>
                        <h3>Palworld</h3>
                        <p>Combine your pals' passive traits and find a breeding route to your next partner.</p>
                        <a class="text-link" href="/palworld/" aria-label="Open the Palworld breeding optimizer">Plan a breeding route <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Passive planner</span>
                        <h3>Path of Exile 2</h3>
                        <p>Explore the pinned passive tree, inspect nodes, and test legal class and ascendancy allocations.</p>
                        <a class="text-link" href="/path-of-exile-2/" aria-label="Open the Path of Exile 2 passive-tree planner">Plan a passive tree <span aria-hidden="true">-&gt;</span></a>
                    </article>

                    <article class="games-feature-card">
                        <span class="feature-number">Card table</span>
                        <h3>Magic Decks</h3>
                        <p>Browse Magic: The Gathering decklists, colors, counts, and play guides for the next game night.</p>
                        <a class="text-link" href="/decks/" aria-label="Browse Magic Decks">Browse decks <span aria-hidden="true">-&gt;</span></a>
                    </article>
                </div>

                <div class="section-heading games-content-heading">
                    <p class="eyebrow">Table notes</p>
                    <h2 id="games-notes-title">Read a game guide.</h2>
                </div>

                <p id="games-list-status" class="public-visually-hidden" role="status" aria-live="polite" aria-atomic="true">Checking the game shelf...</p>
                <div id="games-list" class="content-results" role="region" aria-labelledby="games-notes-title" aria-describedby="games-list-status">
                    <section class="content-state content-state--loading" aria-label="Games loading">
                        <h3>Checking the game shelf.</h3>
                        <p>Fetching the boxes with table notes ready to read.</p>
                    </section>
                </div>
            </section>
        </main>

        <?php include dirname(__DIR__) . '/partials/footer.php'; ?>
    </div>

    <script src="/assets/js/games-index.js?v=<?= filemtime(dirname(__DIR__) . '/assets/js/games-index.js') ?>"></script>
</body>
</html>
