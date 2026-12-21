import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { ClueApiError } from '../htdocs/assets/js/clue-api.js';
import { ClueBoardView } from '../htdocs/assets/js/clue-board.js';
import { ClueGameController, clueActionAvailability, mergeClueGame } from '../htdocs/assets/js/clue-game.js';
import { ClueNotebook } from '../htdocs/assets/js/clue-notebook.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');

const state = {
    phase: 'move', turn_seat: 1, turn_number: 2, dice: [3, 4], pending: null,
    detectives: [{ seat: 1, suspect: 'scarlett', status: 'active', card_count: 6 }],
    tokens: { scarlett: 'r0c0' }, weapons: { rope: 'study' }, hand: ['scarlett'], known_cards: [], log: [], solution: null,
    options: { can_roll: false, destinations: ['r0c1', 'study'], passage: null, can_suggest: false, can_accuse: true, can_end_turn: true, show_cards: [] },
};
const game = {
    id: 'game-1', status: 'active', max_players: 4, state_version: 7, host_seat: 1,
    players: [{ seat_number: 1, suspect: 'scarlett', display_name: 'Ada' }],
    viewer: { seat_number: 1, owns_seat: true, is_host: true }, winner_seat: null, termination: null, state,
};

class FakeElement {
    constructor(tag = 'div') {
        this.tagName = tag.toUpperCase(); this.children = []; this.dataset = {}; this.attributes = {}; this.disabled = false; this.value = ''; this.textContent = ''; this.className = ''; this.tabIndex = 0;
        this.style = { values: {}, setProperty: (name, value) => { this.style.values[name] = String(value); } };
    }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = [...children]; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    addEventListener() {}
    contains(node) { return this === node || this.children.some((child) => child?.contains?.(node)); }
    closest() { return this; }
}
class FakeButton extends FakeElement { constructor() { super('button'); this.type = 'submit'; } }
class FakeFragment extends FakeElement { constructor() { super('#fragment'); } }
class FakeDocument {
    createElement(tag) { return tag === 'button' ? new FakeButton() : new FakeElement(tag); }
    createDocumentFragment() { return new FakeFragment(); }
}
const descendants = (node) => [node, ...(node.children || []).flatMap(descendants)];

const withFakeDom = (callback) => {
    const previous = { document: globalThis.document, Element: globalThis.Element, HTMLButtonElement: globalThis.HTMLButtonElement };
    globalThis.document = new FakeDocument();
    globalThis.Element = FakeElement;
    globalThis.HTMLButtonElement = FakeButton;
    try { return callback(); } finally {
        globalThis.document = previous.document;
        globalThis.Element = previous.Element;
        globalThis.HTMLButtonElement = previous.HTMLButtonElement;
    }
};

const memoryStorage = () => {
    const values = new Map();
    return {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, String(value)),
        removeItem: (key) => values.delete(key),
        values,
    };
};

test('short polls preserve state only for the same server-resolved viewer', () => {
    const sameViewer = mergeClueGame(game, {
        id: 'game-1', status: 'active', state_version: 7,
        viewer: { seat_number: 1, owns_seat: true, is_host: true }, players: game.players,
    });
    assert.strictEqual(sameViewer.state, state);

    const spectator = mergeClueGame(game, {
        id: 'game-1', status: 'active', state_version: 7,
        viewer: { seat_number: null, owns_seat: false, is_host: false }, players: game.players,
    });
    assert.equal(spectator.state, null, 'private state is discarded when viewer ownership changes');

    const otherSeat = mergeClueGame(game, {
        id: 'game-1', status: 'active', state_version: 8,
        viewer: { seat_number: 2, owns_seat: true, is_host: false }, players: game.players,
    });
    assert.equal(otherSeat.state, null, 'private state is discarded when the viewer seat changes');
});

