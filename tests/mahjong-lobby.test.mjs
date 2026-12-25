import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { MahjongApi, MahjongApiError } from '../htdocs/assets/js/mahjong-api.js';
import { MahjongLobby } from '../htdocs/assets/js/mahjong-index.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');
const event = { preventDefault() {} };
const control = (value = '') => ({
    value,
    disabled: false,
    hidden: false,
    href: '',
    className: '',
    textContent: '',
    dataset: {},
    children: [],
    attributes: new Map(),
    setAttribute(name, next) { this.attributes.set(name, next); },
    removeAttribute(name) { this.attributes.delete(name); },
    focus() {},
    select() {},
    replaceChildren(...children) { this.children = children; },
    append(...children) { this.children.push(...children); },
    addEventListener() {},
});

const lobbyFor = (api) => {
    const lobby = Object.create(MahjongLobby.prototype);
    lobby.api = api;
    lobby.busy = { profile: false, create: false, games: false, join: false, rejoin: false };
    lobby.elements = {
        alert: { ...control(), hidden: true },
        profileForm: control(), displayName: control(), currentName: control(), saveProfile: control(), profileMessage: control(),
        createForm: control(), createButton: control(), createMessage: control(),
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
    phase: 'waiting',
    current_seat: null,
    turn_number: 0,
    wall_remaining: 0,
    winner_seat: null,
    termination: null,
    created_at: '2026-12-21T00:00:00Z',
    updated_at: '2026-12-21T00:00:00Z',
    started_at: null,
    finished_at: null,
    players: [
        { seat: 'east', display_name: 'Creator', claimed: true, viewer_controls_seat: true },
        { seat: 'south', display_name: null, claimed: false, viewer_controls_seat: false },
        { seat: 'west', display_name: null, claimed: false, viewer_controls_seat: false },
        { seat: 'north', display_name: null, claimed: false, viewer_controls_seat: false },
    ],
    viewer: { seat: 'east', owns_seat: true, controls_current_turn: false },
    invite_link: { type: 'play', url: `/mahjong/?join=invite-${id}`, token: `invite-${id}`, expires_at: null },
    rejoin_link: { url: `/mahjong/game.php?id=${id}&rejoin=rejoin-${id}`, token: `rejoin-${id}`, game_public_id: id, seat: 'east' },
});

const allText = (element) => [element.textContent, ...(element.children || []).map(allText)].join(' ');

