import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { chromium } from '@playwright/test';

const template = await readFile(new URL('../htdocs/path-of-exile-2/index.php', import.meta.url), 'utf8');
const styles = await readFile(new URL('../htdocs/assets/css/path-of-exile-2.css', import.meta.url), 'utf8');
const source = await readFile(new URL('../htdocs/assets/js/path-of-exile-2/planner.js', import.meta.url), 'utf8');
const inventorySource = await readFile(new URL('../htdocs/assets/js/path-of-exile-2/inventory.js', import.meta.url), 'utf8');
const buildCodeSource = await readFile(new URL('../htdocs/assets/js/path-of-exile-2/build-code.js', import.meta.url), 'utf8');
const buildFileSource = await readFile(new URL('../htdocs/assets/js/path-of-exile-2/build-file.js', import.meta.url), 'utf8');
const main = template.match(/<main class="poe2-page">[\s\S]*?<\/main>/)?.[0];
assert.ok(main, 'POE2 planner main template should be available to the browser fixture');
const executableInventory = inventorySource.replaceAll('export class ', 'class ').replaceAll('export function ', 'function ');
const executableBuildCode = buildCodeSource
    .replace(/\/\/ @ts-ignore\nimport[^;]+;\n/g, '')
    .replaceAll('export class ', 'class ')
    .replaceAll('export async function ', 'async function ')
    .replaceAll('export function ', 'function ');
const executableBuildFile = buildFileSource.replaceAll('export class ', 'class ').replaceAll('export function ', 'function ');
const script = `
const inventoryModule = (() => {
    ${executableInventory}
    return { InventoryError, normalizeInventory, calculateInventoryStats };
})();
const buildCode = (() => {
    ${executableBuildCode}
    return { BuildCodeError, encodeBuildCode, decodeBuildCode, extractBuildCode };
})();
window.__poe2BuildCode = buildCode;
const buildFile = (() => {
    ${executableBuildFile}
    return { BuildFileError, formatBuildFile, serializeBuildFile, buildFileName };
})();
const treeData = window.__poe2Modules.treeData;
const optimizer = window.__poe2Modules.optimizer;
const buildsApi = window.__poe2Modules.buildsApi;
const treeArt = window.__poe2Modules.treeArt;
${source.replace(/\/\/ @ts-ignore\nimport[^;]+;\n/g, '')}
`;

const routeSuccess = (nodeIds = ['target']) => ({ ok: true, exact: true, nodeIds, pointCost: { passive: nodeIds.length, ascendancy: 0 } });