test('controller ignores stale versions and keeps a background poll from disabling a legal turn', () => {
    const controller = Object.create(ClueGameController.prototype);
    controller.game = game; controller.gameId = 'game-1'; controller.stateVersion = 7; controller.selectedDestination = '';
    controller.notebook = { setContext() {} }; controller.renderGame = () => { throw new Error('stale state must not render'); };
    assert.equal(controller.applyGame({ ...game, state_version: 6, status: 'finished' }, { announce: false }), false);
    assert.equal(controller.game.status, 'active');
    assert.equal(clueActionAvailability(game, { loading: true }).destinations.length, 2);
    assert.equal(clueActionAvailability(game, { submitting: true }).destinations.length, 0);
});

test('server options gate every action including an off-turn required response', () => {
    const available = clueActionAvailability(game);
    assert.deepEqual(available.destinations, ['r0c1', 'study']);
    assert.equal(available.canAccuse, true);
    assert.equal(available.canRoll, false);

    const responseGame = {
        ...game,
        state: { ...state, turn_seat: 2, phase: 'disprove', options: { can_roll: false, destinations: [], passage: null, can_suggest: false, can_accuse: false, can_end_turn: false, show_cards: ['rope', 'study'] } },
    };
    const response = clueActionAvailability(responseGame);
    assert.deepEqual(response.showCards, ['rope', 'study']);
    assert.equal(response.canAccuse, false);
    assert.equal(clueActionAvailability({ ...responseGame, viewer: { seat_number: null, owns_seat: false, is_host: false } }).showCards.length, 0);

    const waiting = { ...game, status: 'waiting', state: null, players: [{}, {}, {}], viewer: { seat_number: 1, owns_seat: true, is_host: true } };
    assert.equal(clueActionAvailability(waiting).canStart, true);
    assert.equal(clueActionAvailability(waiting).canCreateInvite, true);
    assert.equal(clueActionAvailability({ ...waiting, players: [{}, {}] }).canStart, false);
    assert.equal(clueActionAvailability({ ...waiting, viewer: { seat_number: 2, owns_seat: true, is_host: false } }).canCreateInvite, false);
    assert.equal(clueActionAvailability({ ...waiting, players: [{}, {}, {}, {}] }).canCreateInvite, false);
    const left = { ...game, state: { ...state, detectives: [{ seat: 1, suspect: 'scarlett', status: 'left', card_count: 6 }] } };
    assert.equal(clueActionAvailability(left).canLeave, false);
    const eliminated = { ...game, state: { ...state, detectives: [{ seat: 1, suspect: 'scarlett', status: 'eliminated', card_count: 6 }] } };
    assert.equal(clueActionAvailability(eliminated).canLeave, true);
});

test('viewer changes on an unchanged short poll trigger an immediate full fetch', async () => {
    const controller = Object.create(ClueGameController.prototype);
    const calls = [];
    const spectatorShort = { ...game, state_version: 7, state: undefined, viewer: { seat_number: null, owns_seat: false, is_host: false } };
    const spectatorFull = { ...spectatorShort, state };
    controller.game = game; controller.gameId = 'game-1'; controller.stateVersion = 7; controller.loading = false; controller.submitting = false; controller.destroyed = false;
    controller.needsFullState = false; controller.selectedDestination = ''; controller.historyEntries = [];
    controller.elements = { actionMessage: {} }; controller.notebook = { setContext() {} }; controller.renderGame = () => {}; controller.announceChange = () => {}; controller.showError = () => {}; controller.message = () => {};
    controller.api = { game: async (_id, since) => { calls.push(since); return calls.length === 1 ? spectatorShort : spectatorFull; } };
    await controller.refresh({ quiet: true });
    assert.deepEqual(calls, [7, undefined]);
    assert.strictEqual(controller.game.state, state);
    assert.equal(controller.needsFullState, false);
});

test('spectators never receive a false turn announcement when turn_seat becomes null', () => {
    const controller = Object.create(ClueGameController.prototype);
    let announcement = '';
    controller.game = { ...game, status: 'finished', viewer: { seat_number: null, owns_seat: false, is_host: false }, state: { ...state, turn_seat: null, pending: null } };
    controller.announce = (message) => { announcement = message; };
    controller.resultText = () => 'Case closed.';
    controller.announceChange({ ...game, viewer: { seat_number: null, owns_seat: false, is_host: false } });
    assert.equal(announcement, 'Case closed.');
});

