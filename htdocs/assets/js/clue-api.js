const JSON_HEADERS = Object.freeze({
    Accept: 'application/json',
    'Content-Type': 'application/json',
});
const STORAGE_PREFIX = 'wowie.clue.links.';

export class ClueApiError extends Error {
    /** @param {{status?: number, code?: string, message?: string, details?: unknown}} [options] */
    constructor({ status = 0, code = 'request_failed', message = 'The Clue request failed.', details = null } = {}) {
        super(message);
        this.name = 'ClueApiError';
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
        throw new ClueApiError({
            status: response.status,
            code: 'invalid_json',
            message: 'The Clue API returned an invalid response.',
        });
    }
};

/** @param {unknown} payload */
const unwrapData = (payload) => payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')
    ? /** @type {{data: unknown}} */ (payload).data
    : payload;

/** @param {string} id */
export const gameHref = (id) => `/clue/game.php?game=${encodeURIComponent(id)}`;

/** @param {string} id @param {string} token */
export const rejoinHref = (id, token) => `${gameHref(id)}&rejoin=${encodeURIComponent(token)}`;

const currentOrigin = () => {
    if (typeof window !== 'undefined' && window.location?.origin) return window.location.origin;
    if (typeof location !== 'undefined' && location.origin) return location.origin;
    return 'http://localhost';
};

/**
 * @param {unknown} value
 * @param {'invite'|'rejoin'} kind
 * @returns {{token: string, gameId: string|null}}
 */
export const parseClueLink = (value, kind) => {
    const input = typeof value === 'string' ? value.trim() : '';
    if (input === '') throw new Error(`Enter a Clue ${kind} link or token.`);

    const origin = currentOrigin();
    const isLink = /^[a-z][a-z\d+.-]*:/i.test(input) || input.startsWith('/') || input.startsWith('//') || input.includes('?') || input.includes('#');
    if (!isLink) {
        if (/\s/.test(input)) throw new Error(`Enter a valid Clue ${kind} token.`);
        return { token: input, gameId: null };
    }

    let url;
    try {
        url = new URL(input, origin);
    } catch (_error) {
        throw new Error(`Enter a valid Clue ${kind} link or token.`);
    }
    if (url.origin !== origin || url.pathname !== '/clue/game.php') {
        throw new Error('Paste a Clue game link from this site.');
    }
    const token = url.searchParams.get(kind) || '';
    const gameId = url.searchParams.get('game') || '';
    if (token === '') throw new Error(`That Clue link is missing its ${kind} token.`);
    if (gameId === '') throw new Error('That Clue link is missing its game id.');
    return { token, gameId };
};

/** @param {string} id */
export const loadClueLinks = (id) => {
    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        if (!storage) return {};
        const parsed = JSON.parse(storage.getItem(`${STORAGE_PREFIX}${id}`) || '{}');
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return {};
        const links = /** @type {{play_url?: unknown, spectate_url?: unknown, rejoin_token?: unknown}} */ (parsed);
        return {
            ...(typeof links.play_url === 'string' ? { play_url: links.play_url } : {}),
            ...(typeof links.spectate_url === 'string' ? { spectate_url: links.spectate_url } : {}),
            ...(typeof links.rejoin_token === 'string' ? { rejoin_token: links.rejoin_token } : {}),
        };
    } catch (_error) {
        return {};
    }
};

/** @param {string} id @param {unknown} bundle */
export const saveClueLinks = (id, bundle) => {
    try {
        const storage = typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage;
        if (!storage || !bundle || typeof bundle !== 'object') return;
        const value = /** @type {{play_url?: unknown, spectate_url?: unknown, rejoin_token?: unknown}} */ (bundle);
        const saved = loadClueLinks(id);
        if (typeof value.play_url === 'string' && value.play_url !== '') saved.play_url = value.play_url;
        if (typeof value.spectate_url === 'string' && value.spectate_url !== '') saved.spectate_url = value.spectate_url;
        if (typeof value.rejoin_token === 'string' && value.rejoin_token !== '') saved.rejoin_token = value.rejoin_token;
        storage.setItem(`${STORAGE_PREFIX}${id}`, JSON.stringify(saved));
    } catch (_error) {
        // Private browsing and storage policies must not block play.
    }
};

export class ClueApi {
    /** @param {string} [baseUrl] */
    constructor(baseUrl = '/api/v1/clue') {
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
            throw new ClueApiError({
                code: 'network_error',
                message: error instanceof Error && error.message !== '' ? error.message : 'The Clue request could not reach the server.',
            });
        }

        const payload = await parseJson(response);
        if (!response.ok) {
            const errorPayload = payload && typeof payload === 'object'
                ? /** @type {{error?: unknown, code?: unknown, message?: unknown, details?: unknown}} */ (payload)
                : {};
            const nested = errorPayload.error && typeof errorPayload.error === 'object'
                ? /** @type {{code?: unknown, message?: unknown, details?: unknown}} */ (errorPayload.error)
                : null;
            throw new ClueApiError({
                status: response.status,
                code: typeof errorPayload.error === 'string'
                    ? errorPayload.error
                    : typeof errorPayload.code === 'string'
                        ? errorPayload.code
                        : typeof nested?.code === 'string' ? nested.code : 'request_failed',
                message: typeof errorPayload.message === 'string'
                    ? errorPayload.message
                    : typeof nested?.message === 'string' ? nested.message : 'The Clue request failed.',
                details: errorPayload.details ?? nested?.details ?? null,
            });
        }
        return unwrapData(payload);
    }

    async definition() { return this.request('/definition'); }
    async profile() { return this.request('/profile'); }
    /** @param {string} displayName */
    async updateProfile(displayName) { return this.request('/profile', { method: 'PATCH', body: { display_name: displayName } }); }
    async listGames() { return this.request('/games'); }
    /** @param {{max_players: number, suspect: string}} input */
    async createGame({ max_players, suspect }) {
        return this.request('/games', { method: 'POST', body: { max_players, suspect } });
    }
    /** @param {string} id @param {number|null} [sinceVersion] */
    async game(id, sinceVersion = null) {
        const query = sinceVersion === null ? '' : `?${new URLSearchParams({ since_version: String(sinceVersion) })}`;
        return this.request(`/games/${encodeURIComponent(id)}${query}`);
    }
    /** @param {string} token @param {string} suspect */
    async claimLink(token, suspect) { return this.request('/links/claim', { method: 'POST', body: { token, suspect } }); }
    /** @param {string} token @param {string|null} [gameId] */
    async rejoin(token, gameId = null) {
        return this.request('/rejoin', { method: 'POST', body: gameId === null ? { token } : { token, game_id: gameId } });
    }
    /** @param {string} id @param {{expires_in_seconds?: number}} [options] */
    async createLink(id, options = {}) { return this.request(`/games/${encodeURIComponent(id)}/links`, { method: 'POST', body: options }); }
    /** @param {string} id @param {Record<string, unknown>} input */
    async action(id, input) { return this.request(`/games/${encodeURIComponent(id)}/actions`, { method: 'POST', body: input }); }
}