async function planner(viewport = { width: 1280, height: 800 }, options = {}) {
    const browser = await chromium.launch({ headless: true });
    const page = await browser.newPage({ viewport, reducedMotion: 'reduce' });
    const pageErrors = [];
    let fulfillFrame = null;
    page.on('pageerror', (error) => pageErrors.push(error.message));
    await page.route('http://planner.test/**', async (route) => {
        if (options.delayFrame && new URL(route.request().url()).pathname === '/frame.webp') {
            await new Promise((resolve) => {
                fulfillFrame = () => route.fulfill({
                    body: Buffer.from('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', 'base64'),
                    contentType: 'image/gif',
                }).then(resolve);
            });
            return;
        }
        await route.fulfill({ body: '<!doctype html><title>Planner test</title>' });
    });
    await page.goto('http://planner.test/');
    await page.setContent(`
        <style>
            :root { --ink: #f5f5f5; --ink-soft: #d8d8d8; --muted: #a8a8a8; --surface-edge: #4a4a4a; --surface-edge-strong: #777; --surface-highlight: rgba(255,255,255,.12); }
            * { box-sizing: border-box; }
            html, body { margin: 0; background: #080d16; font-family: sans-serif; }
            body { overflow-x: hidden; }
            .page-shell { margin-inline: auto; }
            .public-visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
            .eyebrow { color: #e7bd68; font-size: .75rem; text-transform: uppercase; }
            ${styles}
        </style>
        <div class="page-shell poe2-shell">${main}</div>
    `);
    await page.evaluate((options) => {
        if (options.hash) window.history.replaceState(null, '', options.hash);
        if (options.draft) window.localStorage.setItem('poe2-planner-draft-v1', JSON.stringify(options.draft));
        const nodes = [
            { id: 'root', name: 'Warrior start', kind: 'classStart', domain: 'passive', x: 0, y: 0, stats: [] },
            { id: 'target', name: 'Brute Strength', kind: 'small', domain: 'passive', x: 220, y: 0, stats: ['10% increased Physical Damage', 'Gain 5 Rage on Hit'] },
            { id: 'second', name: 'Iron Path', kind: 'small', domain: 'passive', x: 440, y: 0, stats: ['20% increased Armour'] },
        ];
        const edges = [['root', 'target'], ['target', 'second']];
        const edgeArcs = [null, null];
        if (options.disconnectedAvailability) {
            nodes.push({ id: 'oracle', name: 'Oracle Allocation', kind: 'small', domain: 'passive', x: 0, y: 120, stats: [] });
            edges.push(['root', 'oracle']);
            edgeArcs.push(null);
        }
        if (options.ascendancy) {
            nodes.push({ id: 'titan-start', name: 'Titan start', kind: 'ascendancyStart', domain: 'ascendancy', x: 0, y: 180, stats: [] });
        }
        if (options.drawing) {
            nodes.push(
                { id: 'arc-from', name: 'Arc start', kind: 'small', domain: 'passive', x: 2459.54, y: -5520.63, stats: [] },
                { id: 'arc-to', name: 'Arc end', kind: 'small', domain: 'passive', x: 2317.51, y: -5438.63, stats: [] },
                { id: 'hidden', name: 'Hidden Connection', kind: 'small', domain: 'passive', x: 660, y: 0, stats: [] },
            );
            edges.push(['arc-from', 'arc-to'], ['second', 'hidden']);
            edgeArcs.push({ orbitX: 2388.49, orbitY: -5479.7 }, null);
        }
        const data = { version: 'fixture', classes: [
            { id: 'warrior', name: 'Warrior', ascendancies: [{ id: 'titan', name: 'Titan' }] },
            { id: 'ranger', name: 'Ranger', ascendancies: [] },
        ], nodes, raw: { nodes: Object.fromEntries(nodes.map((node) => [node.id, { id: `game_${node.id}` }])) } };
        const model = {
            nodes,
            edges,
            edgeArcs,
            rootIds: ['root'],
            availableNodeIds(allocated) {
                const set = new Set(allocated);
                if (options.disconnectedAvailability && set.has('oracle') && !set.has('second')) return new Set(['second']);
                return new Set(set.has('target') ? ['second'] : ['target', ...(options.disconnectedAvailability ? ['oracle'] : [])]);
            },
            validateAllocation(allocated) {
                return options.invalidAllocation && Array.from(allocated).includes(options.invalidAllocation)
                    ? { valid: false, reason: 'Fixture allocation is invalid.' }
                    : { valid: true };
            },
            pointCost(allocated) { return { passive: allocated.length, ascendancy: 0 }; },
        };
        window.__routeResults = [];
        window.__savedBuilds = [];
        window.__poe2Modules = {
            treeData: {
                async loadTree() { return data; },
                buildAllocationModel(currentData, classId, ascendancyId) {
                    return { ...model, rootIds: ascendancyId && options.ascendancy ? ['root', 'titan-start'] : ['root'] };
                },
                summarizeRouteBonuses() { return { totals: [], unsummed: [], keystones: [], notables: [] }; },
            },
            optimizer: {
                findMinimalRoute() {
                    const next = window.__routeResults.shift();
                    if (!next) throw new Error('No queued fixture route.');
                    if (next.throw) throw new Error(next.throw);
                    return next;
                },
                findConnection(currentModel, allocated, nodeId) {
                    const nodeIds = nodeId === 'second' && !allocated.includes('target') ? ['target', 'second']
                        : nodeId === 'hidden' ? ['target', 'second', 'hidden'] : [nodeId];
                    return { ok: true, nodeIds };
                },
            },
            buildsApi: {
                async listBuilds() {
                    if (options.delayBuilds) await new Promise((resolve) => { window.__finishBuildList = resolve; });
                    return { builds: structuredClone(window.__savedBuilds), owner: 'guest', adoptedFromGuest: 0, guestBuildsRemaining: 0 };
                },
                async createBuild(input) {
                    const build = { ...structuredClone(input), id: 'build-' + (window.__savedBuilds.length + 1), owner: 'guest', updated_at: new Date().toISOString() };
                    window.__savedBuilds.unshift(build);
                    return structuredClone(build);
                },
                async updateBuild(id, input) {
                    const build = { ...structuredClone(input), id, owner: 'guest', updated_at: new Date().toISOString() };
                    window.__savedBuilds = [build, ...window.__savedBuilds.filter((candidate) => candidate.id !== id)];
                    return structuredClone(build);
                },
                async deleteBuild(id) { window.__savedBuilds = window.__savedBuilds.filter((build) => build.id !== id); },
            },
            treeArt: { TREE_ART: {
                scale: 1,
                images: {
                    skills: { url: 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', w: 1, h: 1 },
                    skillsDisabled: { url: 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', w: 1, h: 1 },
                    background: { url: 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==' },
                    groupBackground: { url: 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', w: 1, h: 1 },
                    frame: { url: options.delayFrame ? '/frame.webp' : 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', w: 1, h: 1 },
                    classes: {},
                },
                classes: {}, startRing: [0, 0, 1, 1],
                nodeIcons: options.delayFrame ? { target: 0 } : {}, icons: [[0, 0, 1, 1]],
                hiddenConnections: options.drawing ? ['hidden'] : [],
                frames: {
                    PSSkillFrame: [0, 0, 1, 1], PSSkillFrameHighlighted: [0, 0, 1, 1], PSSkillFrameActive: [0, 0, 1, 1],
                    AscendancyStartNode: [0, 0, 1, 1],
                },
            } },
        };
    }, options);
    await page.addScriptTag({ content: script });
    try {
        await page.waitForFunction(() => !document.getElementById('poe2-build-controls').disabled, null, { timeout: 5000 });
    } catch (error) {
        const fixtureState = await page.evaluate(() => ({
            disabled: document.getElementById('poe2-build-controls')?.disabled,
            status: document.getElementById('poe2-status')?.textContent,
            treeBusy: document.querySelector('.poe2-tree-panel')?.getAttribute('aria-busy'),
        }));
        await browser.close();
        throw new Error(`Planner fixture did not initialize: ${pageErrors.join(' | ') || error.message}; ${JSON.stringify(fixtureState)}`);
    }
    return {
        browser,
        page,
        releaseFrame: async () => {
            while (!fulfillFrame) await new Promise((resolve) => setTimeout(resolve, 10));
            await fulfillFrame();
        },
    };
}

async function selectBySearch(page, name) {
    await page.locator('#poe2-node-query').fill(name);
    await page.locator('#poe2-search').evaluate((form) => form.requestSubmit());
    await page.waitForFunction((expected) => document.getElementById('poe2-details-title').textContent === expected, name);
}

async function queue(page, ...results) {
    await page.evaluate((items) => window.__routeResults.push(...items), results);
}

async function viewTransform(page) {
    return page.locator('#poe2-viewport').evaluate((viewport) => {
        const match = viewport.getAttribute('transform').match(/^translate\(([-\d.e]+) ([-\d.e]+)\) scale\(([-\d.e]+)\)$/);
        return { x: Number(match[1]), y: Number(match[2]), scale: Number(match[3]) };
    });
}

test('tree viewport preserves intentional views and handles wheel and drag input without jumps', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());
    const tree = page.locator('#poe2-tree');
    let box = await tree.boundingBox();

    const fitted = await viewTransform(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForFunction((scale) => {
        const transform = document.getElementById('poe2-viewport').getAttribute('transform');
        return !transform.endsWith(`scale(${scale})`);
    }, fitted.scale);
    assert.notEqual((await viewTransform(page)).scale, fitted.scale, 'an untouched fitted view should refit after resize');

    box = await tree.boundingBox();
    const wheelPoint = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
    const beforeWheel = await viewTransform(page);
    await tree.dispatchEvent('wheel', { deltaX: 80, deltaY: 0, clientX: wheelPoint.x, clientY: wheelPoint.y });
    assert.deepEqual(await viewTransform(page), beforeWheel, 'a horizontal wheel gesture must not zoom');
    await tree.dispatchEvent('wheel', { deltaY: 100, clientX: wheelPoint.x, clientY: wheelPoint.y });
    const zoomedOut = await viewTransform(page);
    assert.ok(zoomedOut.scale < beforeWheel.scale);
    await tree.dispatchEvent('wheel', { deltaY: -100, clientX: wheelPoint.x, clientY: wheelPoint.y });
    assert.ok((await viewTransform(page)).scale > zoomedOut.scale);

    await tree.dispatchEvent('wheel', { deltaY: 100, clientX: wheelPoint.x, clientY: wheelPoint.y });
    const custom = await viewTransform(page);
    const oldBox = await tree.boundingBox();
    const worldCenter = {
        x: (oldBox.width / 2 - custom.x) / custom.scale,
        y: (oldBox.height / 2 - custom.y) / custom.scale,
    };
    await page.setViewportSize({ width: 430, height: 844 });
    await page.waitForTimeout(50);
    const resized = await viewTransform(page);
    const newBox = await tree.boundingBox();
    assert.equal(resized.scale, custom.scale);
    assert.ok(Math.abs((newBox.width / 2 - resized.x) / resized.scale - worldCenter.x) < 0.01);
    assert.ok(Math.abs((newBox.height / 2 - resized.y) / resized.scale - worldCenter.y) < 0.01);

    await page.setViewportSize({ width: 1280, height: 800 });
    await tree.scrollIntoViewIfNeeded();
    box = await tree.boundingBox();
    const start = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
    await page.mouse.move(start.x, start.y);
    await page.mouse.down();
    await page.mouse.move(start.x + 30, start.y + 12);
    await tree.dispatchEvent('wheel', { deltaY: 100, clientX: start.x + 30, clientY: start.y + 12 });
    const duringDrag = await viewTransform(page);
    await page.mouse.move(start.x + 40, start.y + 12);
    const afterMove = await viewTransform(page);
    assert.ok(Math.abs(afterMove.x - duringDrag.x - 10) < 0.01, 'post-zoom drag movement should be incremental');
    assert.ok(Math.abs(afterMove.y - duringDrag.y) < 0.01);

    await page.evaluate(() => {
        window.__pendingFrames = [];
        window.__nativeRequestAnimationFrame = window.requestAnimationFrame;
        window.requestAnimationFrame = (callback) => { window.__pendingFrames.push(callback); return window.__pendingFrames.length; };
    });
    await page.mouse.up();
    await page.mouse.move(start.x - 20, start.y - 20);
    await page.mouse.down();
    await page.evaluate(() => window.__pendingFrames.shift()?.(performance.now()));
    const secondDragStart = await viewTransform(page);
    await page.mouse.move(start.x - 10, start.y - 20);
    const secondDragMove = await viewTransform(page);
    assert.ok(Math.abs(secondDragMove.x - secondDragStart.x - 10) < 0.01, 'old cleanup must not cancel a newer drag');
    await page.mouse.up();
    await page.evaluate(() => { window.requestAnimationFrame = window.__nativeRequestAnimationFrame; });
});

test('node-focused keys work once, modified keys remain native, and ascendancy centering preserves focus', async (t) => {
    const { browser, page } = await planner({ width: 1280, height: 800 }, { ascendancy: true });
    t.after(() => browser.close());

    const ascendancy = page.locator('#poe2-ascendancy');
    await ascendancy.focus();
    await ascendancy.evaluate((select) => {
        select.value = 'titan';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await page.waitForTimeout(50);
    assert.equal(await page.evaluate(() => document.activeElement?.id), 'poe2-ascendancy');

    await selectBySearch(page, 'Brute Strength');
    const found = page.locator('.poe2-node[data-node-id="target"]');
    assert.equal(await found.evaluate((node) => document.activeElement === node), true, 'Find should still focus its node');
    await page.locator('#poe2-toggle-node').click();
    await selectBySearch(page, 'Iron Path');
    const target = page.locator('.poe2-node[data-node-id="second"]');
    assert.equal(await target.evaluate((node) => document.activeElement === node), true);

    const beforeZoom = await viewTransform(page);
    await page.keyboard.press('-');
    const zoomedOut = await viewTransform(page);
    assert.ok(zoomedOut.scale < beforeZoom.scale);
    await page.keyboard.press('+');
    assert.ok((await viewTransform(page)).scale > zoomedOut.scale);
    const beforePan = await viewTransform(page);
    await page.keyboard.press('ArrowRight');
    assert.equal((await viewTransform(page)).x, beforePan.x - 48);

    const beforeModified = await viewTransform(page);
    const modified = await target.evaluate((node) => ['ctrlKey', 'metaKey', 'altKey'].map((modifier) => {
        const event = new KeyboardEvent('keydown', { key: '+', [modifier]: true, bubbles: true, cancelable: true });
        return { dispatched: node.dispatchEvent(event), prevented: event.defaultPrevented };
    }));
    assert.deepEqual(modified, [
        { dispatched: true, prevented: false },
        { dispatched: true, prevented: false },
        { dispatched: true, prevented: false },
    ]);
    assert.deepEqual(await viewTransform(page), beforeModified);

    await target.evaluate((node) => node.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })));
    assert.equal(await target.getAttribute('aria-pressed'), 'true');
    const repeated = await target.evaluate((node) => {
        const event = new KeyboardEvent('keydown', { key: 'Enter', repeat: true, bubbles: true, cancelable: true });
        return { dispatched: node.dispatchEvent(event), prevented: event.defaultPrevented };
    });
    assert.deepEqual(repeated, { dispatched: false, prevented: true });
    assert.equal(await target.getAttribute('aria-pressed'), 'true', 'Enter repeat should not toggle the node again');
    await target.evaluate((node) => node.dispatchEvent(new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true })));
    assert.equal(await target.getAttribute('aria-pressed'), 'false');
    const repeatedSpace = await target.evaluate((node) => {
        const event = new KeyboardEvent('keydown', { key: ' ', repeat: true, bubbles: true, cancelable: true });
        return { dispatched: node.dispatchEvent(event), prevented: event.defaultPrevented };
    });
    assert.deepEqual(repeatedSpace, { dispatched: false, prevented: true });
    assert.equal(await target.getAttribute('aria-pressed'), 'false', 'Space repeat should not toggle the node again');

    await target.evaluate((node) => {
        const box = node.getBoundingClientRect();
        node.dispatchEvent(new PointerEvent('pointermove', {
            bubbles: true,
            clientX: box.x + box.width / 2,
            clientY: box.y + box.height / 2,
            pointerType: 'mouse',
        }));
    });
    assert.equal(await page.locator('#poe2-tooltip').evaluate((tooltip) => tooltip.hidden), false);
    await page.keyboard.press('0');
    assert.equal(await page.locator('#poe2-tooltip').evaluate((tooltip) => tooltip.hidden), true);
});

test('rounded half-circle edges stay curved while hidden connections stay in the allocation graph', async (t) => {
    const { browser, page } = await planner({ width: 1280, height: 800 }, { drawing: true });
    t.after(() => browser.close());

    const graph = await page.evaluate(() => ({
        paths: [...document.querySelectorAll('#poe2-edges path')].map((edge) => edge.getAttribute('d')),
        lines: [...document.querySelectorAll('#poe2-edges line')].map((edge) => ({
            x1: edge.getAttribute('x1'), y1: edge.getAttribute('y1'),
            x2: edge.getAttribute('x2'), y2: edge.getAttribute('y2'),
        })),
        nodes: [...document.querySelectorAll('#poe2-nodes .poe2-node')].map((node) => node.dataset.nodeId),
    }));
    assert.ok(graph.paths.some((path) => path.startsWith('M 2459.54 -5520.63 A ')
        && path.endsWith(' 2317.51 -5438.63')), 'rounded diameter should render as an arc');
    assert.ok(graph.lines.some((edge) => edge.x1 === '0' && edge.y1 === '0' && edge.x2 === '220' && edge.y2 === '0'),
        'edges without centre geometry should remain straight');
    assert.equal(graph.lines.some((edge) => edge.x2 === '660' && edge.y2 === '0'), false,
        'edge ending at a hidden-connection node should not be drawn');
    assert.ok(graph.nodes.includes('hidden'), 'the hidden-connection node should still be drawn');

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-node').click();
    await selectBySearch(page, 'Hidden Connection');
    await page.locator('.poe2-node[data-node-id="hidden"]').evaluate((node) => {
        node.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    });
    assert.equal(await page.locator('.poe2-node[data-node-id="hidden"]').getAttribute('aria-pressed'), 'true');
    assert.equal(await page.locator('.poe2-node[data-node-id="target"]').getAttribute('aria-pressed'), 'true');
});

test('node dots remain at dot size until frame art is available', async (t) => {
    const { browser, page, releaseFrame } = await planner({ width: 1280, height: 800 }, { delayFrame: true });
    t.after(() => browser.close());

    await page.waitForFunction(() => document.getElementById('poe2-tree').classList.contains('is-art'));
    const target = page.locator('.poe2-node[data-node-id="target"]');
    const icon = target.locator('.poe2-node-icon');
    await page.waitForFunction(() => document.querySelector('.poe2-node[data-node-id="target"] .poe2-node-icon')?.hasAttribute('href'));
    assert.equal(await target.getAttribute('class').then((value) => value.includes('has-art')), false);
    assert.equal(await target.locator('.poe2-node-body').getAttribute('r'), '21');
    assert.notEqual(await target.locator('.poe2-node-body').evaluate((node) => getComputedStyle(node).fill), 'rgba(0, 0, 0, 0)');
    assert.equal(await icon.evaluate((node) => getComputedStyle(node).display), 'none');

    await releaseFrame();
    await page.waitForFunction(() => document.querySelector('.poe2-node[data-node-id="target"]')?.classList.contains('has-art'));
    assert.notEqual(await target.locator('.poe2-node-body').getAttribute('r'), '21');
    assert.equal(await target.locator('.poe2-node-body').evaluate((node) => getComputedStyle(node).fill), 'rgba(0, 0, 0, 0)');
    assert.equal(await icon.evaluate((node) => getComputedStyle(node).display), 'inline');

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-must-have').click();
    assert.equal(await target.locator('.poe2-node-body').evaluate((node) => getComputedStyle(node).stroke), 'rgb(255, 255, 255)');
});


test('workflow copy, interaction guidance, and reset consequences are explicit', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());

    assert.match(await page.locator('#poe2-build-title').textContent(), /Set up/);
    assert.match(await page.locator('#poe2-must-have-title').textContent(), /Compute/);
    assert.match(await page.locator('#poe2-build-reset-help').textContent(), /Changing ascendancy keeps your allocations and marked passives.*remembered in this browser/);
    assert.equal(await page.locator('#poe2-tree').getAttribute('aria-describedby'), 'poe2-tree-guidance');
    // The help is closed until asked for, so it covers only its own label.
    assert.equal(await page.locator('#poe2-tree-guidance').evaluate((help) => help.open), false);
    assert.ok((await page.locator('#poe2-tree-guidance').boundingBox()).height < 40);
    await page.locator('#poe2-tree-guidance summary').click();
    assert.ok((await page.locator('#poe2-tree-guidance').boundingBox()).height > 60);
    const guidance = await page.locator('#poe2-tree-guidance').textContent();
    assert.match(guidance, /auto-connects a legal path/);
    assert.match(guidance, /removes it and any nodes left disconnected/);
    assert.match(guidance, /Enter or Space/);
    assert.match(guidance, /arrow keys to pan, \+\/− to zoom, and 0 to fit/);

    const geometry = await page.evaluate(() => {
        const left = document.querySelector('.poe2-controls').getBoundingClientRect();
        const center = document.querySelector('.poe2-tree-panel').getBoundingClientRect();
        const right = document.querySelector('.poe2-details').getBoundingClientRect();
        return { adjacent: left.right <= center.left + 2 && center.right <= right.left + 2, overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth };
    });
    assert.deepEqual(geometry, { adjacent: true, overflow: false });
});

