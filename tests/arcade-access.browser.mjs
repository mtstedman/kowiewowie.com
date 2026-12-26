// Run against an isolated local HTTPS site with registration enabled.
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';
import { randomUUID } from 'node:crypto';

const origin = new URL(process.argv[2]);
assert.equal(origin.protocol, 'https:');
assert.equal(origin.hostname, '127.0.0.1');
const browser = await chromium.launch();
try {
    const context = await browser.newContext({ baseURL: origin.origin, ignoreHTTPSErrors: true });
    const page = await context.newPage();
    const api = context.request;
    const paths = [
        '/games/arcade/catalog.json', '/games/arcade/ui.mjs', '/games/arcade/art/cabinet-surround-v1.png',
        '/games/netplay/transport.mjs', '/games/engines/snes/posse-snes.wasm',
        '/games/engines/dos/posse-dosbox.js', '/games/zelda/cartridge/cartridge-manifest.json',
    ];
    const destination = '/games/arcade/?package=zelda';
    const auth = (action, data = {}) => api.post('/api/v1/auth/' + action, {
        headers: { Origin: origin.origin, 'X-Wowie-Auth-Mode': 'cookie' }, data,
    });
    const credentials = { email: randomUUID() + '@example.test', password: randomUUID() };
    const arcadeCookie = async () => (await context.cookies()).find(c => c.name === '__Secure-wowie_arcade');
    const cookieRequest = (cookie) => browser.newContext({ baseURL: origin.origin, ignoreHTTPSErrors: true,
        extraHTTPHeaders: { Cookie: '__Secure-wowie_arcade=' + cookie } });
    for (const path of ['/games/', '/games/game.php', '/chess/', '/mahjong/']) {
        assert.equal((await api.get(path)).status(), 200, path);
    }
    for (const path of ['/games/zelda', '/games/contra/', '/games/arcade/library.html', destination]) {
        const result = await api.get(path, { maxRedirects: 0 });
        assert.equal(result.status(), 302, path);
        const redirect = new URL(result.headers().location, origin);
        assert.equal(redirect.origin, origin.origin);
        assert.equal(redirect.pathname, '/login/');
        assert.equal(redirect.searchParams.get('return_to'), path);
    }
    for (const path of paths) {
        const result = await api.get(path);
        assert.equal(result.status(), 403, path);
        assert.match(result.headers()['cache-control'], /no-store/);
    }
    assert.equal((await api.get('/_arcade_access')).status(), 404);
    assert.equal((await api.head(paths[1])).status(), 403);
    assert.equal((await api.get(paths[4], { headers: { Range: 'bytes=0-8' } })).status(), 403);
    const created = await auth('register', { ...credentials, display_name: 'Arcade test' });
    assert.equal(created.status(), 201);
    assert.equal((await created.json()).refresh_token, undefined);
    const first = await arcadeCookie();
    assert.ok(first.httpOnly && first.secure && first.sameSite === 'Lax' && first.path === '/games/');
    assert.equal((await context.cookies(origin.origin + destination)).some(c => c.name === 'wowie_refresh'), false);
    const old = await cookieRequest(first.value);
    const altered = await cookieRequest(first.value.slice(0, -1) + (first.value.endsWith('0') ? '1' : '0'));
    assert.equal((await altered.request.get(paths[1])).status(), 403);
    assert.equal((await old.request.get(paths[1])).status(), 200);
    assert.equal((await auth('refresh')).status(), 200);
    assert.notEqual((await arcadeCookie()).value, first.value);
    assert.equal((await old.request.get(paths[1])).status(), 403);
    for (const path of paths) {
        const result = await api.get(path);
        assert.equal(result.status(), 200, path);
        assert.match(result.headers()['cache-control'], /private, no-store/);
        if (path.endsWith('.mjs')) assert.match(result.headers()['content-type'], /javascript/);
    }
    const prior = await cookieRequest((await arcadeCookie()).value);
    assert.equal((await auth('logout')).status(), 204);
    assert.equal(await arcadeCookie(), undefined);
    assert.equal((await prior.request.get(paths[1])).status(), 403);
    await page.goto(destination);
    await page.fill('#login-email', credentials.email);
    await page.fill('#login-password', credentials.password);
    await page.click('[data-login-form="login"] [type=submit]');
    await page.waitForURL(origin.origin + destination);
    await page.locator('#player:not([hidden])').waitFor();
    assert.equal(await page.evaluate(() => crossOriginIsolated), true);
    assert.equal((await auth('logout')).status(), 204);
    assert.equal((await api.get(paths[0])).status(), 403);
    console.log('Arcade access checks passed.');
} finally {
    await browser.close();
}
