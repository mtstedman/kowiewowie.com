import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { BackgammonApiError } from '../htdocs/assets/js/backgammon-api.js';
import {
    BackgammonBoardView,
    advanceBackgammonSelection,
    boardLayout,
    displayPoint,
    nextBoardFocus,
    pointRows,
} from '../htdocs/assets/js/backgammon-board.js';
import {
    BackgammonGameController,
    backgammonActionAvailability,
    formatBackgammonTurn,
    mergeBackgammonGame,
} from '../htdocs/assets/js/backgammon-game.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');

const activeGame = () => ({
    id: 'game-1', status: 'active', state_version: 7, side_to_move: 'white', phase: 'move', turn_number: 0,
    opening_roll: { white: 6, black: 4 }, pip_counts: { white: 167, black: 167 }, winner_color: null,
    termination: null, win_type: null, created_at: '', updated_at: '', finished_at: null,
    players: [
        { color: 'white', display_name: 'Ada', claimed: true, viewer_controls_seat: true },
        { color: 'black', display_name: 'Grace', claimed: true, viewer_controls_seat: false },
    ],
    viewer: { seat_color: 'white', owns_seat: true, controls_current_turn: true },
    can_undo: true, can_end_turn: true,
    board: { points: [{ point: 6, color: 'white', count: 7 }], bar: { white: 1, black: 0 }, off: { white: 2, black: 3 } },
    turn: { dice: [6, 4], remaining: [6, 4], steps: [] }, last_turn: null,
    legal_steps: [
        { from: 'bar', to: 24, die: 6, hit: false },
        { from: 'bar', to: 24, die: 4, hit: false },
        { from: 1, to: 'off', die: 1, hit: false },
    ],
    turns: [],
});

class FakeClassList {
    constructor(element) { this.element = element; this.values = new Set(); }
    add(...names) { names.forEach((name) => this.values.add(name)); this.element.className = [...new Set(`${this.element.className} ${names.join(' ')}`.trim().split(/\s+/))].join(' '); }
    contains(name) { return this.values.has(name) || this.element.className.split(/\s+/).includes(name); }
}
class FakeElement {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase(); this.children = []; this.dataset = {}; this.attributes = {}; this.className = '';
        this.classList = new FakeClassList(this); this.textContent = ''; this.tabIndex = 0; this.type = ''; this.hidden = false; this.disabled = false;
    }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = [...children]; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    addEventListener() {}
    contains(node) { return this === node || this.children.some((child) => child?.contains?.(node)); }
    querySelectorAll(selector) {
        const all = descendants(this).slice(1);
        if (selector === 'button[data-focus-key]') return all.filter((node) => node.tagName === 'BUTTON' && node.dataset.focusKey);
        return [];
    }
    closest(selector) { return selector === 'button[data-focus-key]' && this.tagName === 'BUTTON' ? this : null; }
    focus() { globalThis.document.activeElement = this; }
}
class FakeButton extends FakeElement { constructor() { super('button'); } }
class FakeDocument {
    constructor() { this.activeElement = null; }
    createElement(tag) { return tag === 'button' ? new FakeButton() : new FakeElement(tag); }
    createDocumentFragment() { return new FakeElement('#fragment'); }
}
const descendants = (node) => [node, ...(node.children || []).flatMap(descendants)];
const withFakeDom = (callback) => {
    const previous = {
        document: globalThis.document, Element: globalThis.Element, HTMLElement: globalThis.HTMLElement,
        HTMLButtonElement: globalThis.HTMLButtonElement,
    };
    globalThis.document = new FakeDocument();
    globalThis.Element = FakeElement;
    globalThis.HTMLElement = FakeElement;
    globalThis.HTMLButtonElement = FakeButton;
    try { return callback(); } finally {
        globalThis.document = previous.document; globalThis.Element = previous.Element;
        globalThis.HTMLElement = previous.HTMLElement; globalThis.HTMLButtonElement = previous.HTMLButtonElement;
    }
};

