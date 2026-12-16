import test from 'node:test';
import assert from 'node:assert/strict';

let importCounter = 0;

class ClassList {
    constructor(element) {
        this.element = element;
        this.names = new Set();
    }

    add(...names) {
        names.forEach((name) => this.names.add(name));
        this.sync();
    }

    contains(name) {
        return this.names.has(name);
    }

    set(value) {
        this.names = new Set(String(value || '').split(/\s+/).filter(Boolean));
        this.sync();
    }

    sync() {
        this.element._className = Array.from(this.names).join(' ');
    }
}

class TestElement {
    constructor(tagName, ownerDocument) {
        this.tagName = tagName.toUpperCase();
        this.ownerDocument = ownerDocument;
        this.parentElement = null;
        this.children = [];
        this.dataset = {};
        this.style = {};
        this.attributes = new Map();
        this.listeners = new Map();
        this.classList = new ClassList(this);
        this._className = '';
        this._id = '';
        this.textContent = '';
        this.hidden = false;
        this.disabled = false;
        this.value = '';
        this.checked = false;
        this.placeholder = '';
        this.href = '';
        this.download = '';
        this.type = '';
        this.name = '';
    }

    set id(value) {
        this._id = String(value || '');
        if (this._id !== '') {
            this.ownerDocument?.registerElement(this);
        }
    }

    get id() {
        return this._id;
    }

    set className(value) {
        this.classList.set(value);
    }

    get className() {
        return this._className;
    }

    setAttribute(name, value) {
        const stringValue = String(value);
        this.attributes.set(name, stringValue);
        if (name === 'id') {
            this.id = stringValue;
        } else if (name === 'class') {
            this.className = stringValue;
        } else if (name.startsWith('data-')) {
            const key = name.slice(5).replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
            this.dataset[key] = stringValue;
        } else {
            this[name] = stringValue;
        }
    }

    getAttribute(name) {
        return this.attributes.get(name) || null;
    }

    removeAttribute(name) {
        this.attributes.delete(name);
        delete this[name];
    }

    append(...nodes) {
        nodes.forEach((node) => {
            if (!(node instanceof TestElement)) {
                return;
            }
            node.parentElement = this;
            this.children.push(node);
            if (node.id !== '') {
                this.ownerDocument?.registerElement(node);
            }
        });
    }

    appendChild(node) {
        this.append(node);
        return node;
    }

    insertBefore(node, referenceNode) {
        if (!(node instanceof TestElement)) {
            return null;
        }
        node.parentElement = this;
        const index = this.children.indexOf(referenceNode);
        if (index === -1) {
            this.children.push(node);
        } else {
            this.children.splice(index, 0, node);
        }
        if (node.id !== '') {
            this.ownerDocument?.registerElement(node);
        }
        return node;
    }

    replaceChildren(...nodes) {
        this.children.forEach((child) => {
            child.parentElement = null;
        });
        this.children = [];
        this.append(...nodes);
    }

    remove() {
        if (!this.parentElement) {
            return;
        }
        this.parentElement.children = this.parentElement.children.filter((child) => child !== this);
        this.parentElement = null;
    }

    addEventListener(type, listener, options = {}) {
        const listeners = this.listeners.get(type) || [];
        listeners.push({ listener, once: options?.once === true });
        this.listeners.set(type, listeners);
    }

    dispatchEvent(event) {
        event.target ||= this;
        event.currentTarget = this;
        event.defaultPrevented ||= false;
        event.preventDefault ||= () => {
            event.defaultPrevented = true;
        };
        event.stopImmediatePropagation ||= () => {
            event.immediatePropagationStopped = true;
        };

        const listeners = [...(this.listeners.get(event.type) || [])];
        listeners.forEach((entry) => {
            if (event.immediatePropagationStopped) {
                return;
            }
            entry.listener.call(this, event);
            if (entry.once) {
                this.listeners.set(event.type, (this.listeners.get(event.type) || []).filter((candidate) => candidate !== entry));
            }
        });
        return !event.defaultPrevented;
    }

    click() {
        this.ownerDocument?.clickedElements.push(this);
        this.dispatchEvent({ type: 'click', target: this });
    }

    focus() {
        this.ownerDocument.activeElement = this;
    }

    select() {}

    setSelectionRange() {}

