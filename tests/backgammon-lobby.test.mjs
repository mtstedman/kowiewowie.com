import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { BackgammonApi, BackgammonApiError } from '../htdocs/assets/js/backgammon-api.js';
import { BackgammonLobby } from '../htdocs/assets/js/backgammon-index.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');
const event = { preventDefault() {} };
const control = (value = '') => ({
    value,
    disabled: false,
    hidden: false,
    href: '',
    textContent: '',
    dataset: {},
    attributes: new Map(),
    setAttribute(name, next) { this.attributes.set(name, next); },
    removeAttribute(name) { this.attributes.delete(name); },
    focus() {},
    select() {},
    replaceChildren() {},
    append() {},
    addEventListener() {},
});

const lobbyFor = (api) => {
    const lobby = Object.create(BackgammonLobby.prototype);
    lobby.api = api;
    lobby.busy = { profile: false, create: false, games: false, join: false, rejoin: false };
    lobby.elements = {
        alert: { ...control(), hidden: true },
        profileForm: control(), displayName: control(), currentName: control(), saveProfile: control(), profileMessage: control(),
        createForm: control(), creatorColor: control('black'), createButton: control(), createMessage: control(),
        createdLinks: control(), createdInvite: control(), copyInvite: control(), openGame: control(), games: control(),
        rejoinForm: control(), rejoinUrl: control(), rejoinButton: control(), rejoinMessage: control(),
    };
    lobby.refreshGames = async () => {};
    lobby.loadProfile = async () => {};
    return lobby;
};

const game = (id = 'game-1') => ({
    id,
    status: 'waiting',
    state_version: 0,
    side_to_move: null,
    phase: null,
    turn_number: 0,
    opening_roll: null,
    pip_counts: { white: 167, black: 167 },
    winner_color: null,
    termination: null,
    win_type: null,
    created_at: '2026-12-21T00:00:00Z',
    updated_at: '2026-12-21T00:00:00Z',
    finished_at: null,
    players: [{ color: 'black', display_name: 'Player', claimed: true, viewer_controls_seat: true }],
    viewer: { seat_color: 'black', owns_seat: true, controls_current_turn: false },
    can_undo: false,
    can_end_turn: false,
    board: {},
    turn: null,
    last_turn: null,
    legal_steps: [],
    turns: [],
    invite_link: { url: `/backgammon/?join=invite-${id}` },
    rejoin_link: { url: `/backgammon/game.php?id=${id}&rejoin=rejoin-${id}` },
});

test('BackgammonApi implements every bg-client request with credentials', async () => {
    const previousFetch = globalThis.fetch;
    const requests = [];
    globalThis.fetch = async (url, options = {}) => {
        requests.push({ url: String(url), options });
        const request = requests.length;
        return { ok: true, status: 200, text: async () => JSON.stringify({ data: { request } }) };
    };

    try {
        const api = new BackgammonApi();
        const results = await Promise.all([
            api.listGames({ limit: 25, offset: 5 }),
            api.createGame('white'),
            api.getGame('game/id', { sinceVersion: 7 }),
            api.act('game/id', { type: 'move', from: 13, to: 8, die: 5 }, 8),
            api.createLink('game/id'),
            api.claimLink('invite-token'),
            api.rejoin('rejoin-token', 'game-1'),
            api.getProfile(),
            api.updateProfile('Board Player'),
        ]);
        assert.deepEqual(results.map((result) => result.request), Array.from({ length: 9 }, (_, index) => index + 1));
    } finally {
        globalThis.fetch = previousFetch;
    }

    const expected = [
        ['GET', '/api/v1/backgammon/games?limit=25&offset=5', undefined],
        ['POST', '/api/v1/backgammon/games', { creator_color: 'white' }],
        ['GET', '/api/v1/backgammon/games/game%2Fid?since_version=7', undefined],
        ['POST', '/api/v1/backgammon/games/game%2Fid/actions', { type: 'move', from: 13, to: 8, die: 5, expected_version: 8 }],
        ['POST', '/api/v1/backgammon/games/game%2Fid/links', undefined],
        ['POST', '/api/v1/backgammon/links/claim', { token: 'invite-token' }],
        ['POST', '/api/v1/backgammon/rejoin', { token: 'rejoin-token', game_id: 'game-1' }],
        ['GET', '/api/v1/backgammon/profile', undefined],
        ['PATCH', '/api/v1/backgammon/profile', { display_name: 'Board Player' }],
    ];
    requests.forEach(({ url, options }, index) => {
        const [method, expectedUrl, body] = expected[index];
        assert.equal(url, expectedUrl);
        assert.equal(options.method, method);
        assert.equal(options.credentials, 'include');
        assert.equal(options.headers.Accept, 'application/json');
        assert.deepEqual(options.body === undefined ? undefined : JSON.parse(options.body), body);
    });
});

