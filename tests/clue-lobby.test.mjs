import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import {
    ClueApi,
    ClueApiError,
    gameHref,
    loadClueLinks,
    parseClueLink,
    rejoinHref,
    saveClueLinks,
} from '../htdocs/assets/js/clue-api.js';
import { ClueLobby } from '../htdocs/assets/js/clue-index.js';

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
});

const bundle = (id = 'game-1', token = 'rejoin-new') => ({
    game: {
        id,
        status: 'waiting',
        max_players: 4,
        state_version: 0,
        host_seat: 1,
        players: [{ seat_number: 1, suspect: 'scarlett', display_name: 'Detective' }],
        viewer: { seat_number: 1, owns_seat: true, is_host: true },
        winner_seat: null,
        termination: null,
        state: null,
    },
    play_url: `/clue/game.php?game=${id}&invite=invite-token`,
    spectate_url: `/clue/game.php?game=${id}`,
    rejoin_token: token,
});

const lobbyFor = (api) => {
    const lobby = Object.create(ClueLobby.prototype);
    lobby.api = api;
    lobby.busy = { profile: false, create: false, claim: false, recovery: false, games: false };
    lobby.elements = {
        createButton: control(), createForm: control(), maxPlayers: control('4'), creatorSuspect: control('scarlett'),
        createdLinks: control(), createdInvite: control(), openGame: control(), createMessage: control(),
        claimInvite: control(), inviteForm: control(), inviteValue: control('invite-token'), inviteSuspect: control('plum'), inviteMessage: control(),
        recoverSeat: control(), recoveryForm: control(), recoveryValue: control('rejoin-token'), recoveryMessage: control(),
        saveProfile: control(), profileForm: control(), displayName: control(), currentName: control(), profileMessage: control(),
    };
    lobby.refreshGames = async () => {};
    return lobby;
};