test('MahjongApi implements every mahjong request with credentials and unwrapped data', async () => {
    const previousFetch = globalThis.fetch;
    const requests = [];
    globalThis.fetch = async (url, options = {}) => {
        requests.push({ url: String(url), options });
        const request = requests.length;
        return { ok: true, status: 200, text: async () => JSON.stringify({ data: { request } }) };
    };

    try {
        const api = new MahjongApi();
        const results = await Promise.all([
            api.listGames({ limit: 25, offset: 5 }),
            api.createGame(),
            api.getGame('game/id', { sinceVersion: 7 }),
            api.submitAction('game/id', { type: 'discard', tile: 12 }, 8),
            api.createLink('game/id'),
            api.claimLink('invite-token'),
            api.rejoin('rejoin-token', 'game-1'),
            api.getProfile(),
            api.updateProfile('Tile Player'),
        ]);
        assert.deepEqual(results.map((result) => result.request), Array.from({ length: 9 }, (_, index) => index + 1));
    } finally {
        globalThis.fetch = previousFetch;
    }

    const expected = [
        ['GET', '/api/v1/mahjong/games?limit=25&offset=5', undefined],
        ['POST', '/api/v1/mahjong/games', {}],
        ['GET', '/api/v1/mahjong/games/game%2Fid?since_version=7', undefined],
        ['POST', '/api/v1/mahjong/games/game%2Fid/actions', { type: 'discard', tile: 12, expected_version: 8 }],
        ['POST', '/api/v1/mahjong/games/game%2Fid/links', undefined],
        ['POST', '/api/v1/mahjong/links/claim', { token: 'invite-token' }],
        ['POST', '/api/v1/mahjong/rejoin', { token: 'rejoin-token', game_id: 'game-1' }],
        ['GET', '/api/v1/mahjong/profile', undefined],
        ['PATCH', '/api/v1/mahjong/profile', { display_name: 'Tile Player' }],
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

test('MahjongApi turns HTTP, invalid JSON, and network failures into MahjongApiError', async () => {
    const previousFetch = globalThis.fetch;
    try {
        globalThis.fetch = async () => ({
            ok: false,
            status: 422,
            text: async () => JSON.stringify({ error: 'illegal_discard', message: 'That tile cannot be discarded.', details: { tile: 12 } }),
        });
        await assert.rejects(
            () => new MahjongApi().submitAction('game-1', { type: 'discard', tile: 12 }, 3),
            (error) => {
                assert.ok(error instanceof MahjongApiError);
                assert.equal(error.status, 422);
                assert.equal(error.error, 'illegal_discard');
                assert.equal(error.message, 'That tile cannot be discarded.');
                assert.deepEqual(error.details, { tile: 12 });
                return true;
            },
        );

        globalThis.fetch = async () => ({ ok: true, status: 200, text: async () => '{bad json' });
        await assert.rejects(() => new MahjongApi().getProfile(), (error) => error instanceof MahjongApiError && error.error === 'invalid_json');

        globalThis.fetch = async () => { throw new TypeError('offline'); };
        await assert.rejects(() => new MahjongApi().getProfile(), (error) => error instanceof MahjongApiError && error.error === 'network_error');
    } finally {
        globalThis.fetch = previousFetch;
    }
});

test('MahjongLobby creates once as East and stores full invitation and rejoin URLs', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com' },
        localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    let finish;
    let calls = 0;
    const lobby = lobbyFor({
        createGame: () => {
            calls += 1;
            return new Promise((resolve) => { finish = resolve; });
        },
    });
    try {
        const first = lobby.createGame(event);
        await lobby.createGame(event);
        assert.equal(calls, 1, 'duplicate submissions are ignored while creating');
        finish(game());
        await first;
        assert.equal(lobby.elements.createdInvite.value, 'https://wowiekowie.com/mahjong/?join=invite-game-1');
        assert.equal(lobby.elements.openGame.href, '/mahjong/game.php?id=game-1');
        assert.equal(stored.get('wowie.mahjong.invite.game-1'), 'https://wowiekowie.com/mahjong/?join=invite-game-1');
        assert.equal(stored.get('wowie.mahjong.rejoin.game-1'), 'https://wowiekowie.com/mahjong/game.php?id=game-1&rejoin=rejoin-game-1');
        assert.match(lobby.elements.createMessage.textContent, /you are east/i);
        assert.equal(lobby.elements.createButton.disabled, false);
    } finally {
        globalThis.window = previousWindow;
    }
});

test('MahjongLobby claims ?join once, saves rejoin data, and opens the canonical game page', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    const assigned = [];
    const replaced = [];
    globalThis.window = {
        location: {
            origin: 'https://wowiekowie.com',
            href: 'https://wowiekowie.com/mahjong/?join=invite-token',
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
        assert.equal(stored.get('wowie.mahjong.rejoin.claimed-game'), 'https://wowiekowie.com/mahjong/game.php?id=claimed-game&rejoin=rejoin-claimed-game');
        assert.deepEqual(assigned, ['/mahjong/game.php?id=claimed-game']);
        assert.ok(replaced.every((value) => !value.includes('join=')));
    } finally {
        globalThis.window = previousWindow;
    }
});

test('MahjongLobby validates rejoin links and restores a seat through the API', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    const assigned = [];
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com', assign: (value) => assigned.push(value) },
        localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    const calls = [];
    const lobby = lobbyFor({
        rejoin: async (token, gameId) => {
            calls.push({ token, gameId });
            return game(gameId);
        },
    });
    try {
        assert.throws(() => lobby.parseRejoinLink('https://example.com/mahjong/game.php?id=x&rejoin=y'), /from this site/i);
        assert.throws(() => lobby.parseRejoinLink('https://wowiekowie.com/backgammon/game.php?id=x&rejoin=y'), /mahjong rejoin link/i);
        lobby.elements.rejoinUrl.value = 'https://wowiekowie.com/mahjong/game.php?id=game-2&rejoin=seat-token';
        await lobby.rejoinGame(event);
        assert.deepEqual(calls, [{ token: 'seat-token', gameId: 'game-2' }]);
        assert.equal(stored.get('wowie.mahjong.rejoin.game-2'), 'https://wowiekowie.com/mahjong/game.php?id=game-2&rejoin=rejoin-game-2');
        assert.deepEqual(assigned, ['https://wowiekowie.com/mahjong/game.php?id=game-2&rejoin=rejoin-game-2']);
    } finally {
        globalThis.window = previousWindow;
    }
});

test('MahjongLobby saves the guest profile and renders game seat counts without HTML strings', async () => {
    const previousDocument = globalThis.document;
    const previousWindow = globalThis.window;
    globalThis.document = { createElement: () => control() };
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com' },
        localStorage: { getItem: () => null, setItem() {} },
    };
    const lobby = lobbyFor({ updateProfile: async (displayName) => ({ display_name: displayName }) });
    lobby.elements.displayName.value = 'Four Winds';
    try {
        await lobby.saveProfile(event);
        assert.equal(lobby.elements.currentName.textContent, 'Four Winds');
        assert.match(lobby.elements.profileMessage.textContent, /saved/i);
        lobby.renderGames([game()]);
        assert.match(allText(lobby.elements.games), /1 of 4 seats claimed/);
        assert.match(allText(lobby.elements.games), /East seat/);
    } finally {
        globalThis.document = previousDocument;
        globalThis.window = previousWindow;
    }
});

test('mahjong lobby page and shared styles follow the accessible external-asset contract', async () => {
    const [page, api, lobby, css] = await Promise.all([
        read('htdocs/mahjong/index.php'),
        read('htdocs/assets/js/mahjong-api.js'),
        read('htdocs/assets/js/mahjong-index.js'),
        read('htdocs/assets/css/mahjong.css'),
    ]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/mahjong.css'];"));
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    assert.match(page, /<main class="mahjong-page" data-mahjong-lobby>/);
    assert.match(page, /East seat/i);
    assert.match(page, /draw a tile and discard one/i);
    assert.match(page, /four sets and a pair/i);
    assert.match(page, /type="module" src="\/assets\/js\/mahjong-index\.js\?v=/);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(lobby, /\.innerHTML\s*=/);
    assert.match(api, /export class MahjongApiError extends Error/);
    assert.match(api, /export class MahjongApi/);
    assert.match(lobby, /export class MahjongLobby/);
    assert.match(lobby, /DOMContentLoaded/);
    assert.match(css, /--mahjong-[a-z-]+:/);
    assert.match(css, /max-width:\s*80rem/);
    assert.match(css, /min-height:\s*44px/);
    assert.match(css, /overflow-wrap:\s*anywhere/);
    assert.match(css, /:focus-visible/);
    assert.match(css, /@media \(max-width: 900px\)/);
    assert.match(css, /@media \(max-width: 560px\)/);
});
