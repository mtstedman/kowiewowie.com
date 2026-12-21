import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { BlokusApi, BlokusApiError } from '../htdocs/assets/js/blokus-api.js';
import { BlokusBoardView, buildPlacementPayload, placementControlsEnabled, transformPieceCells } from '../htdocs/assets/js/blokus-board.js';
import { BlokusGameController, mergeGameView, shouldAnnounceGameUpdate } from '../htdocs/assets/js/blokus-game.js';
import { claimInviteRequest, recoverSeatRequest } from '../htdocs/assets/js/blokus-index.js';

const baseGame = (version = 1) => ({
    id: 'game-1', status: 'active', state_version: version,
    players: [{ color: 'blue', display_name: 'Blue player' }],
    viewer: { color: 'blue', spectator: false },
    state: { board: Array.from({ length: 20 }, () => Array(20).fill(null)), remaining: { blue: ['V3'], yellow: [], red: [], green: [] }, current_color: 'blue', turn: 0, blocked: [], last_piece: { blue: null, yellow: null, red: null, green: null }, scores: { blue: 0, yellow: 0, red: 0, green: 0 }, winners: [], termination: null },
    piece_catalog: [{ id: 'V3', cells: [[0, 0], [1, 0], [0, 1]] }],
});

test('piece transforms and placement payload use the domain transform order', () => {
    assert.deepEqual(transformPieceCells([[0, 0], [1, 0], [0, 1]], 1, true), [[1, 0], [0, 1], [1, 1]]);
    assert.deepEqual(buildPlacementPayload({ pieceId: 'V3', rotation: 5, reflected: true, x: 7, y: 9 }, 12), {
        piece_id: 'V3', rotation: 1, reflected: true, x: 7, y: 9, expected_version: 12,
    });
});

test('sparse responses retain canonical state/catalog and older responses are discarded', () => {
    const original = baseGame(4);
    const sparse = mergeGameView(original, { id: 'game-1', status: 'active', state_version: 4, players: [...original.players, { color: 'yellow', display_name: 'Yellow player' }], viewer: original.viewer });
    assert.equal(sparse.accepted, true);
    assert.equal(sparse.game.state, original.state);
    assert.equal(sparse.game.piece_catalog, original.piece_catalog);
    assert.equal(sparse.game.players.length, 2);
    const old = mergeGameView(sparse.game, { ...baseGame(3), state_version: 3 });
    assert.equal(old.accepted, false);
    assert.equal(old.game, sparse.game);
});

test('read-only and turn gating only enables the active seated current color', () => {
    assert.equal(placementControlsEnabled(baseGame(), false), true);
    assert.equal(placementControlsEnabled({ ...baseGame(), viewer: { color: null, spectator: true } }), false);
    assert.equal(placementControlsEnabled({ ...baseGame(), status: 'waiting' }), false);
    assert.equal(placementControlsEnabled({ ...baseGame(), status: 'finished' }), false);
    assert.equal(placementControlsEnabled({ ...baseGame(), state: { ...baseGame().state, current_color: 'red' } }), false);
    assert.equal(placementControlsEnabled(baseGame(), true), false);
});

test('conflict refresh keeps the selected placement available for another confirmation', async () => {
    const selection = { pieceId: 'V3', rotation: 0, reflected: false, x: 2, y: 3 };
    let cleared = false;
    let refreshed = false;
    const controller = Object.create(BlokusGameController.prototype);
    Object.assign(controller, {
        gameId: 'game-1', game: baseGame(1), stateVersion: 1, submitting: false, spectateToken: '', selectionFits: true,
        api: {
            submitMove: async () => { throw Object.assign(new Error('stale'), { status: 409, error: 'state_conflict' }); },
            getGame: async () => { refreshed = true; return baseGame(2); },
        },
        board: { getPlacement: () => selection, previewFits: () => true, clearSelection: () => { cleared = true; } },
        elements: { boardMessage: {}, error: {} },
        renderControls() {}, message(element, text) { element.textContent = text; }, showError(text) { this.lastError = text; },
        applyGame(game) { this.game = game; this.stateVersion = game.state_version; },
        canPlace() { return placementControlsEnabled(this.game, this.submitting); },
    });
    assert.equal(await controller.submitPlacement(), false);
    assert.equal(refreshed, true);
    assert.equal(cleared, false, 'the preview is not cleared after a conflict');
    assert.equal(controller.stateVersion, 2);
    assert.match(controller.lastError, /reposition or confirm/i);
});