    matches(selector) {
        if (selector === '*') {
            return true;
        }
        if (selector.startsWith('#')) {
            return this.id === selector.slice(1);
        }
        if (selector.startsWith('.')) {
            return this.classList.contains(selector.slice(1));
        }
        if (selector === '[data-chess-game]') {
            return Object.prototype.hasOwnProperty.call(this.dataset, 'chessGame');
        }
        if (selector.startsWith('[data-square="')) {
            return this.dataset.square === selector.slice(14, -2);
        }
        if (selector === 'button[data-promotion]') {
            return this.tagName === 'BUTTON' && typeof this.dataset.promotion === 'string';
        }
        if (selector === 'button') {
            return this.tagName === 'BUTTON';
        }
        if (selector === 'form.chess-new-game-form') {
            return this.tagName === 'FORM' && this.classList.contains('chess-new-game-form');
        }
        return this.tagName.toLowerCase() === selector.toLowerCase();
    }

    closest(selector) {
        let node = this;
        while (node) {
            if (node.matches(selector)) {
                return node;
            }
            node = node.parentElement;
        }
        return null;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }

    querySelectorAll(selector) {
        const matches = [];
        const visit = (node) => {
            node.children.forEach((child) => {
                if (child.matches(selector)) {
                    matches.push(child);
                }
                visit(child);
            });
        };
        visit(this);
        return matches;
    }
}

class TestDocument extends TestElement {
    constructor(url) {
        super('#document', null);
        this.ownerDocument = this;
        this.ids = new Map();
        this.readyState = 'loading';
        this.hidden = false;
        this.activeElement = null;
        this.clickedElements = [];
        this.body = new TestElement('body', this);
        this.location = new URL(url);
        this.append(this.body);
    }

    createElement(tagName) {
        return new TestElement(tagName, this);
    }

    registerElement(element) {
        this.ids.set(element.id, element);
    }

    getElementById(id) {
        return this.ids.get(id) || null;
    }

    querySelector(selector) {
        if (selector.startsWith('#')) {
            return this.getElementById(selector.slice(1));
        }
        return this.body.matches(selector) ? this.body : this.body.querySelector(selector);
    }

    contains(element) {
        return element === this.body || this.body.querySelectorAll('*').includes(element);
    }

    execCommand(command) {
        return command === 'copy';
    }
}

const appendElement = (parent, tagName, { id = '', className = '', dataset = {}, value = '', type = '', text = '' } = {}) => {
    const element = parent.ownerDocument.createElement(tagName);
    if (id !== '') {
        element.id = id;
    }
    if (className !== '') {
        element.className = className;
    }
    Object.entries(dataset).forEach(([key, dataValue]) => {
        element.dataset[key] = dataValue;
    });
    element.value = value;
    element.type = type;
    element.textContent = text;
    parent.append(element);
    return element;
};

const installBrowserGlobals = ({ url, fetchHandler }) => {
    const document = new TestDocument(url);
    const location = new URL(url);
    const objectUrls = [];
    const window = {
        document,
        location: {
            origin: location.origin,
            search: location.search,
            assign: (href) => {
                window.assignedLocation = href;
            },
        },
        isSecureContext: true,
        localStorage: new Map(),
        clearInterval: () => {},
        setInterval: () => 1,
        addEventListener: (...args) => document.addEventListener(...args),
        removeEventListener: () => {},
        crypto: { randomUUID: () => '11111111-1111-4111-8111-111111111111' },
        confirm: () => true,
        URL: {
            createObjectURL: (blob) => {
                const record = { url: `blob:test-${objectUrls.length + 1}`, blob, revoked: false };
                objectUrls.push(record);
                return record.url;
            },
            revokeObjectURL: (url) => {
                const record = objectUrls.find((candidate) => candidate.url === url);
                if (record) {
                    record.revoked = true;
                }
            },
        },
    };
    window.localStorage.getItem = window.localStorage.get.bind(window.localStorage);
    window.localStorage.setItem = window.localStorage.set.bind(window.localStorage);

    const calls = [];
    const fetch = async (resource, options = {}) => {
        calls.push({ resource: String(resource), options });
        const payload = await fetchHandler(String(resource), options);
        return {
            ok: payload.ok ?? true,
            status: payload.status ?? 200,
            text: async () => JSON.stringify(payload.body ?? { data: null }),
        };
    };

    Object.defineProperty(globalThis, 'document', { value: document, configurable: true });
    Object.defineProperty(globalThis, 'window', { value: window, configurable: true });
    Object.defineProperty(globalThis, 'HTMLElement', { value: TestElement, configurable: true });
    Object.defineProperty(globalThis, 'navigator', { value: { clipboard: { writeText: async () => {} } }, configurable: true });
    Object.defineProperty(globalThis, 'fetch', { value: fetch, configurable: true });
    Object.defineProperty(globalThis, 'Notification', { value: class Notification {}, configurable: true });
    globalThis.Notification.permission = 'denied';
    window.Notification = globalThis.Notification;

    return { document, window, calls, objectUrls };
};

