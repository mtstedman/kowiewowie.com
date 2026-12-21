import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { HearthmereApiError } from '../htdocs/assets/js/hearthmere-api.js';
import { hearthmereBoardGeometry, hearthmereTargetLabel } from '../htdocs/assets/js/hearthmere-board.js';
import { hearthmereHandActions } from '../htdocs/assets/js/hearthmere-hand.js';
import { HearthmereGameController, HEARTHMERE_POLL_MS, hearthmereActionAvailability, mergeHearthmereGame, owedActionSignature } from '../htdocs/assets/js/hearthmere-game.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');
const goods = (values = {}) => ({ birch: 0, peat: 0, salt: 0, barley: 0, copper: 0, ...values });
const board = {
    hexes: [
        { id: 0, q: 0, r: 0, terrain: 'birch', number: 5 },
        { id: 1, q: 1, r: 0, terrain: 'mere', number: null },
        { id: 2, q: 0, r: 1, terrain: 'salt', number: 8 },
    ],
    vertices: [
        { id: 0, x: 0, y: 0 }, { id: 1, x: 0.8660254, y: .5 }, { id: 2, x: 0, y: 1 },
    ],
    edges: [{ id: 0, a: 0, b: 1 }, { id: 1, a: 1, b: 2 }], docks: [{ id: 0, edge: 0, good: null, rate: 3 }], fog_hex: 1,
};
const options = {
    actions: ['roll', 'build_trail', 'build_cottage', 'build_hall', 'buy_tiding', 'bank_trade', 'offer_trade', 'respond_trade', 'confirm_trade', 'cancel_trade', 'play_tiding', 'end_turn', 'leave'],
    trail_edges: [0, 1], cottage_vertices: [1], hall_vertices: [2], setup: [], fog_targets: [{ hex: 0, victims: [1] }], playable_tidings: ['lantern_watch', 'trailblazers', 'bounty', 'toll'], discard_count: 0,
};
const view = {
    phase: 'main', turn_seat: 0, turn: 4, dice: [3, 4], board, trails: [], buildings: [],
    players: [{ seat: 0, goods_count: 6, tidings_count: 4, lanterns_played: 0, trail_length: 1, renown: 2, trails_left: 13, cottages_left: 4, halls_left: 4, left: false, longest_trail: false, lantern_keeper: false }],
    self: { seat: 0, goods: goods({ birch: 2, peat: 1, salt: 1, barley: 1, copper: 1 }), tidings: [{ card: 'lantern_watch', playable: true }, { card: 'festival', playable: false }], renown_total: 3, rates: goods({ birch: 3, peat: 4, salt: 4, barley: 4, copper: 2 }) },
    bank: goods({ birch: 10, peat: 10, salt: 10, barley: 10, copper: 10 }), deck_count: 12,
    pending: { discards: [], trade: { seat: 1, give: goods({ birch: 1 }), want: goods({ salt: 1 }), responses: [{ seat: 0, status: 'waiting' }] } }, options, log: [], winner_seat: null, termination: null,
};
const game = { id: 'game-1', status: 'active', version: 7, max_players: 4, host_seat: 0, viewer_seat: 0, seats: [{ seat: 0, display_name: 'Ada' }, { seat: 1, display_name: 'Bo' }], view };

const controllerShell = (startingGame, api) => {
    const controller = Object.create(HearthmereGameController.prototype);
    controller.game = startingGame; controller.gameId = startingGame.id; controller.stateVersion = startingGame.version; controller.submitting = false; controller.selection = { mode: 'build_trail', edge: 1 }; controller.api = api;
    controller.elements = { actionMessage: {}, error: { hidden: true, dataset: {}, textContent: '' }, announcer: { textContent: '' } };
    controller.renderActions = () => {}; controller.renderHand = () => {}; controller.render = () => {}; controller.message = () => {}; controller.showError = () => {}; controller.cancelMode = () => { controller.selection = {}; };
    controller.applyGame = (incoming) => { const merged = mergeHearthmereGame(controller.game, incoming); if (merged.accepted) { controller.game = merged.game; controller.stateVersion = merged.game.version; } return merged.changed; };
    return controller;
};

test('board geometry follows server pointy-top units and indexes all targets', () => {
    const geometry = hearthmereBoardGeometry(board, 100);
    assert.equal(geometry.vertices.length, 3);
    assert.equal(geometry.edges.length, 2);
    assert.ok(Math.abs(geometry.vertexById.get(1).x - 86.60254) < 1e-8);
    assert.equal(geometry.hexById.get(0).center.y, 0);
    assert.equal(geometry.hexById.get(2).center.y, 150);
    assert.equal(geometry.hexById.get(0).points.length, 6);
    assert.ok(geometry.viewBox[2] > 100 && geometry.viewBox[3] > 100);
    assert.match(hearthmereTargetLabel(board, 'hex', 0), /birch grove.*number 5/);
    assert.match(hearthmereTargetLabel(board, 'edge', 0), /dock 3:1 any good/);
});