test('mutations send expected_version once and force a full refresh after conflicts', async () => {
    const controller = Object.create(ClueGameController.prototype);
    let calls = 0; let refreshed = 0;
    controller.game = game; controller.gameId = 'game-1'; controller.stateVersion = 7; controller.submitting = false;
    controller.elements = { actionMessage: {} };
    controller.api = { action: async (_id, input) => { calls += 1; assert.deepEqual(input, { type: 'roll', expected_version: 7 }); throw new ClueApiError({ status: 409, code: 'state_conflict', message: 'changed' }); } };
    controller.renderActions = () => {}; controller.renderGame = () => {}; controller.message = () => {}; controller.showError = () => {};
    controller.errorMessage = ClueGameController.prototype.errorMessage;
    controller.refreshAfterConflict = async () => { refreshed += 1; };
    await Promise.all([
        controller.runAction({ type: 'roll' }, 'Rolling...'),
        controller.runAction({ type: 'roll' }, 'Rolling...'),
    ]);
    assert.equal(calls, 1, 'duplicate mutation is blocked while submitting');
    assert.equal(refreshed, 1);
    assert.equal(controller.submitting, false);
});

test('successful quiet polls clear loading errors but preserve action errors', async () => {
    const controller = Object.create(ClueGameController.prototype);
    let fail = true;
    controller.destroyed = false; controller.loading = false; controller.submitting = false; controller.gameId = 'game-1'; controller.stateVersion = 7; controller.game = game; controller.needsFullState = false; controller.errorSource = '';
    controller.elements = { error: { hidden: true, textContent: '', dataset: {} }, actionMessage: { textContent: '', dataset: {} }, announcer: { textContent: '' } };
    controller.api = { game: async () => { if (fail) throw new Error('offline'); return game; } };
    controller.applyGame = () => false;
    await controller.refresh({ quiet: true });
    assert.equal(controller.errorSource, 'load');
    assert.equal(controller.elements.error.hidden, false);
    fail = false;
    await controller.refresh({ quiet: true });
    assert.equal(controller.errorSource, '');
    assert.equal(controller.elements.error.hidden, true);
    controller.showError('Action failed.', 'action');
    await controller.refresh({ quiet: true });
    assert.equal(controller.errorSource, 'action');
    assert.equal(controller.elements.error.textContent, 'Action failed.');
});

test('polling avoids overlapping requests and passes since_version', async () => {
    const controller = Object.create(ClueGameController.prototype);
    let finish; const calls = [];
    controller.destroyed = false; controller.loading = false; controller.submitting = false; controller.gameId = 'game-1'; controller.stateVersion = 7; controller.game = game;
    controller.elements = { actionMessage: {} }; controller.message = () => {}; controller.showError = () => {}; controller.renderActions = () => {};
    controller.applyGame = () => true;
    controller.api = { game: (id, since) => { calls.push([id, since]); return new Promise((resolve) => { finish = resolve; }); } };
    const first = controller.refresh({ quiet: true });
    await controller.refresh({ quiet: true });
    assert.deepEqual(calls, [['game-1', 7]]);
    finish(game);
    await first;
    assert.equal(controller.loading, false);
});

