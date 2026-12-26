<?php

declare(strict_types=1);

$year = gmdate('Y');
$pageTitle = 'Game room library - wowiekowie.com';
$metaDescription = 'Playable games, game-night tools, planners, and fetched strategy guides from wowiekowie.com.';
?>
<?php include dirname(__DIR__) . '/partials/head.php'; ?>
<body class="games-landing">
    <div class="page-shell">
        <?php include dirname(__DIR__) . '/partials/header.php'; ?>

        <main class="games-room-page">
            <section class="hero hero-compact games-room-hero" aria-labelledby="games-room-title">
                <p class="eyebrow">Game room library</p>
                <h1 id="games-room-title">Pick a box, open a table, or plan the next adventure.</h1>
                <p class="lede">The whole collection is here: an arcade, playable table games, practical planners, deck lists, and fetched guides for game night.</p>
                <div class="hero-actions">
                    <a class="button" href="#arcade-shelf">Find the arcade</a>
                    <a class="text-link" href="#game-guides">Browse fetched guides <span aria-hidden="true">-&gt;</span></a>
                </div>
            </section>

            <section class="foundation games-room-library" aria-labelledby="games-title" data-games-curated>
                <div class="section-heading games-room-heading">
                    <p class="eyebrow">Choose a shelf</p>
                    <h2 id="games-title">Everything in the game room.</h2>
                    <p>Playable tables stay together, planning tools have their own shelf, and the arcade is waiting right by the door.</p>
                </div>

                <div class="games-shelves">
                    <section class="game-shelf game-shelf--arcade" id="arcade-shelf" aria-labelledby="arcade-shelf-title">
                        <header class="game-shelf-heading">
                            <p class="game-shelf-kicker">Start here</p>
                            <h3 id="arcade-shelf-title">Enter the arcade.</h3>
                            <p>Open the cabinet row for a shelf of adventures built to play right in the browser.</p>
                        </header>
                        <div class="game-shelf-grid game-shelf-grid--single">
                            <article class="game-box game-box--arcade">
                                <span class="game-box-label">Game arcade</span>
                                <h4>A small shelf of adventures</h4>
                                <p>Sign in with your wowiekowie.com account to play in the arcade.</p>
                                <a class="text-link" href="/games/arcade/" aria-label="Open the game arcade">Open the arcade <span aria-hidden="true">-&gt;</span></a>
                            </article>
                        </div>
                    </section>

                    <section class="game-shelf" aria-labelledby="playable-shelf-title">
                        <header class="game-shelf-heading">
                            <p class="game-shelf-kicker">Ready to play</p>
                            <h3 id="playable-shelf-title">Playable tables.</h3>
                            <p>Open a lobby, invite the group, and play together from this shelf.</p>
                        </header>
                        <div class="game-shelf-grid">
                            <article class="game-box">
                                <span class="game-box-label">Live board</span>
                                <h4>Chess</h4>
                                <p>Create guest challenge links, copy invites, and return to saved boards.</p>
                                <a class="text-link" href="/chess/" aria-label="Play Chess">Play chess <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Room game</span>
                                <h4>Murder Trivia Party</h4>
                                <p>Answer together, face the Killing Floor, and race the ghosts for the final body.</p>
                                <a class="text-link" href="/trivia/" aria-label="Play Murder Trivia Party">Play trivia <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Tactical map</span>
                                <h4>Risk</h4>
                                <p>Reinforce, attack, fortify, and outlast the table on a compact command map.</p>
                                <a class="text-link" href="/risk/" aria-label="Play Risk">Play risk <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Hidden ranks</span>
                                <h4>Stratego</h4>
                                <p>Invite an opponent with a link, deploy your army in secret, and capture their flag.</p>
                                <a class="text-link" href="/stratego/" aria-label="Play Stratego">Play stratego <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Jumping pieces</span>
                                <h4>Checkers</h4>
                                <p>Create an invite link, choose black or red, and jump your way across the board.</p>
                                <a class="text-link" href="/checkers/" aria-label="Play Checkers">Play checkers <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Mystery faces</span>
                                <h4>Guess Who</h4>
                                <p>Invite a friend, ask yes-or-no questions, and narrow the board to their secret character.</p>
                                <a class="text-link" href="/guess-who/" aria-label="Play Guess Who">Play Guess Who <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Four-player strategy</span>
                                <h4>Blokus</h4>
                                <p>Invite three players, fit colorful pieces corner to corner, and compete for the most space.</p>
                                <a class="text-link" href="/blokus/" aria-label="Play Blokus">Play Blokus <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Mansion mystery</span>
                                <h4>Clue</h4>
                                <p>Gather three to six detectives, share invitations, and solve the mansion mystery together.</p>
                                <a class="text-link" href="/clue/" aria-label="Play Clue">Play Clue <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Island trading</span>
                                <h4>Hearthmere</h4>
                                <p>Settle and trade across an original hex-island game for two to four players.</p>
                                <a class="text-link" href="/hearthmere/" aria-label="Play Hearthmere">Play Hearthmere <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Classic race</span>
                                <h4>Backgammon</h4>
                                <p>Invite an opponent, race your checkers home, and block their path around the board.</p>
                                <a class="text-link" href="/backgammon/" aria-label="Play Backgammon">Play Backgammon <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Four-player live table</span>
                                <h4>Mahjong</h4>
                                <p>Invite three players to a live table, draw and discard tiles, and build a winning hand.</p>
                                <a class="text-link" href="/mahjong/" aria-label="Play Mahjong">Play Mahjong <span aria-hidden="true">-&gt;</span></a>
                            </article>
                        </div>
                    </section>

                    <section class="game-shelf" aria-labelledby="tools-shelf-title">
                        <header class="game-shelf-heading">
                            <p class="game-shelf-kicker">Build and prepare</p>
                            <h3 id="tools-shelf-title">Planners and tools.</h3>
                            <p>Map a build, plan a breeding route, or bring a deck list to the next table.</p>
                        </header>
                        <div class="game-shelf-grid">
                            <article class="game-box">
                                <span class="game-box-label">Breeding planner</span>
                                <h4>Palworld</h4>
                                <p>Combine your pals' passive traits and find a breeding route to your next partner.</p>
                                <a class="text-link" href="/palworld/" aria-label="Open the Palworld breeding optimizer">Plan a breeding route <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Passive planner</span>
                                <h4>Path of Exile 2</h4>
                                <p>Explore the pinned passive tree, inspect nodes, and test legal class and ascendancy allocations.</p>
                                <a class="text-link" href="/path-of-exile-2/" aria-label="Open the Path of Exile 2 passive-tree planner">Plan a passive tree <span aria-hidden="true">-&gt;</span></a>
                            </article>

                            <article class="game-box">
                                <span class="game-box-label">Card table</span>
                                <h4>Magic Decks</h4>
                                <p>Browse Magic: The Gathering decklists, colors, counts, and play guides for the next game night.</p>
                                <a class="text-link" href="/decks/" aria-label="Browse Magic Decks">Browse decks <span aria-hidden="true">-&gt;</span></a>
                            </article>
                        </div>
                    </section>
                </div>
            </section>

            <section class="foundation games-guide-room" id="game-guides" aria-labelledby="games-notes-title">
                <div class="section-heading games-guide-heading">
                    <p class="eyebrow">Fetched from the guide cabinet</p>
                    <h2 id="games-notes-title">Fetched game guides.</h2>
                    <p>Strategy notes load separately from the playable boxes and planning tools above.</p>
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