test('BackgammonApi turns HTTP, invalid JSON, and network failures into BackgammonApiError', async () => {
    const previousFetch = globalThis.fetch;
    try {
        globalThis.fetch = async () => ({
            ok: false,
            status: 422,
            text: async () => JSON.stringify({ error: 'illegal_move', message: 'That checker cannot move.', details: { rule: 'bar_first' } }),
        });
        await assert.rejects(
            () => new BackgammonApi().act('game-1', { type: 'move', from: 6, to: 5, die: 1 }, 3),
            (error) => {
                assert.ok(error instanceof BackgammonApiError);
                assert.equal(error.status, 422);
                assert.equal(error.error, 'illegal_move');
                assert.equal(error.message, 'That checker cannot move.');
                assert.deepEqual(error.details, { rule: 'bar_first' });
                return true;
            },
        );

        globalThis.fetch = async () => ({ ok: true, status: 200, text: async () => '{bad json' });
        await assert.rejects(() => new BackgammonApi().getProfile(), (error) => error instanceof BackgammonApiError && error.error === 'invalid_json');

        globalThis.fetch = async () => { throw new TypeError('offline'); };
        await assert.rejects(() => new BackgammonApi().getProfile(), (error) => error instanceof BackgammonApiError && error.error === 'network_error');
    } finally {
        globalThis.fetch = previousFetch;
    }
});

test('BackgammonLobby creates once, sends the chosen color, and stores full invitation and rejoin URLs', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com' },
        localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    let finish;
    const colors = [];
    const lobby = lobbyFor({
        createGame: (color) => {
            colors.push(color);
            return new Promise((resolve) => { finish = resolve; });
        },
    });
    try {
        const first = lobby.createGame(event);
        await lobby.createGame(event);
        assert.deepEqual(colors, ['black'], 'duplicate submissions are ignored while creating');
        finish(game());
        await first;
        assert.equal(lobby.elements.createdInvite.value, 'https://wowiekowie.com/backgammon/?join=invite-game-1');
        assert.equal(lobby.elements.openGame.href, '/backgammon/game.php?id=game-1');
        assert.equal(stored.get('wowie.backgammon.invite.game-1'), 'https://wowiekowie.com/backgammon/?join=invite-game-1');
        assert.equal(stored.get('wowie.backgammon.rejoin.game-1'), 'https://wowiekowie.com/backgammon/game.php?id=game-1&rejoin=rejoin-game-1');
        assert.equal(lobby.elements.createButton.disabled, false);
    } finally {
        globalThis.window = previousWindow;
    }
});

test('BackgammonLobby exposes create network failures as an alert and re-enables the form', async () => {
    const lobby = lobbyFor({
        createGame: async () => { throw new BackgammonApiError({ error: 'network_error', message: 'offline' }); },
    });
    await lobby.createGame(event);
    assert.equal(lobby.elements.alert.hidden, false);
    assert.equal(lobby.elements.alert.dataset.tone, 'error');
    assert.match(lobby.elements.alert.textContent, /could not be reached/i);
    assert.equal(lobby.elements.createButton.disabled, false);
    assert.equal(lobby.busy.create, false);
    assert.equal(lobby.elements.createForm.attributes.has('aria-busy'), false);
});

test('BackgammonLobby claims a join token once, stores the rejoin URL, and opens the canonical game page', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    const assigned = [];
    const replaced = [];
    globalThis.window = {
        location: {
            origin: 'https://wowiekowie.com',
            href: 'https://wowiekowie.com/backgammon/?join=invite-token',
            search: '?join=invite-token',
            assign: (value) => assigned.push(value),
        },
        history: { replaceState: (_state, _title, value) => replaced.push(value) },
        localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    let finish;
    let calls = 0;
    const lobby = lobbyFor({
        claimLink: () => {
            calls += 1;
            return new Promise((resolve) => { finish = resolve; });
        },
    });
    try {
        const first = lobby.claimJoinToken();
        assert.equal(await lobby.claimJoinToken(), false);
        assert.equal(calls, 1);
        finish(game('claimed-game'));
        assert.equal(await first, true);
        assert.equal(stored.get('wowie.backgammon.rejoin.claimed-game'), 'https://wowiekowie.com/backgammon/game.php?id=claimed-game&rejoin=rejoin-claimed-game');
        assert.deepEqual(assigned, ['/backgammon/game.php?id=claimed-game']);
        assert.ok(replaced.every((value) => !value.includes('join=')));
    } finally {
        globalThis.window = previousWindow;
    }
});