test('mobile selected-node actions stay reachable beside the tree without horizontal overflow', async (t) => {
    const { browser, page } = await planner({ width: 390, height: 844 });
    t.after(() => browser.close());

    await selectBySearch(page, 'Brute Strength');
    const actionArea = page.locator('.poe2-compact-actions');
    assert.equal(await actionArea.isVisible(), true);
    assert.equal(await page.locator('#poe2-compact-title').textContent(), 'Brute Strength');
    assert.deepEqual(await actionArea.getByRole('button').allTextContents(), ['Allocate', 'Must-have', 'Consider']);
    const reachability = await actionArea.evaluate((node) => {
        const box = node.getBoundingClientRect();
        const tree = node.closest('.poe2-tree-panel').getBoundingClientRect();
        return {
            insideTree: box.top >= tree.top && box.bottom <= tree.bottom,
            touchTargets: [...node.querySelectorAll('button')].every((button) => button.getBoundingClientRect().height >= 44),
            overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
        };
    });
    assert.deepEqual(reachability, { insideTree: true, touchTargets: true, overflow: false });
    await page.locator('#poe2-compact-toggle-must-have').click();
    assert.equal(await page.locator('#poe2-compact-toggle-must-have').getAttribute('aria-pressed'), 'true');
});

test('available node clicks allocate only that node while distant clicks still connect a path', async (t) => {
    const { browser, page } = await planner({ width: 1280, height: 800 }, { drawing: true, disconnectedAvailability: true });
    t.after(() => browser.close());

    await selectBySearch(page, 'Oracle Allocation');
    await page.locator('#poe2-toggle-node').click();
    await page.locator('.poe2-node[data-node-id="second"]').evaluate((node) => {
        node.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    });
    assert.equal(await page.locator('.poe2-node[data-node-id="second"]').getAttribute('aria-pressed'), 'true');
    assert.equal(await page.locator('.poe2-node[data-node-id="target"]').getAttribute('aria-pressed'), 'false');

    await page.locator('.poe2-node[data-node-id="hidden"]').evaluate((node) => {
        node.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    });
    for (const id of ['target', 'second', 'hidden']) {
        assert.equal(await page.locator(`.poe2-node[data-node-id="${id}"]`).getAttribute('aria-pressed'), 'true');
    }
});

