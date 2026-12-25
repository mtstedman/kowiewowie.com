import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { MahjongApiError } from '../htdocs/assets/js/mahjong-api.js';
import { MahjongTileArt } from '../htdocs/assets/js/mahjong-tiles.js';
import { MahjongBoardView, nextMahjongHandFocus } from '../htdocs/assets/js/mahjong-board.js';
import { MahjongGameController, mahjongActionAvailability, mergeMahjongGame } from '../htdocs/assets/js/mahjong-game.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');

class FakeClassList { constructor(node) { this.node = node; } add(...names) { this.node.className = [...new Set(`${this.node.className} ${names.join(' ')}`.trim().split(/\s+/))].join(' '); } contains(name) { return this.node.className.split(/\s+/).includes(name); } }
class FakeNode {
    constructor(tag, ownerDocument = null) { this.tagName = tag; this.ownerDocument = ownerDocument; this.children = []; this.attributes = {}; this.dataset = {}; this.className = ''; this.classList = new FakeClassList(this); this.textContent = ''; this.tabIndex = 0; this.hidden = false; this.disabled = false; }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = [...nodes]; }
    setAttribute(name, value) { this.attributes[name] = String(value); if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())] = String(value); }
    addEventListener() {}
    contains(node) { return this === node || this.children.some((child) => child?.contains?.(node)); }
    querySelectorAll(selector) { const all = descendants(this).slice(1); return selector === 'button[data-hand-index]' ? all.filter((node) => node.tagName === 'button' && node.dataset.handIndex !== undefined) : []; }
    closest(selector) { return selector === 'button[data-hand-index]' && this.tagName === 'button' && this.dataset.handIndex !== undefined ? this : null; }
    focus() { this.ownerDocument.activeElement = this; }
}
class FakeDocument {
    constructor() { this.activeElement = null; }
    createElement(tag) { return new FakeNode(tag, this); }
    createElementNS(_namespace, tag) { return new FakeNode(tag, this); }
    createDocumentFragment() { return new FakeNode('#fragment', this); }
}
const descendants = (node) => [node, ...(node.children || []).flatMap(descendants)];
const markup = (node) => `<${node.tagName} ${Object.entries(node.attributes).sort().map(([key, value]) => `${key}="${value}"`).join(' ')} class="${node.className}">${node.textContent}${node.children.map(markup).join('')}</${node.tagName}>`;
const tiles = [
    ...['dots', 'bamboo', 'characters'].flatMap((suit) => Array.from({ length: 9 }, (_, index) => ({ id: index, suit, rank: index + 1, code: `${suit}-${index + 1}` }))),
    ...['east', 'south', 'west', 'north'].map((rank, index) => ({ id: 27 + index, suit: 'wind', rank, code: `wind-${rank}` })),
    ...['red', 'green', 'white'].map((rank, index) => ({ id: 31 + index, suit: 'dragon', rank, code: `dragon-${rank}` })),
];

const activeGame = () => ({
    id: 'game-1', status: 'active', state_version: 7, phase: 'discard', current_seat: 'east', turn_number: 1, wall_remaining: 82, winner_seat: null, termination: null,
    players: ['east', 'south', 'west', 'north'].map((seat) => ({ seat, display_name: seat, claimed: true, viewer_controls_seat: seat === 'east' })),
    viewer: { seat: 'east', owns_seat: true, controls_current_turn: true },
    table: {
        phase: 'discard', current_seat: 'east', dealer: 'east', turn_number: 1, wall_remaining: 82, last_discard: null,
        seats: [
            { seat: 'east', hand_count: 14, melds: [], discards: [], awaiting_claim: false },
            { seat: 'south', hand_count: 10, melds: [{ type: 'kong', concealed: true, tiles: [null, null, null, null] }], discards: [], awaiting_claim: false },
            { seat: 'west', hand_count: 13, melds: [], discards: [], awaiting_claim: false },
            { seat: 'north', hand_count: 13, melds: [], discards: [], awaiting_claim: false },
        ], hand: tiles.slice(0, 14), legal_actions: [], winner_seat: null, termination: null, score: null,
    },
    legal_actions: [{ type: 'discard', tile_id: 0 }, { type: 'declare_kong', tile_id: 1 }, { type: 'declare_win' }, { type: 'resign' }], moves: [],
});

test('all 34 tile faces and the back are deterministic, labelled, and unique', () => {
    const documentNode = new FakeDocument(); const art = new MahjongTileArt();
    const faces = tiles.map((tile) => art.createElement(documentNode, tile));
    assert.equal(faces.length, 34); assert.equal(new Set(faces.map(markup)).size, 34);
    faces.forEach((face) => { assert.equal(face.attributes.role, 'img'); assert.ok(face.attributes['aria-label']); assert.equal(markup(face), markup(art.createElement(documentNode, tiles.find((tile) => tile.code === face.attributes['data-tile-code'])))); });
    const back = art.createElement(documentNode, null, { faceDown: true });
    assert.equal(back.attributes.role, 'img'); assert.match(back.attributes['aria-label'], /face-down/i); assert.ok(!new Set(faces.map(markup)).has(markup(back)));
});

test('hand navigation wraps, reaches edges, and leaves unrelated keys unchanged', () => {
    assert.equal(nextMahjongHandFocus(14, 0, 'ArrowLeft'), 13); assert.equal(nextMahjongHandFocus(14, 13, 'ArrowRight'), 0);
    assert.equal(nextMahjongHandFocus(14, 5, 'Home'), 0); assert.equal(nextMahjongHandFocus(14, 5, 'End'), 13); assert.equal(nextMahjongHandFocus(14, 5, 'Escape'), 5);
});