test('placement errors remain actionable across polling and use backend rule codes', () => {
    const controller = Object.create(BlokusGameController.prototype);
    Object.assign(controller, { loadError: '', placementError: '', elements: { error: { hidden: true, dataset: {}, textContent: '' } } });
    controller.showError('Choose another placement.', 'placement');
    controller.showError('', 'load');
    assert.equal(controller.elements.error.hidden, false);
    assert.equal(controller.elements.error.textContent, 'Choose another placement.');
    assert.equal(controller.errorMessage(new BlokusApiError({ error: 'illegal_move', details: { rule: 'own_edge_contact' } }), 'fallback'), 'Your pieces may touch only at corners, not along an edge.');
    assert.equal(controller.errorMessage(new BlokusApiError({ error: 'illegal_move', details: { rule: 'own_corner_required' } }), 'fallback'), 'That piece must touch one of your pieces diagonally.');
});

test('equal-version waiting to active updates are announced', () => {
    const waiting = { ...baseGame(4), status: 'waiting' };
    const active = { ...baseGame(4), status: 'active' };
    const merged = mergeGameView(waiting, active);
    assert.equal(merged.changed, false, 'the state version is unchanged');
    assert.equal(shouldAnnounceGameUpdate(waiting, merged.game), true, 'status changes still reach the live region');
});

test('modified browser shortcuts are not consumed by board placement keys', () => {
    const board = Object.create(BlokusBoardView.prototype);
    let rotated = false;
    board.rotate = () => { rotated = true; };
    board.handleBoardKeydown({ key: 'r', ctrlKey: true, metaKey: false, altKey: false });
    assert.equal(rotated, false);
});

test('invite and recovery UI request helpers wire exact API methods and token bodies', async () => {
    const calls = [];
    const api = { claimLink: async (token) => { calls.push(['claim', token]); return {}; }, rejoin: async (token) => { calls.push(['rejoin', token]); return {}; } };
    await claimInviteRequest(api, 'invite-token');
    await recoverSeatRequest(api, 'recovery-token');
    assert.deepEqual(calls, [['claim', 'invite-token'], ['rejoin', 'recovery-token']]);

    const previousFetch = globalThis.fetch;
    const requests = [];
    globalThis.fetch = async (url, options) => {
        requests.push([url, options]);
        return { ok: true, status: 200, text: async () => JSON.stringify({ data: { game: { id: 'game-1' } } }) };
    };
    try {
        const client = new BlokusApi();
        await client.claimLink('invite-token');
        await client.rejoin('recovery-token');
        await client.submitMove('game-1', { pieceId: 'V3', rotation: 1, reflected: true, x: 7, y: 9, expectedVersion: 12 });
    } finally { globalThis.fetch = previousFetch; }
    assert.equal(requests[0][0], '/api/v1/blokus/links/claim');
    assert.equal(requests[1][0], '/api/v1/blokus/rejoin');
    assert.equal(requests[2][0], '/api/v1/blokus/games/game-1/moves');
    assert.equal(requests[0][1].credentials, 'include');
    assert.deepEqual(JSON.parse(requests[0][1].body), { token: 'invite-token' });
    assert.deepEqual(JSON.parse(requests[1][1].body), { token: 'recovery-token' });
    assert.deepEqual(JSON.parse(requests[2][1].body), { piece_id: 'V3', rotation: 1, reflected: true, x: 7, y: 9, expected_version: 12 });
});

test('Blokus pages and responsive board expose the accessible interface contract', async () => {
    const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');
    const [lobby, game, css, board] = await Promise.all([read('htdocs/blokus/index.php'), read('htdocs/blokus/game.php'), read('htdocs/assets/css/blokus.css'), read('htdocs/assets/js/blokus-board.js')]);
    for (const [source, module] of [[lobby, 'blokus-index'], [game, 'blokus-game']]) {
        assert.ok(source.includes("$pageStyles = ['/assets/css/blokus.css'];"));
        assert.ok(source.includes(`/assets/js/${module}.js?v=`));
        assert.doesNotMatch(source, /\son[a-z]+\s*=/i);
        assert.doesNotMatch(source, /\sstyle\s*=/i);
    }
    assert.match(game, /id="blokus-board"[^>]*role="grid"/);
    assert.match(game, /aria-live="polite"/);
    assert.match(css, /min-width:\s*480px/);
    assert.match(css, /min-height:\s*44px/);
    assert.match(css, /@media \(max-width: 900px\)/);
    assert.match(css, /grid-template-columns:\s*minmax\(0, 1fr\)/);
    assert.match(board, /scrollIntoView\(\{ block: 'nearest', inline: 'nearest' \}\)/, 'keyboard navigation reveals cells inside the board scroller');
    assert.match(board, /document\.activeElement[\s\S]*pieceElement\.contains/, 'piece rendering preserves keyboard focus');
});