test('route action paints busy feedback, reports outcomes, and updates stale output', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-must-have').click();
    await queue(page, routeSuccess());
    const busy = await page.locator('#poe2-find-route').evaluate((button) => {
        button.click();
        return {
            ariaBusy: document.querySelector('.poe2-must-haves').getAttribute('aria-busy'),
            label: button.textContent,
            disabled: button.disabled,
        };
    });
    assert.deepEqual(busy, { ariaBusy: 'true', label: 'Computing…', disabled: true });
    await page.waitForFunction(() => document.getElementById('poe2-route-status').textContent.startsWith('Shortest route found'));
    assert.equal(await page.locator('.poe2-must-haves').getAttribute('aria-busy'), 'false');
    assert.equal(await page.locator('#poe2-find-route').isEnabled(), true);

    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-must-have').click();
    assert.equal(await page.locator('#poe2-find-route').textContent(), 'Update route');
    assert.match(await page.locator('#poe2-route-status').textContent(), /out of date/);
    assert.match(await page.locator('#poe2-route-summary').textContent(), /out of date/);

    await page.locator('#poe2-clear-route').click();
    assert.equal(await page.locator('#poe2-find-route').textContent(), 'Find route');

    await queue(page, routeSuccess(['target', 'second']));
    await page.locator('#poe2-find-route').click();
    await page.waitForFunction(() => document.getElementById('poe2-route-status').textContent.includes('2 nodes allocated'));
    assert.equal(await page.locator('#poe2-find-route').textContent(), 'Find route');
    assert.equal(await page.locator('#poe2-route-summary').getAttribute('class'), 'poe2-route-summary');

    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-node').click();
    assert.equal(await page.locator('#poe2-find-route').textContent(), 'Update route');
    await page.locator('#poe2-reset').click();
    assert.equal(await page.locator('#poe2-find-route').textContent(), 'Find route');

    await page.locator('#poe2-toggle-must-have').click();
    await queue(page, { ok: false, reason: 'Fixture route is impossible.' });
    await page.locator('#poe2-find-route').click();
    await page.waitForFunction(() => document.getElementById('poe2-route-status').textContent === 'Fixture route is impossible.');
    assert.equal(await page.locator('#poe2-route-status').getAttribute('class'), 'poe2-route-status is-error');
    assert.match(await page.locator('#poe2-status').textContent(), /Fixture route is impossible/);
    assert.equal(await page.locator('#poe2-find-route').isEnabled(), true);
});