test('ClueApi implements and unwraps the complete clue-http client contract', async () => {
    const previousFetch = globalThis.fetch;
    const requests = [];
    globalThis.fetch = async (url, options = {}) => {
        requests.push({ url: String(url), options });
        const request = requests.length;
        return { ok: true, status: 200, text: async () => JSON.stringify({ data: { request } }) };
    };

    try {
        const api = new ClueApi();
        const results = await Promise.all([
            api.definition(),
            api.profile(),
            api.updateProfile('Professor'),
            api.listGames(),
            api.createGame({ max_players: 6, suspect: 'plum' }),
            api.game('case/id', 7),
            api.claimLink('invite-token', 'green'),
            api.rejoin('rejoin-token', 'game-1'),
            api.rejoin('token-only'),
            api.createLink('game-1', { expires_in_seconds: 900 }),
            api.action('game-1', { type: 'roll', expected_version: 8 }),
        ]);
        assert.deepEqual(results.map((result) => result.request), Array.from({ length: 11 }, (_, index) => index + 1));
    } finally {
        globalThis.fetch = previousFetch;
    }

    const expected = [
        ['GET', '/api/v1/clue/definition', undefined],
        ['GET', '/api/v1/clue/profile', undefined],
        ['PATCH', '/api/v1/clue/profile', { display_name: 'Professor' }],
        ['GET', '/api/v1/clue/games', undefined],
        ['POST', '/api/v1/clue/games', { max_players: 6, suspect: 'plum' }],
        ['GET', '/api/v1/clue/games/case%2Fid?since_version=7', undefined],
        ['POST', '/api/v1/clue/links/claim', { token: 'invite-token', suspect: 'green' }],
        ['POST', '/api/v1/clue/rejoin', { token: 'rejoin-token', game_id: 'game-1' }],
        ['POST', '/api/v1/clue/rejoin', { token: 'token-only' }],
        ['POST', '/api/v1/clue/games/game-1/links', { expires_in_seconds: 900 }],
        ['POST', '/api/v1/clue/games/game-1/actions', { type: 'roll', expected_version: 8 }],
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

test('ClueApi exposes structured errors', async () => {
    const previousFetch = globalThis.fetch;
    globalThis.fetch = async () => ({
        ok: false,
        status: 409,
        text: async () => JSON.stringify({ error: 'state_conflict', message: 'The case changed.', details: { current_version: 4 } }),
    });
    try {
        await assert.rejects(
            () => new ClueApi().action('game-1', { type: 'roll', expected_version: 3 }),
            (error) => {
                assert.ok(error instanceof ClueApiError);
                assert.equal(error.status, 409);
                assert.equal(error.code, 'state_conflict');
                assert.equal(error.message, 'The case changed.');
                assert.deepEqual(error.details, { current_version: 4 });
                return true;
            },
        );
    } finally {
        globalThis.fetch = previousFetch;
    }
});

test('link helpers accept exact same-origin links, reject unsafe links, and tolerate unavailable storage', () => {
    const previousWindow = globalThis.window;
    const values = new Map();
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com' },
        localStorage: {
            getItem: (key) => values.get(key) ?? null,
            setItem: (key, value) => values.set(key, value),
        },
    };
    try {
        assert.equal(gameHref('case/id'), '/clue/game.php?game=case%2Fid');
        assert.equal(rejoinHref('case/id', 'secret value'), '/clue/game.php?game=case%2Fid&rejoin=secret%20value');
        assert.deepEqual(parseClueLink('raw-token', 'invite'), { token: 'raw-token', gameId: null });
        assert.deepEqual(
            parseClueLink('https://wowiekowie.com/clue/game.php?game=game-1&invite=invite-token', 'invite'),
            { token: 'invite-token', gameId: 'game-1' },
        );
        assert.deepEqual(
            parseClueLink('/clue/game.php?game=game-2&rejoin=rejoin-token', 'rejoin'),
            { token: 'rejoin-token', gameId: 'game-2' },
        );
        assert.throws(() => parseClueLink('https://attacker.example/clue/game.php?game=x&invite=stolen', 'invite'), /this site/i);
        assert.throws(() => parseClueLink('/other.php?game=x&invite=stolen', 'invite'), /Clue game link/i);

        saveClueLinks('game-1', bundle());
        assert.deepEqual(loadClueLinks('game-1'), {
            play_url: '/clue/game.php?game=game-1&invite=invite-token',
            spectate_url: '/clue/game.php?game=game-1',
            rejoin_token: 'rejoin-new',
        });
        saveClueLinks('game-1', { rejoin_token: 'rotated' });
        assert.equal(loadClueLinks('game-1').rejoin_token, 'rotated');

        Object.defineProperty(globalThis.window, 'localStorage', { configurable: true, get() { throw new Error('denied'); } });
        assert.doesNotThrow(() => saveClueLinks('game-2', bundle('game-2')));
        assert.deepEqual(loadClueLinks('game-2'), {});
    } finally {
        globalThis.window = previousWindow;
    }
});

test('ClueLobby creates once, stores credentials, and exposes the invitation safely', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    globalThis.window = {
        location: { origin: 'https://wowiekowie.com' },
        localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    let finish;
    let calls = 0;
    const api = { createGame: () => { calls += 1; return new Promise((resolve) => { finish = resolve; }); } };
    const lobby = lobbyFor(api);
    try {
        const first = lobby.createGame(event);
        await lobby.createGame(event);
        assert.equal(calls, 1, 'duplicate create submissions are ignored while busy');
        finish(bundle());
        await first;
        assert.equal(lobby.elements.createdInvite.value, 'https://wowiekowie.com/clue/game.php?game=game-1&invite=invite-token');
        assert.equal(lobby.elements.openGame.href, '/clue/game.php?game=game-1');
        assert.equal(lobby.elements.createMessage.dataset.tone, 'success');
        assert.equal(loadClueLinks('game-1').rejoin_token, 'rejoin-new');
    } finally {
        globalThis.window = previousWindow;
    }
});

test('ClueLobby claim and recovery flows store replacement credentials, scrub secrets, and navigate canonically', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    const replaced = [];
    const assigned = [];
    globalThis.window = {
        location: {
            origin: 'https://wowiekowie.com',
            href: 'https://wowiekowie.com/clue/?game=game-1&invite=secret&rejoin=old',
            assign: (value) => assigned.push(value),
        },
        history: { replaceState: (_state, _title, value) => replaced.push(value) },
        localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) },
    };
    const calls = [];
    const api = {
        claimLink: async (token, suspect) => { calls.push(['claim', token, suspect]); return bundle('claimed', 'claim-rejoin'); },
        rejoin: async (token, gameId) => { calls.push(['rejoin', token, gameId]); return bundle('recovered', 'rotated-rejoin'); },
    };
    try {
        const claimLobby = lobbyFor(api);
        claimLobby.elements.inviteValue.value = '/clue/game.php?game=claimed&invite=invite-token';
        await claimLobby.claimInvite(event);
        assert.deepEqual(calls[0], ['claim', 'invite-token', 'plum']);
        assert.equal(loadClueLinks('claimed').rejoin_token, 'claim-rejoin');
        assert.equal(assigned[0], '/clue/game.php?game=claimed');

        const recoveryLobby = lobbyFor(api);
        recoveryLobby.elements.recoveryValue.value = '/clue/game.php?game=recovered&rejoin=old-token';
        await recoveryLobby.recoverSeat(event);
        assert.deepEqual(calls[1], ['rejoin', 'old-token', 'recovered']);
        assert.equal(loadClueLinks('recovered').rejoin_token, 'rotated-rejoin');
        assert.equal(assigned[1], '/clue/game.php?game=recovered');
        assert.ok(replaced.every((value) => !value.includes('invite=') && !value.includes('rejoin=')));
    } finally {
        globalThis.window = previousWindow;
    }
});

