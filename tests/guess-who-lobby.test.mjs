import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { GuessWhoApi, GuessWhoApiError } from '../htdocs/assets/js/guess-who-api.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');

test('GuessWhoApi sends every frontend contract request and unwraps data', async () => {
    const previousFetch = globalThis.fetch;
    const requests = [];
    globalThis.fetch = async (url, options = {}) => {
        requests.push({ url: String(url), options });
        const requestNumber = requests.length;
        return {
            ok: true,
            status: 200,
            text: async () => JSON.stringify({ data: { request: requestNumber } }),
        };
    };

    try {
        const api = new GuessWhoApi();
        const results = await Promise.all([
            api.listGames(),
            api.createGame({ creatorColor: 'blue' }),
            api.getGame('game/id', 9),
            api.askQuestion('game-1', 'hair-red', 10),
            api.guessCharacter('game-1', 'alex', 11),
            api.resign('game-1'),
            api.createLink('game-1', 'spectate'),
            api.claimLink('invite-token'),
            api.rejoin('rejoin-token', 'game-1'),
            api.rejoin('rejoin-only'),
            api.getProfile(),
            api.updateProfile('Mystery Player'),
        ]);
        assert.deepEqual(results.map((result) => result.request), Array.from({ length: 12 }, (_, index) => index + 1));
    } finally {
        globalThis.fetch = previousFetch;
    }

    const expected = [
        ['GET', '/api/v1/guess-who/games?limit=50&offset=0', undefined],
        ['POST', '/api/v1/guess-who/games', { creator_color: 'blue' }],
        ['GET', '/api/v1/guess-who/games/game%2Fid?since_version=9', undefined],
        ['POST', '/api/v1/guess-who/games/game-1/questions', { question_id: 'hair-red', expected_version: 10 }],
        ['POST', '/api/v1/guess-who/games/game-1/guesses', { character_id: 'alex', expected_version: 11 }],
        ['POST', '/api/v1/guess-who/games/game-1/resign', undefined],
        ['POST', '/api/v1/guess-who/games/game-1/links', { type: 'spectate' }],
        ['POST', '/api/v1/guess-who/links/claim', { token: 'invite-token' }],
        ['POST', '/api/v1/guess-who/rejoin', { token: 'rejoin-token', game_id: 'game-1' }],
        ['POST', '/api/v1/guess-who/rejoin', { token: 'rejoin-only' }],
        ['GET', '/api/v1/guess-who/profile', undefined],
        ['PATCH', '/api/v1/guess-who/profile', { display_name: 'Mystery Player' }],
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

test('GuessWhoApi throws typed errors with status, code, and details', async () => {
    const previousFetch = globalThis.fetch;
    globalThis.fetch = async () => ({
        ok: false,
        status: 422,
        text: async () => JSON.stringify({
            error: { code: 'illegal_move', message: 'That question is not legal.', details: { rule: 'unknown_question' } },
        }),
    });
    try {
        await assert.rejects(
            () => new GuessWhoApi().askQuestion('game-1', 'missing', 3),
            (error) => {
                assert.ok(error instanceof GuessWhoApiError);
                assert.equal(error.status, 422);
                assert.equal(error.code, 'illegal_move');
                assert.equal(error.message, 'That question is not legal.');
                assert.deepEqual(error.details, { rule: 'unknown_question' });
                return true;
            },
        );
    } finally {
        globalThis.fetch = previousFetch;
    }
});

test('Guess Who lobby page and shared assets follow the frontend contract', async () => {
    const [page, api, lobby, css] = await Promise.all([
        read('htdocs/guess-who/index.php'),
        read('htdocs/assets/js/guess-who-api.js'),
        read('htdocs/assets/js/guess-who-index.js'),
        read('htdocs/assets/css/guess-who.css'),
    ]);

    assert.match(page, /\$pageTitle\s*=/);
    assert.match(page, /\$metaDescription\s*=/);
    assert.ok(page.includes("$pageStyles = ['/assets/css/guess-who.css'];"));
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    const scripts = [...page.matchAll(/<script\b(?:[^>"]|"[^"]*")*>/gi)].map((match) => match[0]);
    assert.equal(scripts.length, 1);
    assert.match(scripts[0], /type="module"/);
    assert.ok(scripts[0].includes('/assets/js/guess-who-index.js?v='));
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(page, /<style\b/i);
    assert.match(page, /<main class="guess-who-page" data-guess-who-lobby>/);
    assert.match(page, /value="red"/);
    assert.match(page, /value="blue"/);
    assert.match(page, /value="random"/);
    assert.match(page, /dealt a secret character at random/i);
    assert.match(page, /one yes-or-no question on each turn/i);
    assert.match(page, /flip down automatically/i);
    assert.match(page, /wrong guess loses the game/i);

    assert.match(api, /export class GuessWhoApiError extends Error/);
    assert.match(api, /export class GuessWhoApi/);
    assert.match(lobby, /export class GuessWhoLobby/);
    assert.match(lobby, /wowie\.guess-who\.invite\./);
    assert.match(lobby, /wowie\.guess-who\.rejoin\./);
    assert.match(lobby, /url\.pathname !== '\/guess-who\/game\.php'/);
    assert.doesNotMatch(lobby, /\.innerHTML\s*=/);

    for (const className of ['guess-who-page', 'guess-who-hero', 'guess-who-button', 'guess-who-button-primary', 'guess-who-button-small', 'guess-who-button-danger', 'guess-who-field', 'guess-who-message', 'guess-who-alert', 'guess-who-status-pill', 'guess-who-detail-section', 'guess-who-section-heading', 'guess-who-button-row']) {
        assert.ok(css.includes(`.${className}`), `CSS defines .${className}`);
    }
    assert.match(css, /--guess-who-ink:\s*var\(--ink\)/);
    assert.match(css, /min-height:\s*2\.75rem/);
    assert.match(css, /:focus-visible/);
    assert.match(css, /@media \(prefers-reduced-motion: reduce\)/);
    assert.match(css, /@media \(max-width: 900px\)/);
    assert.match(css, /@media \(max-width: 560px\)/);
});