test('server options exclusively drive seated controls while spectators get none', () => {
    const available = hearthmereActionAvailability(game);
    assert.deepEqual(available.actions, options.actions);
    assert.deepEqual(available.trailEdges, [0, 1]);
    assert.deepEqual(available.cottageVertices, [1]);
    assert.deepEqual(available.playableTidings, ['lantern_watch', 'trailblazers', 'bounty', 'toll']);
    assert.deepEqual(hearthmereHandActions(view), options.actions);

    const spectator = { ...game, viewer_seat: null, view: { ...view, self: null, options: null } };
    assert.deepEqual(hearthmereActionAvailability(spectator).actions, []);
    assert.deepEqual(hearthmereHandActions(spectator.view), []);

    const waiting = { ...game, status: 'waiting', view: null, version: 2, seats: [{ seat: 0 }, { seat: 1 }] };
    assert.equal(hearthmereActionAvailability(waiting).canStart, true);
    assert.equal(hearthmereActionAvailability({ ...waiting, viewer_seat: 1 }).canStart, false);
});

test('polling merge rejects older versions and preserves an omitted view only for the same viewer', () => {
    const unchanged = mergeHearthmereGame(game, { ...game, view: undefined, unchanged: true });
    assert.equal(unchanged.accepted, true);
    assert.strictEqual(unchanged.game.view, view);

    const stale = mergeHearthmereGame(game, { ...game, version: 6, status: 'finished' });
    assert.equal(stale.accepted, false);
    assert.strictEqual(stale.game, game);

    const spectator = mergeHearthmereGame(game, { ...game, viewer_seat: null, view: undefined });
    assert.equal(spectator.viewerChanged, true);
    assert.equal(spectator.game.view, null, 'private view is not retained after viewer ownership changes');
    assert.equal(HEARTHMERE_POLL_MS, 5000);
});

test('rendering maps offered edges correctly and unchanged polls do not replace the UI', () => {
    const controller = Object.create(HearthmereGameController.prototype);
    controller.game = game; controller.stateVersion = 7; controller.needsFullView = false; controller.submitting = false; controller.selection = { mode: 'build_trail', edge: null, edges: [] };
    let boardState; let renders = 0; controller.board = { setState: (state) => { boardState = state; } }; controller.render = () => { renders += 1; }; controller.announceChanges = () => {};
    controller.renderBoard();
    assert.deepEqual(boardState.targets.edges, [0, 1]);
    const incoming = { id: game.id, status: game.status, version: 7, max_players: 4, host_seat: 0, viewer_seat: 0, seats: game.seats, unchanged: true };
    assert.equal(controller.applyGame(incoming, { announce: false }), false);
    assert.equal(renders, 0);
});

test('a stale optional target mode yields to a newly required fog choice', () => {
    const fogGame = { ...game, view: { ...view, phase: 'fog', options: { ...options, actions: ['move_fog', 'leave'] } } };
    const controller = Object.create(HearthmereGameController.prototype); controller.game = fogGame; controller.submitting = false; controller.selection = { mode: 'build_trail', edge: 0, edges: [] };
    const button = () => ({ hidden: false, disabled: false });
    controller.elements = { actionPanel: {}, guidance: {}, startButton: button(), rollButton: button(), buildTrail: button(), buildCottage: button(), buildHall: button(), buyTiding: button(), endTurn: button(), leaveButton: button() };
    controller.renderTargetForm = () => {};
    controller.renderActions();
    assert.equal(controller.selection.mode, 'move_fog');
});

test('state conflict refetch keeps an ordinary selection for explicit reconfirmation', async () => {
    const calls = [];
    const controller = controllerShell(game, {
        action: async (_id, input) => { calls.push(['action', input]); throw new HearthmereApiError({ status: 409, code: 'state_conflict' }); },
        game: async () => ({ ...game, version: 8, view: { ...view, options: { ...options, trail_edges: [1] } } }),
    });
    const selected = controller.selection;
    assert.equal(await controller.runAction({ type: 'build_trail', edge: 1 }, 'Building...', { clearSelection: true }), false);
    assert.strictEqual(controller.selection, selected);
    assert.equal(calls.length, 1, 'ordinary actions are not automatically resent');
    assert.equal(controller.stateVersion, 8);
});