test('ClueLobby returns actionable claim errors and re-enables the form', async () => {
    const lobby = lobbyFor({
        claimLink: async () => { throw new ClueApiError({ status: 409, code: 'suspect_unavailable', message: 'taken' }); },
    });
    await lobby.claimInvite(event);
    assert.equal(lobby.elements.inviteMessage.dataset.tone, 'error');
    assert.match(lobby.elements.inviteMessage.textContent, /already taken/i);
    assert.equal(lobby.elements.claimInvite.disabled, false);
    assert.equal(lobby.busy.claim, false);
});

test('Clue lobby page and shared styling follow the accessible external-asset contract', async () => {
    const [page, api, lobby, css] = await Promise.all([
        read('htdocs/clue/index.php'),
        read('htdocs/assets/js/clue-api.js'),
        read('htdocs/assets/js/clue-index.js'),
        read('htdocs/assets/css/clue.css'),
    ]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/clue.css'];"));
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    assert.match(page, /<main class="clue-page" data-clue-lobby>/);
    assert.match(page, /value="3"/);
    assert.match(page, /value="6"/);
    for (const suspect of ['scarlett', 'mustard', 'white', 'green', 'peacock', 'plum']) assert.match(page, new RegExp(`value="${suspect}"`));
    assert.match(page, /type="module" src="\/assets\/js\/clue-index\.js\?v=/);
    assert.match(page, /<textarea id="clue-created-invite"[^>]*readonly><\/textarea>/);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(lobby, /\.innerHTML\s*=/);
    assert.match(api, /export class ClueApiError extends Error/);
    assert.match(api, /export class ClueApi/);
    assert.match(lobby, /export class ClueLobby/);
    assert.match(css, /max-width:\s*72rem/);
    assert.match(css, /min-height:\s*44px/);
    assert.match(css, /overflow-wrap:\s*anywhere/);
    assert.match(css, /:focus-visible/);
    assert.match(css, /@media \(max-width: 900px\)/);
    assert.match(css, /@media \(max-width: 560px\)/);
});
