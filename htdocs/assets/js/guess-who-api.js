const API_ROOT = '/api/v1/guess-who';

const JSON_HEADERS = Object.freeze({
    Accept: 'application/json',
    'Content-Type': 'application/json',
});

export class GuessWhoApiError extends Error {
    /**
     * @param {{status?: number, code?: string, message?: string, details?: unknown}} [options]
     */
    constructor({ status = 0, code = 'request_failed', message = 'The Guess Who request failed.', details = null } = {}) {
        super(message);
        this.name = 'GuessWhoApiError';
        this.status = status;
        this.code = code;
        this.details = details;
    }
}

/** @param {Record<string, unknown>} values */
const queryString = (values) => {
    const query = new URLSearchParams();
    Object.entries(values).forEach(([key, value]) => {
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
        throw new GuessWhoApiError({
            status: response.status,
            code: 'invalid_json',
            message: 'The Guess Who API returned an invalid response.',
        });
    }
};

/** @param {unknown} payload */
const unwrapData = (payload) => payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')
    ? /** @type {{data: unknown}} */ (payload).data
    : payload;

export class GuessWhoApi {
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
        if (body !== undefined) {
            options.body = JSON.stringify(body);
        }

        /** @type {Response} */
        let response;
        try {
            response = await fetch(`${API_ROOT}${path}`, options);
        } catch (error) {
            throw new GuessWhoApiError({
                code: 'network_error',
                message: error instanceof Error && error.message !== '' ? error.message : 'The Guess Who request could not reach the server.',
            });
        }

        const payload = await parseJson(response);
        if (!response.ok) {
            const errorPayload = payload && typeof payload === 'object'
                ? /** @type {{error?: unknown, code?: unknown, message?: unknown, details?: unknown}} */ (payload)
                : {};
            const nestedError = errorPayload.error && typeof errorPayload.error === 'object'
                ? /** @type {{code?: unknown, message?: unknown, details?: unknown}} */ (errorPayload.error)
                : null;
            const code = typeof errorPayload.error === 'string'
                ? errorPayload.error
                : typeof errorPayload.code === 'string'
                    ? errorPayload.code
                    : typeof nestedError?.code === 'string'
                        ? nestedError.code
                        : 'request_failed';
            const message = typeof errorPayload.message === 'string'
                ? errorPayload.message
                : typeof nestedError?.message === 'string'
                    ? nestedError.message
                    : 'The Guess Who request failed.';
            throw new GuessWhoApiError({
                status: response.status,
                code,
                message,
                details: errorPayload.details ?? nestedError?.details ?? null,
            });
        }
        return unwrapData(payload);
    }

    listGames() {
        return this.request(`/games${queryString({ limit: 50, offset: 0 })}`);
    }

    /** @param {{creatorColor: 'red'|'blue'|'random'}} options */
    createGame({ creatorColor }) {
        return this.request('/games', {
            method: 'POST',
            body: { creator_color: creatorColor },
        });
    }

    /** @param {string} id @param {number|null} [sinceVersion] */
    getGame(id, sinceVersion = null) {
        return this.request(`/games/${encodeURIComponent(id)}${queryString({ since_version: sinceVersion })}`);
    }

    /** @param {string} id @param {string} questionId @param {number} expectedVersion */
    askQuestion(id, questionId, expectedVersion) {
        return this.request(`/games/${encodeURIComponent(id)}/questions`, {
            method: 'POST',
            body: { question_id: questionId, expected_version: expectedVersion },
        });
    }

    /** @param {string} id @param {string} characterId @param {number} expectedVersion */
    guessCharacter(id, characterId, expectedVersion) {
        return this.request(`/games/${encodeURIComponent(id)}/guesses`, {
            method: 'POST',
            body: { character_id: characterId, expected_version: expectedVersion },
        });
    }

    /** @param {string} id */
    resign(id) {
        return this.request(`/games/${encodeURIComponent(id)}/resign`, { method: 'POST' });
    }

    /** @param {string} id @param {'play'|'spectate'} type */
    createLink(id, type) {
        return this.request(`/games/${encodeURIComponent(id)}/links`, {
            method: 'POST',
            body: { type },
        });
    }

    /** @param {string} token */
    claimLink(token) {
        return this.request('/links/claim', { method: 'POST', body: { token } });
    }

    /** @param {string} token @param {string|null} [gameId] */
    rejoin(token, gameId = null) {
        const body = gameId === null ? { token } : { token, game_id: gameId };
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
