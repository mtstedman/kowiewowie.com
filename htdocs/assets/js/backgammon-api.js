const API_ROOT = '/api/v1/backgammon';

const JSON_HEADERS = Object.freeze({
    Accept: 'application/json',
    'Content-Type': 'application/json',
});

export class BackgammonApiError extends Error {
    /** @param {{status?: number, error?: string, message?: string, details?: unknown}} [options] */
    constructor({ status = 0, error = 'request_failed', message = 'The backgammon request failed.', details = null } = {}) {
        super(message);
        this.name = 'BackgammonApiError';
        this.status = status;
        this.error = error;
        this.details = details;
    }
}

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
    if (text === '') return null;

    try {
        return JSON.parse(text);
    } catch (_error) {
        throw new BackgammonApiError({
            status: response.status,
            error: 'invalid_json',
            message: 'The backgammon API returned an invalid response.',
        });
    }
};

/** @param {unknown} payload */
const unwrapData = (payload) => payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')
    ? /** @type {{data: unknown}} */ (payload).data
    : payload;

export class BackgammonApi {
    /**
     * @param {string} path
     * @param {{method?: string, body?: unknown}} [requestOptions]
     * @returns {Promise<any>}
     */
    async request(path, { method = 'GET', body } = {}) {
        /** @type {RequestInit} */
        const options = {
            method,
            credentials: 'include',
            headers: JSON_HEADERS,
        };
        if (body !== undefined) options.body = JSON.stringify(body);

        /** @type {Response} */
        let response;
        try {
            response = await fetch(`${API_ROOT}${path}`, options);
        } catch (error) {
            throw new BackgammonApiError({
                error: 'network_error',
                message: error instanceof Error && error.message.trim() !== ''
                    ? error.message
                    : 'The backgammon request could not reach the server.',
            });
        }

        const payload = await parseJson(response);
        if (!response.ok) {
            const errorPayload = payload && typeof payload === 'object'
                ? /** @type {{error?: unknown, message?: unknown, details?: unknown}} */ (payload)
                : {};
            throw new BackgammonApiError({
                status: response.status,
                error: typeof errorPayload.error === 'string' ? errorPayload.error : 'request_failed',
                message: typeof errorPayload.message === 'string' ? errorPayload.message : 'The backgammon request failed.',
                details: errorPayload.details ?? null,
            });
        }
        return unwrapData(payload);
    }

    /** @param {{limit: number, offset: number}} options */
    async listGames({ limit, offset }) {
        return this.request(`/games${buildQuery({ limit, offset })}`);
    }

    /** @param {'white'|'black'|'random'} creatorColor */
    async createGame(creatorColor) {
        return this.request('/games', {
            method: 'POST',
            body: { creator_color: creatorColor },
        });
    }

    /** @param {string} gameId @param {{sinceVersion?: number}} [options] */
    async getGame(gameId, { sinceVersion } = {}) {
        return this.request(`/games/${encodeURIComponent(gameId)}${buildQuery({ since_version: sinceVersion })}`);
    }

    /**
     * @param {string} gameId
     * @param {{type: string, from?: string|number, to?: string|number, die?: number}} action
     * @param {number} [expectedVersion]
     */
    async act(gameId, action, expectedVersion) {
        return this.request(`/games/${encodeURIComponent(gameId)}/actions`, {
            method: 'POST',
            body: { ...action, expected_version: expectedVersion },
        });
    }

    /** @param {string} gameId */
    async createLink(gameId) {
        return this.request(`/games/${encodeURIComponent(gameId)}/links`, { method: 'POST' });
    }

    /** @param {string} token */
    async claimLink(token) {
        return this.request('/links/claim', { method: 'POST', body: { token } });
    }

    /** @param {string} token @param {string} [gameId] */
    async rejoin(token, gameId = '') {
        const body = gameId === '' ? { token } : { token, game_id: gameId };
        return this.request('/rejoin', { method: 'POST', body });
    }

    async getProfile() {
        return this.request('/profile');
    }

    /** @param {string} displayName */
    async updateProfile(displayName) {
        return this.request('/profile', {
            method: 'PATCH',
            body: { display_name: displayName },
        });
    }
}