const controllerFor = (api, game = activeGame()) => {
    const controller = Object.create(BackgammonGameController.prototype);
    controller.api = api; controller.game = game; controller.gameId = game.id; controller.stateVersion = game.state_version;
    controller.loading = false; controller.submitting = false; controller.linkBusy = false; controller.errorSource = '';
    controller.board = { setBusy() {}, setRolling() {}, clearSelection() {}, setGame() {} };
    controller.elements = {
        boardMessage: { textContent: '', dataset: {} }, error: { hidden: true, textContent: '', dataset: {} },
        rollButton: {}, undoButton: {}, endTurnButton: {}, resignButton: {},
    };
    controller.renderActions = () => {};
    controller.applyGame = (incoming) => { controller.game = { ...controller.game, ...incoming }; controller.stateVersion = Number(incoming.state_version); return true; };
    return controller;
};

test('point numbering and layout put each player home at the lower right and give watchers White orientation', () => {
    assert.equal(displayPoint(24, 'white'), 24);
    assert.equal(displayPoint(24, 'black'), 1);
    assert.deepEqual(pointRows('white'), { top: [13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24], bottom: [12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1] });
    assert.deepEqual(pointRows('black'), { top: [12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1], bottom: [13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24] });
    assert.deepEqual(pointRows(''), pointRows('white'));
    for (const color of ['white', 'black', '']) {
        const layout = boardLayout(color);
        assert.equal(layout.length, 2);
        assert.equal(layout.flat().filter((item) => item.kind === 'point').length, 24);
        assert.equal(layout.flat().filter((item) => item.kind === 'bar').length, 2);
        assert.equal(layout.flat().filter((item) => item.kind === 'off').length, 2);
    }
    assert.equal(boardLayout('white')[1].at(-2).point, 1, 'White point 1 is at the lower right before the tray');
    assert.equal(displayPoint(boardLayout('black')[1].at(-2).point, 'black'), 1, 'Black point 1 is at the lower right before the tray');
});

test('selection uses only legal_steps, supports the bar and off tray, and chooses the smaller duplicate die', () => {
    const legal = activeGame().legal_steps;
    assert.equal(advanceBackgammonSelection(legal, null, 6).status, 'invalid');
    const bar = advanceBackgammonSelection(legal, null, 'bar');
    assert.equal(bar.status, 'selecting');
    assert.deepEqual(bar.targets, ['24']);
    const entry = advanceBackgammonSelection(legal, bar.from, 24);
    assert.equal(entry.status, 'complete');
    assert.deepEqual(entry.step, { from: 'bar', to: 24, die: 4, hit: false });
    const bear = advanceBackgammonSelection(legal, null, 1);
    assert.equal(advanceBackgammonSelection(legal, bear.from, 'off').step.to, 'off');
});

test('keyboard navigation reaches row ends, the bar and trays, moves between rows, and keeps non-navigation keys in place', () => {
    const layout = boardLayout('white');
    assert.equal(nextBoardFocus(layout, 'point-13', 'ArrowRight'), 'point-14');
    assert.equal(nextBoardFocus(layout, 'point-18', 'ArrowRight'), 'bar-black');
    assert.equal(nextBoardFocus(layout, 'point-24', 'ArrowRight'), 'off-black');
    assert.equal(nextBoardFocus(layout, 'point-13', 'ArrowDown'), 'point-12');
    assert.equal(nextBoardFocus(layout, 'point-12', 'ArrowUp'), 'point-13');
    assert.equal(nextBoardFocus(layout, 'point-18', 'Home'), 'point-13');
    assert.equal(nextBoardFocus(layout, 'point-13', 'End'), 'off-black');
    assert.equal(nextBoardFocus(layout, 'point-13', 'Escape'), 'point-13');
});

test('board renders full labelled points, bars, trays, and a count when a stack exceeds five', () => withFakeDom(() => {
    const boardElement = new FakeElement('div');
    const diceElement = new FakeElement('div');
    const rollText = new FakeElement('p');
    const view = new BackgammonBoardView(boardElement, { diceElement, rollTextElement: rollText });
    view.setGame(activeGame());
    const nodes = descendants(boardElement);
    const cells = nodes.filter((node) => node.dataset?.focusKey);
    assert.equal(cells.length, 28);
    const point = cells.find((cell) => cell.dataset.focusKey === 'point-6');
    assert.match(point.attributes['aria-label'], /Point 6, white, 7 checkers/);
    assert.equal(descendants(point).filter((node) => node.className.includes('backgammon-checker')).length >= 6, true);
    assert.ok(descendants(point).some((node) => node.className === 'backgammon-checker-count' && node.textContent === '7'));
    assert.match(cells.find((cell) => cell.dataset.focusKey === 'bar-white').attributes['aria-label'], /White bar, 1 checker/);
    assert.match(cells.find((cell) => cell.dataset.focusKey === 'off-white').attributes['aria-label'], /White bear-off tray, 2 checkers/);
    assert.equal(descendants(diceElement).filter((node) => node.className.includes('backgammon-die')).length, 2);
    assert.match(rollText.textContent, /Roll: 6 and 4/);
}));

