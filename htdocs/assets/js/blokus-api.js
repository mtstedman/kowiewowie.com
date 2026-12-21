const API_ROOT = '/api/v1/blokus';
const JSON_HEADERS = Object.freeze({ Accept: 'application/json', 'Content-Type': 'application/json' });

export class BlokusApiError extends Error {
    constructor({ status = 0, error = 'request_failed', message = 'The Blokus request failed.', details = null } = {}) {
        super(message);
        this.name = 'BlokusApiError';
        this.status = status;
        this.error = error;
        this.details = details;
    }
}

const queryString = (values) => {
    const query = new URLSearchParams();
    Object.entries(values).forEach(([key, value]) => {
        if (value !== undefined && value !== null && value !== '') query.set(key, String(value));
    });
    const value = query.toString();
    return value === '' ? '' : `?${value}`;
};

const parseJson = async (response) => {
    const text = await response.text();
    if (text === '') return {};
    try { return JSON.parse(text); } catch {
        throw new BlokusApiError({ status: response.status, error: 'invalid_response', message: 'The server returned an unreadable response.' });
    }
};

const unwrap = (payload) => payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')
    ? payload.data
    : payload;

export class BlokusApi {
    /** @param {string} path @param {{method?: string, body?: unknown}} [requestOptions] */
    async request(path, { method = 'GET', body } = {}) {
        /** @type {RequestInit} */
        const options = { method, credentials: 'include', headers: JSON_HEADERS };
        if (body !== undefined) options.body = JSON.stringify(body);
        const response = await fetch(`${API_ROOT}${path}`, options);
        const payload = await parseJson(response);
        if (!response.ok) {
            const nested = payload && typeof payload.error === 'object' ? payload.error : null;
            throw new BlokusApiError({
                status: response.status,
                error: typeof payload?.error === 'string' ? payload.error : (typeof nested?.code === 'string' ? nested.code : 'request_failed'),
                message: typeof payload?.message === 'string' ? payload.message : (typeof nested?.message === 'string' ? nested.message : 'The Blokus request failed.'),
                details: payload?.details ?? nested?.details ?? null,
            });
        }
        return unwrap(payload);
    }

    getProfile() { return this.request('/profile'); }
    updateProfile(displayName) { return this.request('/profile', { method: 'PATCH', body: { display_name: displayName } }); }
    listGames() { return this.request('/games'); }
    createGame() { return this.request('/games', { method: 'POST', body: {} }); }
    claimLink(token) { return this.request('/links/claim', { method: 'POST', body: { token } }); }
    rejoin(token) { return this.request('/rejoin', { method: 'POST', body: { token } }); }
    /** @param {string} id @param {{sinceVersion?: number, token?: string}} [options] */
    getGame(id, { sinceVersion, token } = {}) {
        return this.request(`/games/${encodeURIComponent(id)}${queryString({ since_version: sinceVersion, token })}`);
    }
    /** @param {string} id @param {{pieceId: string, rotation: number, reflected: boolean, x: number, y: number, expectedVersion: number}} placement */
    submitMove(id, { pieceId, rotation, reflected, x, y, expectedVersion }) {
        return this.request(`/games/${encodeURIComponent(id)}/moves`, {
            method: 'POST',
            body: { piece_id: pieceId, rotation, reflected, x, y, expected_version: expectedVersion },
        });
    }
}