test('background profile and game loads preserve a failed invitation alert', async () => {
    const previousWindow = globalThis.window;
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com', href: 'https://wowiekowie.com/backgammon/?join=expired', search: '?join=expired' },
        history: { replaceState() {} },
        localStorage: { getItem: () => null, setItem() {} },
    };
    const api = {
        claimLink: async () => { throw new BackgammonApiError({ error: 'link_expired', message: 'expired' }); },
        getProfile: async () => { throw new BackgammonApiError({ error: 'network_error', message: 'offline' }); },
        listGames: async () => [],
    };
    const lobby = lobbyFor(api);
    lobby.loadProfile = BackgammonLobby.prototype.loadProfile.bind(lobby);
    lobby.refreshGames = BackgammonLobby.prototype.refreshGames.bind(lobby);
    lobby.renderGames = () => {};
    try {
        assert.equal(await lobby.claimJoinToken(), false);
        await Promise.all([lobby.loadProfile(), lobby.refreshGames()]);
        assert.equal(lobby.elements.alert.hidden, false);
        assert.match(lobby.elements.alert.textContent, /expired/i);
    } finally {
        globalThis.window = previousWindow;
    }
});

test('BackgammonLobby shows actionable invitation errors and remains usable', async () => {
    const previousWindow = globalThis.window;
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com', href: 'https://wowiekowie.com/backgammon/?join=expired', search: '?join=expired' },
        history: { replaceState() {} },
        localStorage: { getItem: () => null, setItem() {} },
    };
    try {
        for (const [code, pattern] of [
            ['link_not_found', /invalid/i],
            ['link_expired', /expired/i],
            ['link_already_claimed', /already been used/i],
            ['network_error', /could not be reached/i],
        ]) {
            const lobby = lobbyFor({ claimLink: async () => { throw new BackgammonApiError({ error: code, message: 'server text' }); } });
            assert.equal(await lobby.claimJoinToken(), false);
            assert.equal(lobby.elements.alert.hidden, false);
            assert.equal(lobby.elements.alert.dataset.tone, 'error');
            assert.match(lobby.elements.alert.textContent, pattern);
            assert.equal(lobby.busy.join, false);
            assert.equal(lobby.elements.createButton.disabled, false);
        }
    } finally {
        globalThis.window = previousWindow;
    }
});

test('backgammon lobby page and shared styles follow the accessible external-asset contract', async () => {
    const [page, api, lobby, css] = await Promise.all([
        read('htdocs/backgammon/index.php'),
        read('htdocs/assets/js/backgammon-api.js'),
        read('htdocs/assets/js/backgammon-index.js'),
        read('htdocs/assets/css/backgammon.css'),
    ]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/backgammon.css'];"));
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    assert.match(page, /<main class="backgammon-page" data-backgammon-lobby>/);
    for (const color of ['white', 'black', 'random']) assert.match(page, new RegExp(`value="${color}"`));
    assert.match(page, /type="module" src="\/assets\/js\/backgammon-index\.js\?v=/);
    assert.match(page, /direction/i);
    assert.match(page, /hits it and sends it to the bar/i);
    assert.match(page, /bear them off/i);
    assert.match(page, /gammon/i);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(lobby, /\.innerHTML\s*=/);
    assert.match(api, /export class BackgammonApiError extends Error/);
    assert.match(api, /export class BackgammonApi/);
    assert.match(lobby, /export class BackgammonLobby/);
    assert.match(css, /max-width:\s*80rem/);
    assert.match(css, /min-height:\s*44px/);
    assert.match(css, /overflow-wrap:\s*anywhere/);
    assert.match(css, /:focus-visible/);
    assert.match(css, /@media \(max-width: 900px\)/);
    assert.match(css, /@media \(max-width: 560px\)/);
});