async function addEquipment(page, label, slot, values = {}) {
    await page.getByRole('button', { name: `Add item to ${label}` }).click();
    const form = page.locator(`.poe2-inventory-form[data-slot="${slot}"]`);
    if (values.name !== undefined) await form.locator('[name="name"]').fill(values.name);
    if (values.armour !== undefined) await form.locator('[name="armour"]').fill(String(values.armour));
    if (values.evasion !== undefined) await form.locator('[name="evasion"]').fill(String(values.evasion));
    if (values.energyShield !== undefined) await form.locator('[name="energy_shield"]').fill(String(values.energyShield));
    if (values.weapon) {
        await form.locator('[name="has_weapon"]').check();
        await form.locator('[name="physical_min"]').fill(String(values.weapon.minimum));
        await form.locator('[name="physical_max"]').fill(String(values.weapon.maximum));
        await form.locator('[name="attacks_per_second"]').fill(String(values.weapon.speed));
    }
    await form.getByRole('button', { name: 'Apply values' }).click();
    return form;
}

async function comparisonValues(page, metric) {
    return page.locator('#poe2-inventory-comparison tbody tr').filter({ hasText: metric }).locator('td').allTextContents();
}

test('equipment edits, allocated passives, save/load, and share/import stay joined', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());

    await addEquipment(page, 'Body armour', 'body_armour', { name: '<Plate & Mail>', armour: 100, evasion: 25, energyShield: 10 });
    await addEquipment(page, 'Main hand', 'main_hand', {
        name: 'Training Axe',
        weapon: { minimum: 10, maximum: 20, speed: 2 },
    });
    assert.deepEqual(await comparisonValues(page, 'Armour'), ['100', '100', '0']);
    assert.deepEqual(await comparisonValues(page, 'Physical DPS'), ['30', '30', '0']);
    assert.equal(await page.locator('.poe2-inventory-slot img').count(), 0, 'item names must stay text-safe');
    const armourInput = page.locator('.poe2-inventory-form[data-slot="body_armour"] [name="armour"]');
    await armourInput.fill('');
    assert.match(await page.locator('#poe2-inventory-status').textContent(), /last valid estimate/i);
    assert.deepEqual(await comparisonValues(page, 'Armour'), ['100', '100', '0']);
    await armourInput.fill('100');

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-must-have').click();
    assert.deepEqual(await comparisonValues(page, 'Physical DPS'), ['30', '30', '0']);
    await page.locator('#poe2-toggle-must-have').click();
    await page.locator('#poe2-toggle-node').click();
    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-node').click();
    assert.deepEqual(await comparisonValues(page, 'Armour'), ['100', '120', '+20']);
    assert.deepEqual(await comparisonValues(page, 'Physical DPS'), ['30', '33', '+3']);
    assert.match(await page.locator('#poe2-inventory-sources').textContent(), /Brute Strength: 10% increased Physical Damage/);
    assert.match(await page.locator('#poe2-inventory-sources').textContent(), /Brute Strength: Gain 5 Rage on Hit/);

    await page.locator('#poe2-toggle-node').click();
    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-node').click();
    assert.deepEqual(await comparisonValues(page, 'Armour'), ['100', '100', '0']);
    assert.deepEqual(await comparisonValues(page, 'Physical DPS'), ['30', '30', '0']);

    const bodySlot = page.locator('.poe2-inventory-form[data-slot="body_armour"]').locator('..');
    await bodySlot.getByRole('button', { name: /Unequip/ }).click();
    assert.deepEqual(await comparisonValues(page, 'Armour'), ['0', '0', '0']);
    await bodySlot.getByRole('button', { name: /Equip/ }).click();

    await page.locator('summary').filter({ hasText: 'Saved builds' }).click();
    await page.locator('#poe2-character-name').fill('Fixture hero');
    await page.locator('#poe2-build-name').fill('Equipment build');
    await page.locator('#poe2-saved-build-form').evaluate((form) => form.requestSubmit());
    await page.waitForFunction(() => window.__savedBuilds.length === 1);
    assert.equal(await page.evaluate(() => window.__savedBuilds[0].inventory.length), 2);

    await page.locator('.poe2-inventory-form[data-slot="body_armour"]').locator('..').getByRole('button', { name: /Remove/ }).click();
    await page.locator('.poe2-inventory-form[data-slot="main_hand"]').locator('..').getByRole('button', { name: /Remove/ }).click();
    await page.getByRole('button', { name: /Load Equipment build/ }).click();
    assert.equal(await page.locator('.poe2-inventory-form[data-slot="body_armour"] [name="armour"]').inputValue(), '100');
    assert.deepEqual(await comparisonValues(page, 'Physical DPS'), ['30', '30', '0']);

    await page.locator('summary').filter({ hasText: 'Share build' }).click();
    await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { async writeText(text) { window.__copiedBuild = text; } },
        });
    });
    await page.locator('#poe2-copy-code').click();
    await page.waitForFunction(() => typeof window.__copiedBuild === 'string'
        || document.getElementById('poe2-import-code').value.startsWith('poe2b1.'));
    const code = await page.evaluate(() => window.__copiedBuild || document.getElementById('poe2-import-code').value);
    assert.match(code, /^poe2b1\./);
    await page.locator('.poe2-inventory-form[data-slot="body_armour"]').locator('..').getByRole('button', { name: /Remove/ }).click();
    await page.locator('#poe2-import-code').fill(code);
    await page.locator('#poe2-import-build').click();
    await page.waitForFunction(() => document.querySelector('.poe2-inventory-form[data-slot="body_armour"]'));
    assert.equal(await page.locator('.poe2-inventory-form[data-slot="body_armour"] [name="armour"]').inputValue(), '100');
});