test('action availability follows the payload and never gives watchers or waiting players controls', () => {
    const game = activeGame();
    assert.deepEqual(backgammonActionAvailability(game), { canRoll: false, canMove: true, canUndo: true, canEndTurn: true, canResign: true });
    assert.equal(backgammonActionAvailability({ ...game, phase: 'roll', legal_steps: [] }).canRoll, true);
    const watcher = { ...game, viewer: { seat_color: null, owns_seat: false, controls_current_turn: false } };
    assert.deepEqual(backgammonActionAvailability(watcher), { canRoll: false, canMove: false, canUndo: false, canEndTurn: false, canResign: false });
    const waiting = { ...game, status: 'waiting', side_to_move: null, phase: null, viewer: { seat_color: 'white', owns_seat: true, controls_current_turn: false } };
    assert.deepEqual(backgammonActionAvailability(waiting), { canRoll: false, canMove: false, canUndo: false, canEndTurn: false, canResign: false });
});

test('moves and other mutations submit once with the current version and preserve bar/off values', async () => {
    let finish;
    const calls = [];
    const controller = controllerFor({
        act: (id, action, version) => {
            calls.push([id, action, version]);
            return new Promise((resolve) => { finish = resolve; });
        },
    });
    const first = controller.submitStep({ from: 'bar', to: 24, die: 6 });
    await controller.submitStep({ from: 'bar', to: 24, die: 6 });
    assert.deepEqual(calls, [['game-1', { type: 'move', from: 'bar', to: 24, die: 4 }, 7]]);
    finish({ ...activeGame(), state_version: 8 });
    await first;

    controller.game = { ...activeGame(), state_version: 8, legal_steps: [{ from: 1, to: 'off', die: 1, hit: false }] };
    controller.stateVersion = 8;
    controller.api.act = async (id, action, version) => { calls.push([id, action, version]); return { ...controller.game, state_version: 9 }; };
    await controller.submitStep({ from: 1, to: 'off', die: 1 });
    assert.deepEqual(calls[1], ['game-1', { type: 'move', from: 1, to: 'off', die: 1 }, 8]);
});

test('Black move feedback uses player numbering while the submitted action keeps absolute points', async () => {
    let finish;
    const game = {
        ...activeGame(), side_to_move: 'black', viewer: { seat_color: 'black', owns_seat: true, controls_current_turn: true },
        legal_steps: [{ from: 24, to: 18, die: 6, hit: false }],
    };
    const calls = [];
    const controller = controllerFor({ act: (id, action, version) => { calls.push([id, action, version]); return new Promise((resolve) => { finish = resolve; }); } }, game);
    const action = controller.submitStep(game.legal_steps[0]);
    assert.equal(controller.elements.boardMessage.textContent, 'Moving 1 to 7...');
    assert.deepEqual(calls[0], ['game-1', { type: 'move', from: 24, to: 18, die: 6 }, 7]);
    finish({ ...game, state_version: 8 });
    await action;
});

test('stale poll responses are rejected and sparse same-version polls preserve the position', () => {
    const game = activeGame();
    const stale = mergeBackgammonGame(game, { ...game, state_version: 6, board: { points: [] } });
    assert.equal(stale.accepted, false);
    assert.strictEqual(stale.game, game);
    const sparse = mergeBackgammonGame(game, { id: game.id, status: 'active', state_version: 7, viewer: game.viewer });
    assert.equal(sparse.accepted, true);
    assert.strictEqual(sparse.game.board, game.board);
    assert.strictEqual(sparse.game.turns, game.turns);
    assert.strictEqual(sparse.game.legal_steps, game.legal_steps);
});