test('simultaneous discard is resent once only while the same response is still owed', async () => {
    const discardOptions = { ...options, actions: ['discard', 'leave'], discard_count: 2 };
    const discardView = { ...view, phase: 'discard', pending: { discards: [{ seat: 0, count: 2 }], trade: null }, options: discardOptions };
    const discardGame = { ...game, view: discardView };
    const input = { type: 'discard', goods: goods({ birch: 1, peat: 1 }) };
    assert.ok(owedActionSignature(discardGame, input));
    let mutations = 0;
    const controller = controllerShell(discardGame, {
        action: async (_id, payload) => { mutations += 1; if (mutations === 1) throw new HearthmereApiError({ status: 409, code: 'state_conflict' }); return { ...discardGame, version: 9, view: { ...discardView, pending: { discards: [], trade: null }, options: { ...discardOptions, actions: ['leave'], discard_count: 0 } } }; },
        game: async () => ({ ...discardGame, version: 8 }),
    });
    assert.equal(await controller.runAction(input, 'Discarding...'), true);
    assert.equal(mutations, 2);
});

test('simultaneous player-trade response is resent once only when the offer is unchanged', async () => {
    const input = { type: 'respond_trade', accept: true };
    assert.ok(owedActionSignature(game, input));
    let mutations = 0;
    const controller = controllerShell(game, {
        action: async () => { mutations += 1; if (mutations === 1) throw new HearthmereApiError({ status: 409, code: 'state_conflict' }); return { ...game, version: 9, view: { ...view, pending: { ...view.pending, trade: { ...view.pending.trade, responses: [{ seat: 0, status: 'accepted' }] } }, options: { ...options, actions: options.actions.filter((action) => action !== 'respond_trade') } } }; },
        game: async () => ({ ...game, version: 8 }),
    });
    assert.equal(await controller.runAction(input, 'Answering...'), true);
    assert.equal(mutations, 2);
});

test('page and modules expose the complete accessible gameplay contract', async () => {
    const [page, controller, boardSource, hand, css] = await Promise.all([
        read('htdocs/hearthmere/game.php'), read('htdocs/assets/js/hearthmere-game.js'), read('htdocs/assets/js/hearthmere-board.js'), read('htdocs/assets/js/hearthmere-hand.js'), read('htdocs/assets/css/hearthmere-game.css'),
    ]);
    assert.match(page, /<main class="hearthmere-page hearthmere-game-page" data-hearthmere-game data-phase="loading">/);
    assert.ok(page.includes("$pageStyles = ['/assets/css/hearthmere.css', '/assets/css/hearthmere-game.css'];"));
    for (const id of ['hearthmere-board', 'hearthmere-action-panel', 'hearthmere-target-select', 'hearthmere-hand', 'hearthmere-seat-list', 'hearthmere-game-invite', 'hearthmere-game-recovery', 'hearthmere-log', 'hearthmere-result', 'hearthmere-announcer']) {
        assert.ok(page.includes(`id="${id}"`)); assert.ok(controller.includes(`'${id}'`));
    }
    assert.match(boardSource, /class HearthmereBoardView/); assert.match(hand, /class HearthmereHandView/); assert.match(controller, /class HearthmereGameController/);
    assert.match(css, /\.hearthmere-game-page \[hidden\] \{ display: none !important; \}/);
    assert.match(boardSource, /role: 'group'/); assert.match(boardSource, /hearthmereTargetLabel/);
    assert.match(hand, /goodsInputs\('offer\.want', null\)/);
    assert.match(controller, /Choose an edge to add/); assert.match(controller, /this\.selection\.edges\.includes\(id\).*filter/s);
    assert.match(controller, /showError\(this\.errorMessage\(error, 'That private link could not be used\.'\), 'link'\)/);
    for (const action of ['setup_place', 'roll', 'discard', 'move_fog', 'build_trail', 'build_cottage', 'build_hall', 'buy_tiding', 'bank_trade', 'offer_trade', 'respond_trade', 'confirm_trade', 'cancel_trade', 'end_turn', 'leave', 'play_tiding', 'start']) assert.ok(controller.includes(action) || hand.includes(action), `covers ${action}`);
    for (const card of ['lantern_watch', 'festival', 'trailblazers', 'bounty', 'toll']) assert.ok(`${controller}\n${hand}`.includes(card), `covers ${card}`);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i); assert.doesNotMatch(page, /\son[a-z]+\s*=/i); assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(`${controller}\n${boardSource}\n${hand}`, /\.innerHTML\b/);
    assert.match(boardSource, /tabindex: '0'/); assert.match(boardSource, /event\.key !== 'Enter'.*event\.key !== ' '/s); assert.match(css, /stroke-width:\s*44/); assert.match(css, /min-width:\s*39rem/);
    assert.match(css, /@media \(max-width: 1000px\)[\s\S]*grid-template-columns:\s*minmax\(0, 1fr\)/); assert.match(css, /@media \(prefers-reduced-motion: reduce\)[\s\S]*animation:\s*none/);
});
