import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { HearthmereApi, HearthmereApiError, loadLinks, parseHearthmereLink, rejoinUrl, saveLinks } from '../htdocs/assets/js/hearthmere-api.js';
import { HearthmereLobby } from '../htdocs/assets/js/hearthmere-index.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');
const event = { preventDefault() {} };
const control = (value = '') => ({ value, disabled: false, hidden: false, href: '', textContent: '', dataset: {}, attributes: new Map(), setAttribute(name, next) { this.attributes.set(name, next); }, removeAttribute(name) { this.attributes.delete(name); }, focus() {}, select() {} });
const bundle = (id = 'mere-1', token = 'rejoin-new') => ({ game: { id, status: 'waiting', version: 0, max_players: 4, host_seat: 0, viewer_seat: 0, seats: [{ seat: 0, display_name: 'Mara' }], view: null }, play_url: `/hearthmere/game.php?game=${id}&invite=invite-token`, rejoin_token: token });
const lobbyFor = (api) => {
    const lobby = Object.create(HearthmereLobby.prototype);
    lobby.api = api;
    lobby.busy = { profile: false, create: false, claim: false, recovery: false, games: false };
    lobby.elements = {
        createButton: control(), createForm: control(), maxPlayers: control('4'), createdLinks: control(), createdInvite: control(), openGame: control(), createMessage: control(),
        claimInvite: control(), inviteForm: control(), inviteValue: control(), inviteMessage: control(), recoverSeat: control(), recoveryForm: control(), recoveryValue: control(), recoveryMessage: control(),
        saveProfile: control(), profileForm: control(), displayName: control(), currentName: control(), profileMessage: control(),
    };
    lobby.refreshGames = async () => {};
    return lobby;
};

test('HearthmereApi implements the shared request contract and unwraps data', async () => {
    const previousFetch = globalThis.fetch;
    const requests = [];
    globalThis.fetch = async (url, options = {}) => { requests.push({ url: String(url), options }); const request = requests.length; return { ok: true, status: 200, text: async () => JSON.stringify({ data: request }) }; };
    try {
        const api = new HearthmereApi();
        assert.deepEqual(await Promise.all([api.listGames(), api.createGame(3), api.profile(), api.saveProfile('Mara'), api.claimLink('invite'), api.rejoin('recover'), api.createLink('mere/1'), api.game('mere/1', 8), api.action('mere/1', { type: 'roll', expected_version: 8 })]), [1, 2, 3, 4, 5, 6, 7, 8, 9]);
    } finally { globalThis.fetch = previousFetch; }
    const expected = [
        ['GET', '/api/v1/hearthmere/games', undefined], ['POST', '/api/v1/hearthmere/games', { max_players: 3 }], ['GET', '/api/v1/hearthmere/profile', undefined],
        ['PATCH', '/api/v1/hearthmere/profile', { display_name: 'Mara' }], ['POST', '/api/v1/hearthmere/links/claim', { token: 'invite' }],
        ['POST', '/api/v1/hearthmere/rejoin', { token: 'recover' }], ['POST', '/api/v1/hearthmere/games/mere%2F1/links', undefined],
        ['GET', '/api/v1/hearthmere/games/mere%2F1?since_version=8', undefined], ['POST', '/api/v1/hearthmere/games/mere%2F1/actions', { type: 'roll', expected_version: 8 }],
    ];
    requests.forEach(({ url, options }, index) => { assert.equal(url, expected[index][1]); assert.equal(options.method, expected[index][0]); assert.equal(options.credentials, 'include'); assert.deepEqual(options.body === undefined ? undefined : JSON.parse(options.body), expected[index][2]); });
});

test('HearthmereApi exposes envelope errors', async () => {
    const previousFetch = globalThis.fetch;
    globalThis.fetch = async () => ({ ok: false, status: 409, text: async () => JSON.stringify({ error: { code: 'state_conflict', message: 'The shore changed.', details: { current_version: 4 } } }) });
    try {
        await assert.rejects(() => new HearthmereApi().action('mere-1', { type: 'roll' }), (error) => error instanceof HearthmereApiError && error.status === 409 && error.code === 'state_conflict' && error.details.current_version === 4);
    } finally { globalThis.fetch = previousFetch; }
});