test('the build downloads as a .build file the game can import', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-node').click();
    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-node').click();
    await page.locator('summary').filter({ hasText: 'Saved builds' }).click();
    await page.locator('#poe2-build-name').fill('Slam: endgame');
    await page.locator('summary').filter({ hasText: 'Share build' }).click();
    const [download] = await Promise.all([page.waitForEvent('download'), page.locator('#poe2-export-build-file').click()]);
    assert.equal(download.suggestedFilename(), 'Slam-endgame.build');
    const file = JSON.parse(await readFile(await download.path(), 'utf8'));
    assert.deepEqual(Object.keys(file), ['name', 'passives', 'link', 'description']);
    assert.match(file.description, /isn't affiliated with or endorsed by Grinding Gear Games in any way/);
    assert.equal(file.author, undefined);
    assert.equal(file.name, 'Slam: endgame');
    assert.deepEqual(file.passives, ['game_target', 'game_second']);
    assert.match(file.link, /^http:\/\/planner\.test\/#build=poe2b1\./);
    assert.match(await page.locator('#poe2-share-status').textContent(), /Downloaded Slam-endgame\.build with 2 passives\./);
});

test('a malformed build hash leaves the initialized tree usable', async (t) => {
    const { browser, page } = await planner({ width: 1280, height: 800 }, { hash: '#build=%' });
    t.after(() => browser.close());

    assert.equal(await page.locator('#poe2-build-controls').isEnabled(), true);
    assert.equal(await page.locator('.poe2-node').count(), 3);
    assert.equal(await page.evaluate(() => window.location.hash), '#build=%');
});

test('an invalid shared build preserves the complete loaded build', async (t) => {
    const { browser, page } = await planner({ width: 1280, height: 800 }, { invalidAllocation: 'invalid' });
    t.after(() => browser.close());

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-node').click();
    await page.locator('#poe2-toggle-considered').click();
    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-must-have').click();
    await page.locator('summary').filter({ hasText: 'Saved builds' }).click();
    await page.locator('#poe2-character-name').fill('Kept hero');
    await page.locator('#poe2-build-name').fill('Kept build');
    await page.locator('#poe2-saved-build-form').evaluate((form) => form.requestSubmit());
    await page.waitForFunction(() => window.__savedBuilds.length === 1);
    assert.equal(await page.locator('#poe2-save-build-as-new').isVisible(), true);

    const invalid = await page.evaluate(() => window.__poe2BuildCode.encodeBuildCode({
        class_id: 'ranger', ascendancy_id: null, tree_version: 'older-export',
        allocated_node_ids: ['invalid'], must_have_node_ids: [], considered_node_ids: [],
        character_name: 'Wrong hero', build_name: 'Wrong build', inventory: [],
    }));
    await page.locator('summary').filter({ hasText: 'Share build' }).click();
    await page.locator('#poe2-import-code').fill(invalid);
    await page.locator('#poe2-import-build').click();
    await page.waitForFunction(() => document.getElementById('poe2-share-status').classList.contains('is-error'));

    assert.match(await page.locator('#poe2-share-status').textContent(), /Fixture allocation is invalid/);
    assert.match(await page.locator('#poe2-share-status').textContent(), /Shared export older-export differs from loaded export fixture/);
    assert.equal(await page.locator('#poe2-class').inputValue(), 'warrior');
    assert.equal(await page.locator('#poe2-ascendancy').inputValue(), '');
    assert.equal(await page.locator('.poe2-node[data-node-id="target"]').getAttribute('aria-pressed'), 'true');
    assert.equal(await page.locator('#poe2-must-have-count').textContent(), '1');
    assert.match(await page.locator('#poe2-must-have-list').textContent(), /Iron Path/);
    assert.equal(await page.locator('#poe2-considered-count').textContent(), '1');
    assert.match(await page.locator('#poe2-considered-list').textContent(), /Brute Strength/);
    assert.equal(await page.locator('#poe2-character-name').inputValue(), 'Kept hero');
    assert.equal(await page.locator('#poe2-build-name').inputValue(), 'Kept build');
    assert.equal(await page.locator('#poe2-save-build-as-new').isVisible(), true);
});

test('a location import received while saved builds are busy reports and keeps its hash', async (t) => {
    const { browser, page } = await planner({ width: 1280, height: 800 }, { delayBuilds: true });
    t.after(() => browser.close());
    await page.waitForFunction(() => document.getElementById('poe2-saved-build-form').getAttribute('aria-busy') === 'true');

    const code = await page.evaluate(() => window.__poe2BuildCode.encodeBuildCode({
        class_id: 'warrior', ascendancy_id: null, tree_version: 'fixture',
        allocated_node_ids: ['target'], must_have_node_ids: [], considered_node_ids: [],
        character_name: '', build_name: '', inventory: [],
    }));
    await page.evaluate((value) => { window.location.hash = `build=${value}`; }, code);
    await page.waitForFunction(() => document.getElementById('poe2-share-status').classList.contains('is-error'));
    assert.match(await page.locator('#poe2-share-status').textContent(), /planner is busy with saved builds/i);
    assert.equal(await page.evaluate(() => window.location.hash), `#build=${code}`);

    await page.evaluate(() => window.__finishBuildList());
    await page.waitForFunction(() => document.getElementById('poe2-saved-build-form').getAttribute('aria-busy') === 'false');
});

test('legacy and malformed imports handle equipment safely on mobile', async (t) => {
    const { browser, page } = await planner({ width: 390, height: 844 });
    t.after(() => browser.close());

    const addBody = page.getByRole('button', { name: 'Add item to Body armour' });
    await addBody.focus();
    await page.keyboard.press('Enter');
    const bodyForm = page.locator('.poe2-inventory-form[data-slot="body_armour"]');
    await bodyForm.locator('[name="armour"]').fill('75');
    await bodyForm.getByRole('button', { name: 'Apply values' }).click();

    const legacy = await page.evaluate(() => window.__poe2BuildCode.encodeBuildCode({
        class_id: 'warrior',
        ascendancy_id: null,
        tree_version: 'fixture',
        allocated_node_ids: [],
        must_have_node_ids: [],
        considered_node_ids: [],
        character_name: '',
        build_name: '',
    }));
    await page.locator('summary').filter({ hasText: 'Share build' }).click();
    await page.locator('#poe2-import-code').fill(legacy);
    await page.locator('#poe2-import-build').click();
    await page.waitForFunction(() => !document.querySelector('.poe2-inventory-form[data-slot="body_armour"]'));
    assert.match(await page.locator('#poe2-inventory-comparison').textContent(), /No equipment entered/);
    assert.match(await page.locator('#poe2-inventory-comparison').textContent(), /No equipped main-hand weapon/);

    await addEquipment(page, 'Body armour', 'body_armour', { armour: 75 });
    const malformed = await page.evaluate(async () => {
        const payload = {
            v: 1, c: 'warrior', a: null, t: 'fixture', n: [], m: [], k: [],
            i: [{ slot: 'helmet' }],
        };
        const bytes = new TextEncoder().encode(JSON.stringify(payload));
        const compressed = new Uint8Array(await new Response(
            new Blob([bytes]).stream().pipeThrough(new CompressionStream('deflate-raw')),
        ).arrayBuffer());
        let binary = '';
        for (const byte of compressed) binary += String.fromCharCode(byte);
        return 'poe2b1.' + btoa(binary).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '');
    });
    await page.locator('#poe2-import-code').fill(malformed);
    await page.locator('#poe2-import-build').click();
    await page.waitForFunction(() => document.getElementById('poe2-share-status').classList.contains('is-error'));
    assert.match(await page.locator('#poe2-share-status').textContent(), /invalid inventory/i);
    assert.equal(await page.locator('.poe2-inventory-form[data-slot="body_armour"] [name="armour"]').inputValue(), '75');
    assert.deepEqual(await comparisonValues(page, 'Armour'), ['75', '75', '0']);

    const layout = await page.evaluate(() => ({
        overflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
        touchTargets: [...document.querySelectorAll('.poe2-inventory button')]
            .every((button) => button.getBoundingClientRect().height >= 44),
    }));
    assert.deepEqual(layout, { overflow: false, touchTargets: true });
});