const importFresh = (modulePath) => import(new URL(`${modulePath}?case=${importCounter++}`, import.meta.url).href);

const flushUntil = async (predicate) => {
    for (let attempt = 0; attempt < 40; attempt += 1) {
        if (predicate()) {
            return;
        }
        await Promise.resolve();
    }
    assert.ok(predicate(), 'expected async browser work to finish');
};

const submitEvent = () => ({ type: 'submit', defaultPrevented: false });
const clickEvent = (target) => ({ type: 'click', target, defaultPrevented: false });
const markedSquares = (document) => document.querySelectorAll('.chess-square-last-move')
    .map((square) => square.dataset.square)
    .sort();
const capturedPieceNames = (document, id) => document.getElementById(id)
    .querySelectorAll('img')
    .map((image) => image.alt);

const buildLobbyDom = (document) => {
    const root = appendElement(document.body, 'main', { dataset: { chessLobby: '' } });
    const form = appendElement(root, 'form', { id: 'chess-new-game-form', className: 'chess-form chess-new-game-form' });
    appendElement(form, 'select', { id: 'chess-game-mode', value: 'online' });
    appendElement(form, 'select', { id: 'chess-creator-color', value: 'white' });
    appendElement(form, 'button', { id: 'chess-new-game-button', type: 'submit' });
    appendElement(root, 'div', { id: 'chess-games-list' });
    appendElement(root, 'p', { id: 'chess-create-message' });
    appendElement(root, 'div', { id: 'chess-link-box' });
    appendElement(root, 'input', { id: 'chess-join-url' });
    appendElement(root, 'button', { id: 'chess-copy-link-button', type: 'button' });
    appendElement(root, 'a', { id: 'chess-open-game-link' });
    appendElement(root, 'div', { id: 'chess-rejoin-box' });
    appendElement(root, 'input', { id: 'chess-rejoin-url' });
    appendElement(root, 'button', { id: 'chess-copy-rejoin-button', type: 'button' });
    appendElement(root, 'a', { id: 'chess-open-rejoin-link' });
    const profile = appendElement(root, 'form', { id: 'chess-profile-form' });
    appendElement(profile, 'input', { id: 'chess-display-name' });
    appendElement(profile, 'button', { id: 'chess-save-name-button', type: 'submit' });
    appendElement(root, 'strong', { id: 'chess-current-name' });
    appendElement(root, 'p', { id: 'chess-profile-message' });
    appendElement(root, 'p', { id: 'chess-join-message' });
    appendElement(root, 'div', { id: 'chess-king-card' });
    appendElement(root, 'div', { id: 'chess-leaderboard-list' });
    return { form };
};

const gameId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
const uppercaseGameId = gameId.toUpperCase();

const gamePayload = (sideToMove = 'white') => ({
    id: gameId,
    status: 'active',
    current_ply: sideToMove === 'white' ? 0 : 1,
    viewer: { seat_color: 'white', controls_current_turn: sideToMove === 'white' },
    players: [
        { color: 'white', display_name: 'White player', viewer_controls_seat: true },
        { color: 'black', display_name: 'Black player' },
    ],
    position: {
        side_to_move: sideToMove,
        fen: sideToMove === 'white' ? '8/8/8/8/8/8/4P3/8 w - - 0 1' : '8/8/8/8/4P3/8/8/8 b - - 0 1',
    },
    rules_state: { status: 'active', result: '*' },
    result: '*',
    started_at: '2026-12-16T12:00:00Z',
    created_at: '2026-12-16T11:55:00Z',
    legal_moves: sideToMove === 'white' ? [{ from: 'e2', to: 'e4', uci: 'e2e4' }] : [],
});

