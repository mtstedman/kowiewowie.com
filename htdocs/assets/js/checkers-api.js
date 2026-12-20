const API_ROOT = '/api/v1/checkers';

export class CheckersApiError extends Error {
    /**
     * @param {{status?: number, error?: string, message?: string, details?: unknown}} [options]
     */
    constructor({ status = 0, error = 'request_failed', message = 'The checkers request failed.', details = null } = {}) {
        super(message);
        this.name = 'CheckersApiError';
        this.status = status;
        this.error = error;
        this.details = details;
    }
}

const JSON_HEADERS = Object.freeze({
    Accept: 'application/json',
    'Content-Type': 'application/json',
});

/** @param {Record<string, unknown>} params */
const buildQuery = (params) => {
    const query = new URLSearchParams();
    Object.entries(params).forEach(([key, value]) => {
        if (value !== undefined && value !== null && value !== '') {
            query.set(key, String(value));
        }
    });
    const serialized = query.toString();
    return serialized === '' ? '' : `?${serialized}`;
};

/** @param {Response} response */
const parseJson = async (response) => {
    const text = await response.text();
    if (text === '') {
        return null;
    }

    try {
        return JSON.parse(text);
    } catch (_error) {
        throw new CheckersApiError({
            status: response.status,
            error: 'invalid_json',
            message: 'The checkers API returned an invalid response.',
        });
    }
};

/** @param {unknown} payload */
const unwrapData = (payload) => {
    if (payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')) {
        return /** @type {{data: unknown}} */ (payload).data;
    }
    return payload;
};

export class CheckersApi {
    /**
     * @param {string} path
     * @param {{method?: string, body?: unknown}} [requestOptions]
     * @returns {Promise<any>}
     */
    async request(path, { method = 'GET', body } = {}) {
        /** @type {RequestInit} */
        const options = {
            method,
            credentials: 'same-origin',
            headers: JSON_HEADERS,
        };
        if (body !== undefined) {
            options.body = JSON.stringify(body);
        }

        const response = await fetch(`${API_ROOT}${path}`, options);
        const payload = await parseJson(response);
        if (!response.ok) {
            const errorPayload = payload && typeof payload === 'object'
                ? /** @type {{error?: unknown, message?: unknown, details?: unknown}} */ (payload)
                : {};
            throw new CheckersApiError({
                status: response.status,
                error: typeof errorPayload.error === 'string' ? errorPayload.error : 'request_failed',
                message: typeof errorPayload.message === 'string' ? errorPayload.message : 'The checkers request failed.',
                details: errorPayload.details ?? null,
            });
        }
        return unwrapData(payload);
    }

    listGames() {
        return this.request(`/games${buildQuery({ limit: 50, offset: 0 })}`);
    }

    /** @param {{creatorColor: 'black'|'red'|'random'}} options */
    createGame({ creatorColor }) {
        return this.request('/games', {
            method: 'POST',
            body: { creator_color: creatorColor },
        });
    }

    /** @param {string} id @param {{sinceVersion?: number}} [options] */
    getGame(id, { sinceVersion } = {}) {
        return this.request(`/games/${encodeURIComponent(id)}${buildQuery({ since_version: sinceVersion })}`);
    }

    /** @param {string} id @param {{path: string[], expectedVersion?: number}} options */
    submitMove(id, { path, expectedVersion }) {
        const body = expectedVersion === undefined
            ? { path }
            : { path, expected_version: expectedVersion };
        return this.request(`/games/${encodeURIComponent(id)}/moves`, { method: 'POST', body });
    }

    /** @param {string} id */
    resignGame(id) {
        return this.request(`/games/${encodeURIComponent(id)}/resign`, { method: 'POST' });
    }

    /** @param {string} id */
    requestTakeback(id) {
        return this.request(`/games/${encodeURIComponent(id)}/takeback`, { method: 'POST' });
    }

    /** @param {string} id */
    cancelTakeback(id) {
        return this.request(`/games/${encodeURIComponent(id)}/takeback`, { method: 'DELETE' });
    }

    /** @param {string} id @param {{type: 'play'|'spectate'}} options */
    createLink(id, { type }) {
        return this.request(`/games/${encodeURIComponent(id)}/links`, {
            method: 'POST',
            body: { type },
        });
    }

    /** @param {string} token */
    claimLink(token) {
        return this.request('/links/claim', { method: 'POST', body: { token } });
    }

    /** @param {string} token @param {string} [gameId] */
    rejoinGame(token, gameId = '') {
        const body = gameId === '' ? { token } : { token, game_id: gameId };
        return this.request('/rejoin', { method: 'POST', body });
    }

    getProfile() {
        return this.request('/profile');
    }

    /** @param {string} displayName */
    updateProfile(displayName) {
        return this.request('/profile', {
            method: 'PATCH',
            body: { display_name: displayName },
        });
    }
}