async function chooseOption(page, selector, value) {
    await page.locator(selector).evaluate((select, next) => {
        select.value = next;
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }, value);
}

test('class and ascendancy changes keep choices, and the working build survives a reload', async (t) => {
    const first = await planner({ width: 1280, height: 800 }, { ascendancy: true });
    t.after(() => first.browser.close());
    const { page } = first;

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-node').click();
    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-must-have').click();

    await chooseOption(page, '#poe2-ascendancy', 'titan');
    assert.equal(await page.locator('#poe2-passive-total').textContent(), '1');
    assert.equal(await page.locator('#poe2-must-have-count').textContent(), '1');
    assert.equal(await page.locator('#poe2-find-route').isDisabled(), false);
    assert.match(await page.locator('#poe2-status').textContent(), /Your allocations and marked passives are kept/);
    assert.equal(await page.locator('.poe2-node[data-node-id="second"]').evaluate((node) => node.classList.contains('is-must-have')), true);

    await page.waitForFunction(() => JSON.parse(window.localStorage.getItem('poe2-planner-draft-v1') || 'null')?.ascendancy_id === 'titan');
    const draft = await page.evaluate(() => JSON.parse(window.localStorage.getItem('poe2-planner-draft-v1')));
    assert.deepEqual(draft.allocated_node_ids, ['target']);
    assert.deepEqual(draft.must_have_node_ids, ['second']);

    await chooseOption(page, '#poe2-class', 'ranger');
    assert.equal(await page.locator('#poe2-must-have-count').textContent(), '1');
    assert.equal(await page.locator('#poe2-find-route').isDisabled(), false);

    const second = await planner({ width: 1280, height: 800 }, { ascendancy: true, draft });
    t.after(() => second.browser.close());
    assert.match(await second.page.locator('#poe2-status').textContent(), /Picked up where you left off: 1 allocated passive, 1 must-have/);
    assert.equal(await second.page.locator('#poe2-class').inputValue(), 'warrior');
    assert.equal(await second.page.locator('#poe2-ascendancy').inputValue(), 'titan');
    assert.equal(await second.page.locator('#poe2-passive-total').textContent(), '1');
    assert.equal(await second.page.locator('#poe2-must-have-count').textContent(), '1');

    const broken = await planner({ width: 1280, height: 800 }, { draft: { class_id: 'gone', allocated_node_ids: [], must_have_node_ids: [], considered_node_ids: [] } });
    t.after(() => broken.browser.close());
    assert.equal(await broken.page.locator('#poe2-class').inputValue(), 'warrior');
    assert.equal(await broken.page.locator('#poe2-node-query').isDisabled(), false);
});