const buildGameDom = (document) => {
    const root = appendElement(document.body, 'main', { dataset: { chessGame: '' } });
    appendElement(root, 'p', { id: 'chess-game-summary' });
    appendElement(root, 'p', { id: 'chess-game-error' });
    appendElement(root, 'span', { id: 'chess-turn-status' });
    appendElement(root, 'span', { id: 'chess-rule-status' });
    appendElement(root, 'span', { id: 'chess-control-status' });
    appendElement(root, 'button', { id: 'chess-takeback-button', type: 'button' });
    appendElement(root, 'button', { id: 'chess-resign-button', type: 'button' });
    appendElement(root, 'button', { id: 'chess-fullscreen-toggle', type: 'button' });
    appendElement(root, 'button', { id: 'chess-fullscreen-exit', type: 'button' });
    appendElement(root, 'div', { id: 'chess-board' });
    appendElement(root, 'p', { id: 'chess-board-message' });
    appendElement(root, 'dd', { id: 'chess-white-player' });
    appendElement(root, 'dd', { id: 'chess-black-player' });
    appendElement(root, 'dd', { id: 'chess-viewer-player' });
    const profile = appendElement(root, 'form', { id: 'chess-profile-form' });
    appendElement(profile, 'input', { id: 'chess-display-name' });
    appendElement(profile, 'button', { id: 'chess-save-name-button', type: 'submit' });
    appendElement(root, 'strong', { id: 'chess-current-name' });
    appendElement(root, 'input', { id: 'chess-move-notifications', type: 'checkbox' });
    appendElement(root, 'p', { id: 'chess-notification-message' });
    appendElement(root, 'p', { id: 'chess-profile-message' });
    const exportButton = appendElement(root, 'button', { id: 'chess-export-history-button', type: 'button', text: 'Export history (.pgn)' });
    exportButton.disabled = true;
    appendElement(root, 'p', { id: 'chess-export-history-message' });
    appendElement(root, 'div', { id: 'chess-captured-by-white' });
    appendElement(root, 'div', { id: 'chess-captured-by-black' });
    appendElement(root, 'div', { id: 'chess-move-list' });
    appendElement(root, 'div', { id: 'chess-promotion-dialog' });
    appendElement(root, 'div', { id: 'chess-promotion-options' });
    appendElement(root, 'button', { id: 'chess-promotion-cancel', type: 'button' });
};