test('board renders selectable hand buttons and concealed opponent kongs face-down', () => {
    const previous = { document: globalThis.document, Element: globalThis.Element, HTMLElement: globalThis.HTMLElement };
    const documentNode = new FakeDocument(); globalThis.document = documentNode; globalThis.Element = FakeNode; globalThis.HTMLElement = FakeNode;
    try {
        const root = new FakeNode('div', documentNode); const board = new MahjongBoardView(root); board.setGame(activeGame());
        assert.equal(root.querySelectorAll('button[data-hand-index]').length, 14);
        const backs = descendants(root).filter((node) => node.attributes?.['data-tile-code'] === 'face-down'); assert.equal(backs.length, 4);
        assert.ok(backs.every((node) => /Concealed South tile/.test(node.attributes['aria-label'])));
    } finally { globalThis.document = previous.document; globalThis.Element = previous.Element; globalThis.HTMLElement = previous.HTMLElement; }
});

test('availability is driven only by legal_actions and hides every action from spectators', () => {
    const game = activeGame();
    assert.deepEqual(mahjongActionAvailability(game), { canDiscard: true, canKong: true, canWin: true, canPung: false, canChow: false, canPass: false, canResign: true });
    assert.deepEqual(mahjongActionAvailability({ ...game, viewer: { seat: null, owns_seat: false, controls_current_turn: false } }), { canDiscard: false, canKong: false, canWin: false, canPung: false, canChow: false, canPass: false, canResign: false });
    const claims = { ...game, legal_actions: [{ type: 'claim', claim: 'pung', tile_ids: [1, 2] }, { type: 'claim', claim: 'chow', tile_ids: [3, 4] }, { type: 'pass' }] };
    assert.deepEqual(mahjongActionAvailability(claims), { canDiscard: false, canKong: false, canWin: false, canPung: true, canChow: true, canPass: true, canResign: false });
});

test('sparse current polls preserve table data and stale responses are rejected', () => {
    const game = activeGame(); const sparse = mergeMahjongGame(game, { id: game.id, status: 'active', state_version: 7, viewer: game.viewer });
    assert.equal(sparse.accepted, true); assert.strictEqual(sparse.game.table, game.table); assert.strictEqual(sparse.game.legal_actions, game.legal_actions);
    const stale = mergeMahjongGame(game, { ...game, state_version: 6 }); assert.equal(stale.accepted, false); assert.strictEqual(stale.game, game);
});

test('state_conflict forces a full refresh after an action', async () => {
    const game = activeGame(); const reloads = [];
    const controller = Object.create(MahjongGameController.prototype); Object.assign(controller, { game, gameId: game.id, stateVersion: 7, submitting: false, loading: false, api: {
        submitAction: async () => { throw new MahjongApiError({ status: 409, error: 'state_conflict' }); },
        getGame: async (id, options) => { reloads.push([id, options]); return { ...game, state_version: 8 }; },
    }, board: { selectedTileIds: () => [0], setBusy() {}, clearSelection() {} }, elements: { boardMessage: { textContent: '', dataset: {} }, error: { hidden: true, textContent: '', dataset: {} }, discardButton: {}, kongButton: {}, winButton: {}, pungButton: {}, chowButton: {}, passButton: {}, resignButton: {} }, errorSource: '' });
    controller.renderActions = () => {}; controller.applyGame = (incoming) => { controller.game = incoming; controller.stateVersion = incoming.state_version; return true; };
    await controller.runAction('discard'); assert.deepEqual(reloads, [['game-1', { sinceVersion: undefined }]]); assert.equal(controller.stateVersion, 8); assert.equal(controller.elements.error.hidden, false);
});

test('page and assets satisfy module, polling, keyboard, and CSS contracts', async () => {
    const [page, controller, board, art, css] = await Promise.all([read('htdocs/mahjong/game.php'), read('htdocs/assets/js/mahjong-game.js'), read('htdocs/assets/js/mahjong-board.js'), read('htdocs/assets/js/mahjong-tiles.js'), read('htdocs/assets/css/mahjong-game.css')]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/mahjong.css', '/assets/css/mahjong-game.css'];"));
    assert.match(page, /<script type="module" src="\/assets\/js\/mahjong-game\.js\?v=/); assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i); assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.match(controller, /const POLL_MS = 5000/); assert.match(controller, /sinceVersion: force \|\| this\.stateVersion < 0 \? undefined : this\.stateVersion/); assert.match(controller, /document\.addEventListener\('visibilitychange'/); assert.match(controller, /querySelector\('\[data-mahjong-game\]'\)/);
    for (const key of ['ArrowLeft', 'ArrowRight', 'Enter', "event.key === ' '", 'Escape']) assert.ok(board.includes(key));
    assert.doesNotMatch(`${controller}\n${board}`, /\.innerHTML\b/); assert.doesNotMatch(art, /Math\.random|<img|\.png|\.jpg|\.webp/i);
    assert.match(css, /\.is-target::after/); assert.match(css, /\.is-selected[\s\S]*outline:\s*2px dashed/); assert.match(css, /@media \(prefers-reduced-motion: reduce\)[\s\S]*animation:\s*none/);
});