test('board renders definition dimensions, room labels, doors, occupants, and legal destinations', () => withFakeDom(() => {
    const element = new FakeElement('div');
    const selected = [];
    const board = new ClueBoardView(element, { onSelect: (destination) => selected.push(destination) });
    board.setDefinition({
        rows: 2, columns: 2, grid: ['S.', '##'],
        rooms: [{ id: 'study', label: 'Study', code: 'S', passage: 'kitchen' }, { id: 'kitchen', label: 'Kitchen', code: 'K', passage: 'study' }],
        doors: [{ room: 'study', square: 'r0c1', side: 'left' }], starts: {},
        suspects: [{ id: 'scarlett', label: 'Miss Scarlett' }], weapons: [{ id: 'rope', label: 'Rope' }],
    });
    board.setState({ tokens: { scarlett: 'study' }, weapons: { rope: 'study' }, destinations: ['study', 'r0c1'] });
    const nodes = descendants(element);
    const cells = nodes.filter((node) => node.dataset?.square);
    assert.equal(cells.length, 4);
    assert.equal(element.children[0].style.values['--clue-columns'], '2');
    assert.ok(nodes.some((node) => node.textContent === 'Study'));
    assert.ok(cells.some((cell) => cell.dataset.door === 'left'));
    assert.equal(cells.filter((cell) => cell.dataset.destination).length, 2);
    assert.match(cells.find((cell) => cell.dataset.room === 'study').attributes['aria-label'], /Miss Scarlett.*Rope/);
    board.select('study');
    assert.deepEqual(selected, ['study']);
    board.setSelected('r0c1');
    assert.equal(board.selected, 'r0c1', 'the labelled destination control can synchronize the board highlight');
}));

test('notebook persists locally, isolates games and viewer seats, resets, and tolerates denied storage', () => {
    const storage = memoryStorage();
    const notebook = new ClueNotebook(null, { storage });
    notebook.setContext('game-a', 1); notebook.update('rope', 'excluded');
    assert.deepEqual(notebook.snapshot(), { rope: 'excluded' });
    notebook.setContext('game-a', 2);
    assert.deepEqual(notebook.snapshot(), {});
    notebook.update('study', 'possible');
    notebook.setContext('game-a', 1);
    assert.deepEqual(notebook.snapshot(), { rope: 'excluded' });
    notebook.setContext('game-b', 1);
    assert.deepEqual(notebook.snapshot(), {});
    notebook.reset();
    const denied = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }, removeItem() { throw new Error('denied'); } };
    assert.doesNotThrow(() => { const privateNotes = new ClueNotebook(null, { storage: denied }); privateNotes.setContext('game', 1); privateNotes.update('rope', 'confirmed'); privateNotes.reset(); });
});

test('game page, controller, board, notebook and responsive CSS share the required contract', async () => {
    const [page, controller, board, notebook, css] = await Promise.all([
        read('htdocs/clue/game.php'), read('htdocs/assets/js/clue-game.js'), read('htdocs/assets/js/clue-board.js'), read('htdocs/assets/js/clue-notebook.js'), read('htdocs/assets/css/clue-game.css'),
    ]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/clue.css', '/assets/css/clue-game.css'];"));
    assert.match(page, /<main[^>]*data-clue-game/);
    for (const id of ['clue-board', 'clue-game-summary', 'clue-game-error', 'clue-turn-status', 'clue-seat-list', 'clue-action-panel', 'clue-action-message', 'clue-hand', 'clue-notebook', 'clue-history', 'clue-invite-url', 'clue-rejoin-url', 'clue-announcer']) {
        assert.ok(page.includes(`id="${id}"`), `page includes #${id}`);
        assert.ok(controller.includes(`'${id}'`), `controller resolves #${id}`);
    }
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    assert.match(page, /<script type="module" src="\/assets\/js\/clue-game\.js\?v=/);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(`${controller}\n${board}\n${notebook}`, /\.innerHTML\b/);
    assert.match(controller, /class ClueGameController/);
    assert.match(board, /class ClueBoardView/);
    assert.match(notebook, /class ClueNotebook/);
    assert.match(controller, /const POLL_MS = 5000/);
    assert.match(css, /grid-template-columns:\s*minmax\(0, 1\.65fr\)/);
    assert.match(css, /@media \(max-width: 900px\)[\s\S]*grid-template-columns:\s*minmax\(0, 1fr\)/);
    assert.match(css, /\.clue-board-grid[\s\S]*width:\s*100%[\s\S]*min-width:\s*0/);
    assert.match(css, /min-height:\s*44px/);
    assert.match(css, /@media \(max-width: 600px\)[\s\S]*\.clue-room-code/);
    assert.ok(page.includes('class="public-visually-hidden" id="clue-announcer"'));
});