test('chess browser boot flows and last-move highlighting', async () => {
{
    const { document, calls } = installBrowserGlobals({
        url: 'https://wowiekowie.com/chess/',
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile' && options.method === 'GET') {
                return { body: { data: { display_name: 'Browser guest' } } };
            }
            if (resource === '/api/v1/chess/games' && (options.method || 'GET') === 'GET') {
                return { body: { data: [] } };
            }
            if (resource === '/api/v1/chess/leaderboard' && (options.method || 'GET') === 'GET') {
                return { body: { data: [], meta: { king: null } } };
            }
            if (resource === '/api/v1/chess/games' && options.method === 'POST') {
                return { body: { data: gamePayload() } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/links` && options.method === 'POST') {
                return { body: { data: { link: { token: 'join-token' } } } };
            }
            throw new Error(`unexpected lobby request ${options.method || 'GET'} ${resource}`);
        },
    });
    const { form } = buildLobbyDom(document);

    await importFresh('../htdocs/assets/js/chess-index.js');

    const guardedSubmit = submitEvent();
    form.dispatchEvent(guardedSubmit);
    assert.equal(guardedSubmit.defaultPrevented, true, 'lobby guard prevents native form navigation before full initialization');

    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });
    await flushUntil(() => calls.some((call) => call.resource === '/api/v1/chess/games' && (call.options.method || 'GET') === 'GET'));

    const initializedSubmit = submitEvent();
    form.dispatchEvent(initializedSubmit);
    assert.equal(initializedSubmit.defaultPrevented, true, 'lobby submit handler prevents native form navigation after initialization');
    await flushUntil(() => calls.some((call) => call.resource === `/api/v1/chess/games/${gameId}/links` && call.options.method === 'POST'));

    assert.ok(calls.some((call) => call.resource === '/api/v1/chess/profile'), 'lobby loads guest profile through chess API');
    assert.ok(calls.some((call) => call.resource === '/api/v1/chess/leaderboard'), 'lobby loads the chess leaderboard through chess API');
    assert.ok(calls.some((call) => call.resource === '/api/v1/chess/games' && call.options.method === 'POST'), 'lobby creates games through chess API');
}

{
    const { document, calls } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${uppercaseGameId}`,
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile') {
                return { body: { data: { display_name: 'White player' } } };
            }
            if (resource === `/api/v1/chess/games/${gameId}` && (options.method || 'GET') === 'GET') {
                return { body: { data: gamePayload('white') } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && (options.method || 'GET') === 'GET') {
                return { body: { data: [] } };
            }
            throw new Error(`unexpected uppercase game request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });

    await flushUntil(() => calls.some((call) => call.resource === `/api/v1/chess/games/${gameId}/moves` && (call.options.method || 'GET') === 'GET'));
    assert.ok(calls.some((call) => call.resource === `/api/v1/chess/games/${gameId}` && (call.options.method || 'GET') === 'GET'), 'uppercase canonical game id is normalized before game state request');
    assert.ok(!calls.some((call) => call.resource.includes(uppercaseGameId)), 'uppercase canonical game id is not used in chess API requests');
}

{
    const malformedGameId = 'a'.repeat(36);
    const { document, calls } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${malformedGameId}`,
        fetchHandler: async (resource, options) => {
            throw new Error(`unexpected malformed game request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });
    await Promise.resolve();

    assert.equal(document.getElementById('chess-game-error').textContent, 'Open a chess game with a valid game id.', 'malformed game id renders the local invalid-game message');
    assert.equal(document.getElementById('chess-board-message').textContent, 'Open a chess game with a valid game id.', 'malformed game id exposes the invalid-game message to board status');
    assert.equal(calls.length, 0, 'malformed 36-character hex-only game id does not call chess API endpoints during boot');
}

{
    let moveSubmitted = false;
    const { document, calls } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${gameId}`,
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile') {
                return { body: { data: { display_name: 'White player' } } };
            }
            if (resource === `/api/v1/chess/games/${gameId}` && (options.method || 'GET') === 'GET') {
                return { body: { data: gamePayload('white') } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && (options.method || 'GET') === 'GET') {
                return { body: { data: moveSubmitted ? [{ ply: 1, uci: 'e2e4' }] : [] } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && options.method === 'POST') {
                moveSubmitted = true;
                return { body: { data: gamePayload('black') } };
            }
            throw new Error(`unexpected game request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });

    await flushUntil(() => calls.some((call) => call.resource === `/api/v1/chess/games/${gameId}/moves` && (call.options.method || 'GET') === 'GET'));
    assert.ok(calls.some((call) => call.resource === `/api/v1/chess/games/${gameId}` && (call.options.method || 'GET') === 'GET'), 'game boot loads game state through chess API');

    await flushUntil(() => {
        const fromSquare = document.querySelector('[data-square="e2"]');
        const toSquare = document.querySelector('[data-square="e4"]');
        return fromSquare && toSquare && fromSquare.disabled === false;
    });

    const board = document.getElementById('chess-board');
    const moveListGetCountBeforeMove = calls.filter((call) => call.resource === `/api/v1/chess/games/${gameId}/moves` && (call.options.method || 'GET') === 'GET').length;
    board.dispatchEvent(clickEvent(document.querySelector('[data-square="e2"]')));
    board.dispatchEvent(clickEvent(document.querySelector('[data-square="e4"]')));

    await flushUntil(() => calls.some((call) => call.resource === `/api/v1/chess/games/${gameId}/moves` && call.options.method === 'POST'));
    await flushUntil(() => calls.filter((call) => call.resource === `/api/v1/chess/games/${gameId}/moves` && (call.options.method || 'GET') === 'GET').length > moveListGetCountBeforeMove
        && markedSquares(document).join(',') === 'e2,e4');
    assert.ok(calls.filter((call) => call.resource === `/api/v1/chess/games/${gameId}/moves` && (call.options.method || 'GET') === 'GET').length >= 2, 'move submit refreshes move list through chess API');
    assert.deepEqual(markedSquares(document), ['e2', 'e4'], 'successful local submission highlights the committed move');
}

{
    const gameSnapshots = [
        { ...gamePayload('white'), current_ply: 2 },
        { ...gamePayload('white'), current_ply: 3 },
        { ...gamePayload('white'), current_ply: 0 },
    ];
    const historySnapshots = [
        [
            { ply: 1, uci: 'e7e5' },
            { ply: 2, uci: 'g8f6' },
            { ply: 3, uci: 'd7d5' },
        ],
        [
            { ply: 1, uci: 'e7e5' },
            { ply: 2, uci: 'g8f6' },
            { ply: 3, uci: 'a7a8q' },
        ],
        [],
    ];
    let gameRequestCount = 0;
    let activeSnapshot = 0;

    const { document } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${gameId}`,
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile') {
                return { body: { data: { display_name: 'White player' } } };
            }
            if (resource === `/api/v1/chess/games/${gameId}` && (options.method || 'GET') === 'GET') {
                activeSnapshot = Math.min(gameRequestCount, gameSnapshots.length - 1);
                gameRequestCount += 1;
                return { body: { data: gameSnapshots[activeSnapshot] } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && (options.method || 'GET') === 'GET') {
                return { body: { data: historySnapshots[activeSnapshot] } };
            }
            throw new Error(`unexpected last-move request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });

    await flushUntil(() => markedSquares(document).join(',') === 'f6,g8');
    assert.deepEqual(markedSquares(document), ['f6', 'g8'], 'initial board highlights the move matching the displayed current ply rather than a later history entry');
    assert.equal(markedSquares(document).every((square) => document.querySelector(`[data-square="${square}"]`).disabled), true, 'last-move highlights remain on disabled light and dark squares');

    const board = document.getElementById('chess-board');
    board.dispatchEvent(clickEvent(document.querySelector('[data-square="e2"]')));
    assert.equal(document.querySelector('[data-square="e2"]').classList.contains('chess-square-selected'), true, 'piece selection remains distinguishable from last-move highlighting');
    assert.deepEqual(markedSquares(document), ['f6', 'g8'], 'selecting a piece preserves the last-move highlight');
    board.dispatchEvent(clickEvent(document.querySelector('[data-square="e2"]')));
    assert.deepEqual(markedSquares(document), ['f6', 'g8'], 'deselecting a piece preserves the last-move highlight');

    document.dispatchEvent({ type: 'visibilitychange' });
    await flushUntil(() => markedSquares(document).join(',') === 'a7,a8');
    assert.deepEqual(markedSquares(document), ['a7', 'a8'], 'a committed promotion update replaces the previous highlight with its UCI origin and destination');

    document.dispatchEvent({ type: 'visibilitychange' });
    await flushUntil(() => markedSquares(document).length === 0);
    assert.deepEqual(markedSquares(document), [], 'returning to an unplayed position removes all last-move highlights');
}

{
    const captureFens = [
        'r1bqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR b KQkq - 0 1',
        'r1bqkbnr/pppppppp/8/8/8/8/PPPP1PPP/RNBQKBNR w KQkq - 0 2',
        'r1bqkbnr/pppppppp/8/8/8/8/QPPP1PPP/RNBQKBNR b KQkq - 0 2',
        'r1bqkbnr/qppppppp/8/8/8/8/QPPP1PPP/1NBQKBNR w KQkq - 0 3',
        'r2qkbnr/qppppppp/8/8/8/8/QPPP1PPP/1NBQKBNR b KQkq - 0 3',
    ];
    const allMoves = [
        { ply: 1, uci: 'c4b5', position_fen: captureFens[0] },
        { ply: 2, uci: 'd4e3', position_fen: captureFens[1] },
        { ply: 3, uci: 'a7a8q', position_fen: captureFens[2] },
        { ply: 4, uci: 'a2a1q', position_fen: captureFens[3] },
        { ply: 5, uci: 'b5c6', position_fen: captureFens[4] },
    ];
    const gameSnapshots = [
        { ...gamePayload('black'), current_ply: 1 },
        { ...gamePayload('white'), current_ply: 2 },
        { ...gamePayload('white'), current_ply: 4 },
        { ...gamePayload('white'), current_ply: 4 },
        { ...gamePayload('black'), current_ply: 3 },
    ];
    const historySnapshots = [
        allMoves,
        allMoves,
        allMoves,
        allMoves,
        allMoves.slice(0, 3),
    ];
    let gameRequestCount = 0;
    let activeSnapshot = 0;

    const { document } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${gameId}`,
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile') {
                return { body: { data: { display_name: 'White player' } } };
            }
            if (resource === `/api/v1/chess/games/${gameId}` && (options.method || 'GET') === 'GET') {
                activeSnapshot = Math.min(gameRequestCount, gameSnapshots.length - 1);
                gameRequestCount += 1;
                return { body: { data: gameSnapshots[activeSnapshot] } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && (options.method || 'GET') === 'GET') {
                return { body: { data: historySnapshots[activeSnapshot] } };
            }
            throw new Error(`unexpected captured-pieces request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });

    await flushUntil(() => capturedPieceNames(document, 'chess-captured-by-white').length === 1);
    assert.deepEqual(capturedPieceNames(document, 'chess-captured-by-white'), ['black knight'], 'an ordinary capture renders the taken black piece for White and ignores history beyond current ply');
    assert.equal(document.getElementById('chess-captured-by-white').querySelector('img').src, '/assets/chess/black-knight.png', 'captured piece uses the matching existing asset');
    assert.equal(document.getElementById('chess-captured-by-black').querySelector('p').textContent, 'None yet', 'a side with no captures keeps its empty state');

    document.dispatchEvent({ type: 'visibilitychange' });
    await flushUntil(() => capturedPieceNames(document, 'chess-captured-by-black').length === 1);
    assert.deepEqual(capturedPieceNames(document, 'chess-captured-by-black'), ['white pawn'], 'an en passant position count drop renders the captured pawn');

    document.dispatchEvent({ type: 'visibilitychange' });
    await flushUntil(() => capturedPieceNames(document, 'chess-captured-by-black').length === 2);
    assert.deepEqual(capturedPieceNames(document, 'chess-captured-by-white'), ['black knight'], 'a non-capturing promotion does not look like a captured pawn');
    assert.deepEqual(capturedPieceNames(document, 'chess-captured-by-black'), ['white pawn', 'white rook'], 'a capturing promotion adds only the taken piece in capture order');

    document.dispatchEvent({ type: 'visibilitychange' });
    await flushUntil(() => gameRequestCount >= 4 && !Object.prototype.hasOwnProperty.call(document.querySelector('[data-chess-game]').dataset, 'loading'));
    assert.deepEqual(capturedPieceNames(document, 'chess-captured-by-black'), ['white pawn', 'white rook'], 'repeated refreshes recompute captures without duplication');

    document.dispatchEvent({ type: 'visibilitychange' });
    await flushUntil(() => capturedPieceNames(document, 'chess-captured-by-black').length === 1);
    assert.deepEqual(capturedPieceNames(document, 'chess-captured-by-black'), ['white pawn'], 'a takeback refresh removes the undone capture');
}
});


test('chess history export downloads loaded empty games with escaped public PGN tags', async () => {
    const loadedGame = {
        ...gamePayload('white'),
        status: 'completed',
        current_ply: 0,
        result: '1-0',
        started_at: '2026-12-15T20:30:00Z',
        viewer: { seat_color: null, controls_current_turn: false },
        players: [
            { color: 'white', display_name: 'Alice "Ace" \\ Alpha' },
            { color: 'black', display_name: '' },
        ],
        rules_state: { status: 'checkmate', result: '1-0' },
        legal_moves: [],
    };
    const { document, objectUrls } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${gameId}&viewer=private-query-value`,
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile') {
                return { body: { data: { display_name: 'Spectator profile' } } };
            }
            if (resource === `/api/v1/chess/games/${gameId}` && (options.method || 'GET') === 'GET') {
                return { body: { data: loadedGame } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && (options.method || 'GET') === 'GET') {
                return { body: { data: [] } };
            }
            throw new Error(`unexpected empty-export request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    const exportButton = document.getElementById('chess-export-history-button');
    assert.equal(exportButton.disabled, true, 'history export is unavailable before the game and history load succeeds');

    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });
    await flushUntil(() => exportButton.disabled === false);

    exportButton.dispatchEvent(clickEvent(exportButton));
    assert.equal(objectUrls.length, 1, 'loaded empty game creates one PGN object URL');
    assert.equal(document.clickedElements.length, 1, 'loaded empty game activates one temporary download link');

    const link = document.clickedElements[0];
    const pgn = await objectUrls[0].blob.text();
    assert.equal(link.download, `chess-${gameId}.pgn`, 'PGN filename is game-specific and contains only safe game-id characters');
    assert.equal(objectUrls[0].blob.type, 'application/x-chess-pgn;charset=utf-8', 'PGN download uses the chess PGN MIME type');
    assert.equal((pgn.match(/^\[/gm) || []).length, 7, 'PGN includes the standard seven-tag roster');
    assert.ok(pgn.includes('[Date "2026.12.15"]'), 'PGN date is derived from public game metadata');
    assert.ok(pgn.includes('[White "Alice \\"Ace\\" \\\\ Alpha"]'), 'PGN tag quotes and backslashes are escaped safely');
    assert.ok(pgn.includes('[Black "?"]'), 'missing public player names use a sensible PGN placeholder');
    assert.ok(pgn.includes('[Result "1-0"]'), 'PGN Result tag uses the loaded game result');
    assert.ok(pgn.endsWith('\n\n1-0\n'), 'an empty loaded game exports its matching result marker without invented moves');
    assert.equal(pgn.includes('private-query-value'), false, 'PGN excludes URL query and viewer-specific details');
    assert.equal(objectUrls[0].revoked, true, 'PGN object URL is revoked after the download is started');
    assert.equal(link.parentElement, null, 'temporary PGN download link is removed after use');
    assert.equal(document.getElementById('chess-export-history-message').dataset.tone, 'success', 'successful download is reported through the accessible history status');
});

test('chess history export uses the latest SAN history after an accepted takeback', async () => {
    const initialGame = {
        ...gamePayload('white'),
        current_ply: 4,
        takeback: { requested_by_color: 'black' },
    };
    const takenBackGame = {
        ...gamePayload('white'),
        current_ply: 3,
        takeback: { pending: false, requested_by_color: null },
    };
    const initialHistory = [
        { ply: 3, san: 'Nf3', uci: 'g1f3' },
        { ply: 1, san: 'e4', uci: 'e2e4' },
        { ply: 4, san: 'O-O', uci: 'e8g8' },
        { ply: 2, san: 'c5', uci: 'c7c5' },
    ];
    const takenBackHistory = [
        { ply: 3, san: 'e8=Q#', uci: 'e7e8q' },
        { ply: 1, san: 'e4', uci: 'e2e4' },
        { ply: 2, san: 'c5', uci: 'c7c5' },
    ];
    let takebackAccepted = false;
    let historyRequestCount = 0;
    const { document, objectUrls } = installBrowserGlobals({
        url: `https://wowiekowie.com/chess/game.php?id=${gameId}`,
        fetchHandler: async (resource, options) => {
            if (resource === '/api/v1/chess/profile') {
                return { body: { data: { display_name: 'White player' } } };
            }
            if (resource === `/api/v1/chess/games/${gameId}` && (options.method || 'GET') === 'GET') {
                return { body: { data: initialGame } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/takeback` && options.method === 'POST') {
                takebackAccepted = true;
                return { body: { data: takenBackGame } };
            }
            if (resource === `/api/v1/chess/games/${gameId}/moves` && (options.method || 'GET') === 'GET') {
                historyRequestCount += 1;
                return { body: { data: takebackAccepted ? takenBackHistory : initialHistory } };
            }
            throw new Error(`unexpected takeback-export request ${options.method || 'GET'} ${resource}`);
        },
    });
    buildGameDom(document);

    await importFresh('../htdocs/assets/js/chess-game.js');
    document.readyState = 'interactive';
    document.dispatchEvent({ type: 'DOMContentLoaded' });

    const exportButton = document.getElementById('chess-export-history-button');
    await flushUntil(() => exportButton.disabled === false && document.getElementById('chess-takeback-button').dataset.action === 'accept');
    exportButton.dispatchEvent(clickEvent(exportButton));
    const originalPgn = await objectUrls[0].blob.text();
    assert.ok(originalPgn.endsWith('\n\n1. e4 c5 2. Nf3 O-O *\n'), 'initial export sorts plies and preserves SAN notation verbatim');

    document.getElementById('chess-takeback-button').dispatchEvent(clickEvent(document.getElementById('chess-takeback-button')));
    await flushUntil(() => historyRequestCount >= 2 && document.getElementById('chess-move-list').children.length === 3);

    exportButton.dispatchEvent(clickEvent(exportButton));
    const updatedPgn = await objectUrls[1].blob.text();
    assert.ok(updatedPgn.endsWith('\n\n1. e4 c5 2. e8=Q# *\n'), 'post-takeback export uses replacement history and retains the final unpaired white move');
    assert.equal(updatedPgn.includes('Nf3'), false, 'post-takeback export does not retain removed history');
    assert.equal(updatedPgn.includes('O-O'), false, 'post-takeback export does not retain a removed castling move');
    assert.equal(objectUrls.every((record) => record.revoked), true, 'every refreshed-history PGN object URL is revoked');
    assert.equal(document.clickedElements.every((link) => link.parentElement === null), true, 'every refreshed-history temporary link is removed');
});