test('searching the same text again steps through every match', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());

    const search = async () => {
        await page.locator('#poe2-node-query').fill('r');
        await page.locator('#poe2-search').evaluate((form) => form.requestSubmit());
        return page.locator('#poe2-status').textContent();
    };
    assert.match(await search(), /^Found Warrior start \(1 of 3; press Find again for the next\)\.$/);
    assert.match(await search(), /^Found Brute Strength \(2 of 3/);
    assert.match(await search(), /^Found Iron Path \(3 of 3/);
    assert.match(await search(), /^Found Warrior start \(1 of 3/);
    await selectBySearch(page, 'Iron Path');
    assert.equal(await page.locator('#poe2-status').textContent(), 'Found Iron Path.');
});

test('every kind of edit is written to the browser draft as it is made', async (t) => {
    const { browser, page } = await planner();
    t.after(() => browser.close());

    const draftWhen = async (predicate, arg) => {
        await page.waitForFunction(`(${predicate})(JSON.parse(window.localStorage.getItem('poe2-planner-draft-v1') || 'null') || {}, ${JSON.stringify(arg ?? null)})`, null, { timeout: 3000 });
    };
    const ids = '(draft, want) => JSON.stringify([draft.allocated_node_ids, draft.must_have_node_ids, draft.considered_node_ids]) === JSON.stringify(want)';

    await selectBySearch(page, 'Brute Strength');
    await page.locator('#poe2-toggle-node').click();
    await draftWhen(ids, [['target'], [], []]);

    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-considered').click();
    await draftWhen(ids, [['target'], [], ['second']]);
    await page.locator('#poe2-toggle-must-have').click();
    await draftWhen(ids, [['target'], ['second'], []]);

    await queue(page, routeSuccess(['target', 'second']));
    await page.locator('#poe2-find-route').click();
    await draftWhen(ids, [['target', 'second'], ['second'], []]);

    await page.locator('#poe2-toggle-node').click();
    await draftWhen(ids, [['target'], ['second'], []]);

    await page.locator('#poe2-toggle-must-have').click();
    await draftWhen(ids, [['target'], [], []]);

    await page.locator('#poe2-reset').click();
    await draftWhen(ids, [[], [], []]);

    await page.locator('.poe2-section').first().evaluate((section) => { section.open = true; });
    await page.locator('#poe2-build-name').fill('Bleed axes');
    await draftWhen('(draft) => draft.build_name === "Bleed axes"');

    await chooseOption(page, '#poe2-class', 'ranger');
    await draftWhen('(draft) => draft.class_id === "ranger"');
});

test('Allocate on a node that is not adjacent yet adds the connecting path', async (t) => {
    // The fixture rejects "second" on its own, as the model rejects a node with no path to a start.
    const { browser, page } = await planner({ width: 1280, height: 800 }, { invalidAllocation: 'second' });
    t.after(() => browser.close());

    await selectBySearch(page, 'Iron Path');
    await page.locator('#poe2-toggle-node').click();
    assert.equal(await page.locator('#poe2-passive-total').textContent(), '2');
    assert.equal(await page.locator('#poe2-status').textContent(), 'Iron Path allocated with 1 connecting node added.');
});
