const JSON_HEADERS = Object.freeze({ Accept: 'application/json', 'Content-Type': 'application/json' });
const STORAGE_PREFIX = 'wowie.hearthmere.links.';

export class HearthmereApiError extends Error {
    /** @param {{status?: number, code?: string, message?: string, details?: unknown}} [options] */
    constructor({ status = 0, code = 'request_failed', message = 'The Hearthmere request failed.', details = null } = {}) {
        super(message);
        this.name = 'HearthmereApiError';
        this.status = status;
        this.code = code;
        this.details = details;
    }
}

/** @param {Response} response */
const parseJson = async (response) => {
    const text = await response.text();
    if (text === '') return null;
    try {
        return JSON.parse(text);
    } catch (_error) {
        throw new HearthmereApiError({ status: response.status, code: 'invalid_json', message: 'The Hearthmere API returned an invalid response.' });
    }
};

/** @param {unknown} payload */
const unwrapData = (payload) => payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')
    ? /** @type {{data: unknown}} */ (payload).data
    : payload;

const currentOrigin = () => {
    if (typeof window !== 'undefined' && window.location?.origin) return window.location.origin;
    if (typeof location !== 'undefined' && location.origin) return location.origin;
    return 'http://localhost';
};

/** @param {unknown} value @returns {{gameId: string, invite: string|null, rejoin: string|null}|null} */
export const parseHearthmereLink = (value) => {
    const input = typeof value === 'string' ? value.trim() : '';
    if (input === '') return null;
    let url;
    try {
        url = new URL(input, currentOrigin());
    } catch (_error) {
        return null;
    }
    if (url.origin !== currentOrigin() || url.pathname !== '/hearthmere/game.php') return null;
    const gameId = url.searchParams.get('game');
    const invite = url.searchParams.get('invite');
    const rejoin = url.searchParams.get('rejoin');
    if (!gameId) return null;
    return { gameId, invite, rejoin };
};

/** @param {string} gameId @param {string} token */
export const rejoinUrl = (gameId, token) => `/hearthmere/game.php?game=${encodeURIComponent(gameId)}&rejoin=${encodeURIComponent(token)}`;

/** @param {string} gameId @returns {{play_url?: string, rejoin_token?: string}} */
export const loadLinks = (gameId) => {
    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        if (!storage) return {};
        const parsed = JSON.parse(storage.getItem(`${STORAGE_PREFIX}${gameId}`) || '{}');
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return {};
        const value = /** @type {{play_url?: unknown, rejoin_token?: unknown}} */ (parsed);
        return {
            ...(typeof value.play_url === 'string' ? { play_url: value.play_url } : {}),
            ...(typeof value.rejoin_token === 'string' ? { rejoin_token: value.rejoin_token } : {}),
        };
    } catch (_error) {
        return {};
    }
};

/** @param {string} gameId @param {unknown} links */
export const saveLinks = (gameId, links) => {
    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        if (!storage || !links || typeof links !== 'object') return;
        const value = /** @type {{play_url?: unknown, rejoin_token?: unknown}} */ (links);
        const saved = loadLinks(gameId);
        if (typeof value.play_url === 'string' && value.play_url !== '') saved.play_url = value.play_url;
        if (typeof value.rejoin_token === 'string' && value.rejoin_token !== '') saved.rejoin_token = value.rejoin_token;
        storage.setItem(`${STORAGE_PREFIX}${gameId}`, JSON.stringify(saved));
    } catch (_error) {
        // Storage policies must never prevent play.
    }
};

export class HearthmereApi {
    /** @param {string} [baseUrl] */
    constructor(baseUrl = '/api/v1/hearthmere') {
        this.baseUrl = baseUrl.replace(/\/$/, '');
    }

    /** @param {string} path @param {{method?: string, body?: unknown}} [requestOptions] @returns {Promise<any>} */
    async request(path, { method = 'GET', body } = {}) {
        /** @type {RequestInit} */
        const options = { method, credentials: 'include', headers: JSON_HEADERS };
        if (body !== undefined) options.body = JSON.stringify(body);
        /** @type {Response} */
        let response;
        try {
            response = await fetch(`${this.baseUrl}${path}`, options);
        } catch (error) {
            throw new HearthmereApiError({
                code: 'network_error',
                message: error instanceof Error && error.message !== '' ? error.message : 'The Hearthmere request could not reach the server.',
            });
        }
        const payload = await parseJson(response);
        if (!response.ok) {
            const outer = payload && typeof payload === 'object'
                ? /** @type {{error?: unknown, code?: unknown, message?: unknown, details?: unknown}} */ (payload)
                : {};
            const nested = outer.error && typeof outer.error === 'object'
                ? /** @type {{code?: unknown, message?: unknown, details?: unknown}} */ (outer.error)
                : null;
            throw new HearthmereApiError({
                status: response.status,
                code: typeof outer.error === 'string' ? outer.error : typeof outer.code === 'string' ? outer.code : typeof nested?.code === 'string' ? nested.code : 'request_failed',
                message: typeof outer.message === 'string' ? outer.message : typeof nested?.message === 'string' ? nested.message : 'The Hearthmere request failed.',
                details: outer.details ?? nested?.details ?? null,
            });
        }
        return unwrapData(payload);
    }

    listGames() { return this.request('/games'); }
    /** @param {number} maxPlayers */
    createGame(maxPlayers) { return this.request('/games', { method: 'POST', body: { max_players: maxPlayers } }); }
    profile() { return this.request('/profile'); }
    /** @param {string} displayName */
    saveProfile(displayName) { return this.request('/profile', { method: 'PATCH', body: { display_name: displayName } }); }
    /** @param {string} token */
    claimLink(token) { return this.request('/links/claim', { method: 'POST', body: { token } }); }
    /** @param {string} token */
    rejoin(token) { return this.request('/rejoin', { method: 'POST', body: { token } }); }
    /** @param {string} gameId */
    createLink(gameId) { return this.request(`/games/${encodeURIComponent(gameId)}/links`, { method: 'POST' }); }
    /** @param {string} gameId @param {number|null} [sinceVersion] */
    game(gameId, sinceVersion = null) {
        const query = sinceVersion === null ? '' : `?${new URLSearchParams({ since_version: String(sinceVersion) })}`;
        return this.request(`/games/${encodeURIComponent(gameId)}${query}`);
    }
    /** @param {string} gameId @param {Record<string, unknown>} input */
    action(gameId, input) { return this.request(`/games/${encodeURIComponent(gameId)}/actions`, { method: 'POST', body: input }); }
}
