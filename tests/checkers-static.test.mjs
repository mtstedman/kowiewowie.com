import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');

test('checkers pages, assets, and multi-jump selection follow the frontend contract', async () => {
const [lobbyPhp, gamePhp, checkersCss, gameJs, boardJs] = await Promise.all([
    read('htdocs/checkers/index.php'),
    read('htdocs/checkers/game.php'),
    read('htdocs/assets/css/checkers.css'),
    read('htdocs/assets/js/checkers-game.js'),
    read('htdocs/assets/js/checkers-board.js'),
]);

for (const [name, source, moduleName] of [['lobby', lobbyPhp, 'checkers-index'], ['game', gamePhp, 'checkers-game']]) {
    assert.match(source, /\$pageTitle\s*=/, `${name} page sets a title`);
    assert.match(source, /\$metaDescription\s*=/, `${name} page sets a description`);
    assert.ok(source.includes("$pageStyles = ['/assets/css/checkers.css'];"), `${name} page loads checkers.css`);
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(source.includes(`/partials/${partial}`));
    const scripts = [...source.matchAll(/<script\b(?:[^>"]|"[^"]*")*>/gi)].map((match) => match[0]);
    assert.equal(scripts.length, 1, `${name} page has one script`);
    assert.match(scripts[0], /\stype="module"/);
    assert.ok(scripts[0].includes(`/assets/js/${moduleName}.js?v=`));
    assert.doesNotMatch(source, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(source, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(source, /\sstyle\s*=/i);
    assert.doesNotMatch(source, /<style\b/i);
}

assert.match(gamePhp, /id="checkers-board"[^>]*role="grid"/, 'game board is an accessible grid');
assert.match(gamePhp, /checkers-black-clock/, 'game page shows both clocks');
assert.match(gamePhp, /checkers-move-list/, 'game page shows move history');
assert.match(gameJs, /POLL_MS\s*=\s*5000/, 'controller polls every five seconds');
assert.match(gameJs, /sinceVersion:\s*this\.stateVersion/, 'polling uses since_version through CheckersApi');
assert.match(gameJs, /expectedVersion:\s*this\.stateVersion/, 'moves include expected_version');
assert.match(boardJs, /ArrowUp/);
assert.match(boardJs, /event\.key === 'Home'/);
assert.match(boardJs, /event\.key === 'End'/);
assert.match(boardJs, /setAttribute\('role', 'row'\)/, 'board groups gridcells into accessible rows');
assert.match(checkersCss, /\.checkers-button\[hidden\]/, 'hidden game controls remain hidden');

const pieces = await import(new URL('../htdocs/assets/js/checkers-pieces.js', import.meta.url).href);
assert.equal(pieces.CHECKERS_ART.black.man, '/assets/img/checkers/black-man.png');
assert.equal(pieces.CHECKERS_ART.black.king, '/assets/img/checkers/black-king.png');
assert.equal(pieces.CHECKERS_ART.red.man, '/assets/img/checkers/red-man.png');
assert.equal(pieces.CHECKERS_ART.red.king, '/assets/img/checkers/red-king.png');
assert.equal(new pieces.Man({ square: 'a1', color: 'black' }).type, 'man');
assert.equal(new pieces.King({ square: 'h8', color: 'red' }).type, 'king');
assert.ok(checkersCss.includes('/assets/img/checkers/board-texture.png'), 'board texture uses the installed asset path');
assert.match(checkersCss, /checkers-piece--fallback/, 'CSS has a playable fallback disc');
assert.match(checkersCss, /checkers-piece img\[hidden\]/, 'failed piece images are removed from fallback discs');

const { advanceCheckersPath } = await import(new URL('../htdocs/assets/js/checkers-board.js', import.meta.url).href);
const legalMoves = [
    { path: ['c3', 'e5', 'g7'], captures: ['d4', 'f6'] },
    { path: ['c3', 'a5'], captures: ['b4'] },
];
const selected = advanceCheckersPath(legalMoves, [], 'c3');
assert.equal(selected.status, 'selecting');
assert.deepEqual([...selected.targets].sort(), ['a5', 'e5']);
const firstJump = advanceCheckersPath(legalMoves, selected.path, 'e5');
assert.equal(firstJump.status, 'selecting');
assert.deepEqual(firstJump.path, ['c3', 'e5']);
assert.deepEqual(firstJump.targets, ['g7']);
const complete = advanceCheckersPath(legalMoves, firstJump.path, 'g7');
assert.equal(complete.status, 'complete');
assert.deepEqual(complete.path, ['c3', 'e5', 'g7'], 'multi-jump is submitted as one complete path');
assert.equal(advanceCheckersPath(legalMoves, ['c3'], 'c3').status, 'cancelled', 'reselecting cancels');
const circular = [{ path: ['c3', 'e5', 'g3', 'e1', 'c3'], captures: ['d4', 'f4', 'f2', 'd2'] }];
const circularFinish = advanceCheckersPath(circular, ['c3', 'e5', 'g3', 'e1'], 'c3');
assert.equal(circularFinish.status, 'complete', 'a king can finish a circular multi-jump on its starting square');
assert.deepEqual(circularFinish.path, circular[0].path);
const { CheckersGameController } = await import(new URL('../htdocs/assets/js/checkers-game.js', import.meta.url).href);
assert.equal(typeof CheckersGameController, 'function', 'game controller is an exported ES class');
});