test('state conflicts and illegal moves force a full reload while keeping the action error visible', async () => {
    for (const [status, code] of [[409, 'state_conflict'], [422, 'illegal_move']]) {
        let reloads = 0;
        const game = { ...activeGame(), phase: 'roll', legal_steps: [], can_undo: false, can_end_turn: false };
        const controller = controllerFor({
            act: async () => { throw new BackgammonApiError({ status, error: code, details: { rule: 'bar_first' }, message: 'server text' }); },
            getGame: async (_id, options) => { reloads += 1; assert.equal(options, undefined); return { ...game, state_version: 8 }; },
        }, game);
        controller.elements.error = { hidden: true, textContent: '', dataset: {} };
        await controller.roll();
        assert.equal(reloads, 1);
        assert.equal(controller.elements.error.hidden, false);
        assert.equal(controller.errorSource, 'action');
        assert.match(controller.elements.error.textContent, code === 'state_conflict' ? /changed/ : /not legal/);
        assert.equal(controller.stateVersion, 8);
    }
});

test('result and turn notation use repository values and the mover numbering', () => {
    const resigned = controllerFor({}, { ...activeGame(), status: 'finished', winner_color: 'white', win_type: 'single', termination: 'resigned' });
    assert.equal(resigned.resultText(), 'Ada (White) won a single by resignation.');
    assert.equal(formatBackgammonTurn({ color: 'white', dice: [6, 4], steps: [{ from: 24, to: 18, hit: false }, { from: 13, to: 9, hit: true }], passed: false }), '6-4: 24/18, 13/9*');
    assert.equal(formatBackgammonTurn({ color: 'black', dice: [5, 2], steps: [{ from: 24, to: 22, hit: false }], passed: false }), '5-2: 1/3');
    assert.equal(formatBackgammonTurn({ color: 'black', dice: [3, 1], steps: [], passed: true }), '3-1: passed');
});

test('game page, modules, and responsive board CSS follow the external-asset and accessibility contract', async () => {
    const [page, board, controller, css] = await Promise.all([
        read('htdocs/backgammon/game.php'), read('htdocs/assets/js/backgammon-board.js'),
        read('htdocs/assets/js/backgammon-game.js'), read('htdocs/assets/css/backgammon-game.css'),
    ]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/backgammon.css', '/assets/css/backgammon-game.css'];"));
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    for (const id of ['backgammon-board', 'backgammon-dice', 'backgammon-roll-text', 'backgammon-turn-history', 'backgammon-invite-url', 'backgammon-watch-url', 'backgammon-game-rejoin-url', 'backgammon-announcer']) {
        assert.ok(page.includes(`id="${id}"`));
        assert.ok(controller.includes(`'${id}'`));
    }
    assert.match(page, /<script type="module" src="\/assets\/js\/backgammon-game\.js\?v=/);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(`${board}\n${controller}`, /\.innerHTML\b/);
    assert.match(board, /export class BackgammonBoardView/);
    assert.match(controller, /export class BackgammonGameController/);
    assert.match(controller, /const POLL_MS = 5000/);
    assert.match(controller, /sinceVersion: force \|\| this\.stateVersion < 0 \? undefined : this\.stateVersion/);
    assert.match(controller, /window\.confirm\('Resign this backgammon game\?'/);
    assert.match(controller, /\/backgammon\/game\.php\?id=\$\{encodeURIComponent\(this\.gameId\)\}/);
    for (const key of ['state_version', 'side_to_move', 'phase', 'opening_roll', 'pip_counts', 'winner_color', 'termination', 'win_type', 'players', 'viewer', 'can_undo', 'can_end_turn', 'board', 'turn', 'last_turn', 'legal_steps', 'turns']) {
        assert.ok(controller.includes(key), `controller reads repository key ${key}`);
    }
    assert.match(css, /max-width:\s*80rem/);
    assert.match(css, /width:\s*100%/);
    assert.match(css, /min-width:\s*0/);
    assert.match(css, /overflow:\s*hidden/);
    assert.match(css, /height:\s*100%/);
    assert.match(css, /@media \(max-width: 560px\)/);
    assert.match(css, /@media \(prefers-reduced-motion: reduce\)[\s\S]*animation:\s*none/);
    assert.match(css, /\.backgammon-die\.is-used/);
    assert.match(css, /\.is-target::after/, 'destinations have a non-colour marker');
    assert.match(css, /\.is-selected[\s\S]*outline:\s*2px dashed/, 'selection has a non-colour dashed cue');
});