test('link helpers require exact same-origin game links and storage failures are harmless', () => {
    const previousWindow = globalThis.window;
    const values = new Map();
    globalThis.window = { location: { origin: 'https://wowiekowie.com' }, localStorage: { getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, value) } };
    try {
        assert.deepEqual(parseHearthmereLink('/hearthmere/game.php?game=one&invite=secret'), { gameId: 'one', invite: 'secret', rejoin: null });
        assert.deepEqual(parseHearthmereLink('https://wowiekowie.com/hearthmere/game.php?game=two&rejoin=again'), { gameId: 'two', invite: null, rejoin: 'again' });
        assert.equal(parseHearthmereLink('https://attacker.example/hearthmere/game.php?game=x&invite=secret'), null);
        assert.equal(parseHearthmereLink('/other.php?game=x&invite=secret'), null);
        assert.equal(parseHearthmereLink('raw-token'), null);
        assert.equal(rejoinUrl('mere/id', 'secret value'), '/hearthmere/game.php?game=mere%2Fid&rejoin=secret%20value');
        saveLinks('one', bundle('one'));
        assert.deepEqual(loadLinks('one'), { play_url: '/hearthmere/game.php?game=one&invite=invite-token', rejoin_token: 'rejoin-new' });
        Object.defineProperty(globalThis.window, 'localStorage', { configurable: true, get() { throw new Error('denied'); } });
        assert.doesNotThrow(() => saveLinks('two', bundle('two')));
        assert.deepEqual(loadLinks('two'), {});
    } finally { globalThis.window = previousWindow; }
});

test('HearthmereLobby creates once, stores recovery, and renders the invitation as a value', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    globalThis.window = { location: { origin: 'https://wowiekowie.com' }, localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) } };
    let finish;
    let calls = 0;
    const lobby = lobbyFor({ createGame: (maximum) => { calls += 1; assert.equal(maximum, 4); return new Promise((resolve) => { finish = resolve; }); } });
    try {
        const first = lobby.createGame(event);
        await lobby.createGame(event);
        assert.equal(calls, 1);
        finish(bundle());
        await first;
        assert.equal(lobby.elements.createdInvite.value, 'https://wowiekowie.com/hearthmere/game.php?game=mere-1&invite=invite-token');
        assert.equal(lobby.elements.openGame.href, '/hearthmere/game.php?game=mere-1');
        assert.equal(loadLinks('mere-1').rejoin_token, 'rejoin-new');
    } finally { globalThis.window = previousWindow; }
});

test('HearthmereLobby claims and recovers only parsed links, stores rotated tokens, and scrubs navigation secrets', async () => {
    const previousWindow = globalThis.window;
    const stored = new Map();
    const assigned = [];
    const replaced = [];
    globalThis.window = { location: { origin: 'https://wowiekowie.com', href: 'https://wowiekowie.com/hearthmere/?invite=old&rejoin=old', assign: (value) => assigned.push(value) }, history: { replaceState: (_a, _b, value) => replaced.push(value) }, localStorage: { getItem: (key) => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value) } };
    const calls = [];
    const api = { claimLink: async (token) => { calls.push(['claim', token]); return bundle('claimed', 'claim-rejoin'); }, rejoin: async (token) => { calls.push(['rejoin', token]); return bundle('recovered', 'rotated'); } };
    try {
        const claim = lobbyFor(api); claim.elements.inviteValue.value = '/hearthmere/game.php?game=claimed&invite=invite-token'; await claim.claimInvite(event);
        const recovery = lobbyFor(api); recovery.elements.recoveryValue.value = '/hearthmere/game.php?game=recovered&rejoin=old-token'; await recovery.recoverSeat(event);
        assert.deepEqual(calls, [['claim', 'invite-token'], ['rejoin', 'old-token']]);
        assert.equal(loadLinks('recovered').rejoin_token, 'rotated');
        assert.deepEqual(assigned, ['/hearthmere/game.php?game=claimed', '/hearthmere/game.php?game=recovered']);
        assert.ok(replaced.every((value) => !value.includes('invite=') && !value.includes('rejoin=')));
    } finally { globalThis.window = previousWindow; }
});

test('Hearthmere lobby page and stylesheet meet the accessible external-asset contract', async () => {
    const [page, api, lobby, css] = await Promise.all([read('htdocs/hearthmere/index.php'), read('htdocs/assets/js/hearthmere-api.js'), read('htdocs/assets/js/hearthmere-index.js'), read('htdocs/assets/css/hearthmere.css')]);
    assert.match(page, /<main class="hearthmere-page" data-hearthmere-lobby>/);
    for (const seats of ['2', '3', '4']) assert.match(page, new RegExp(`value="${seats}"`));
    assert.match(page, /type="module" src="\/assets\/js\/hearthmere-index\.js\?v=/);
    assert.match(page, /id="hearthmere-invite-value" type="text" inputmode="url"/);
    assert.match(page, /id="hearthmere-recovery-value" type="text" inputmode="url"/);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(lobby, /\.innerHTML\s*=/);
    assert.match(api, /export class HearthmereApiError extends Error/);
    assert.match(api, /export class HearthmereApi/);
    assert.match(lobby, /export class HearthmereLobby/);
    assert.match(css, /--hearthmere-seat-0/);
    assert.match(css, /min-height:\s*44px/);
    assert.match(css, /overflow-x:\s*clip/);
    const selectors = css.split('{').slice(0, -1).map((part) => part.slice(part.lastIndexOf('}') + 1).trim()).filter((part) => part && !part.startsWith('@'));
    assert.ok(selectors.every((selector) => selector.split(',').every((item) => item.trim().startsWith('.hearthmere-page'))));
});
