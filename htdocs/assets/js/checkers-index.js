import { CheckersApi, CheckersApiError } from './checkers-api.js';

const INVITE_STORAGE_PREFIX = 'wowie.checkers.invite.';
const REJOIN_STORAGE_PREFIX = 'wowie.checkers.rejoin.';

export class CheckersLobby {
    /** @param {CheckersApi} [api] */
    constructor(api = new CheckersApi()) {
        this.api = api;
        this.games = [];
        this.isRefreshing = false;

        this.gamesList = this.requireElement('checkers-games-list');
        this.newGameForm = /** @type {HTMLFormElement} */ (this.requireElement('checkers-new-game-form'));
        this.creatorColor = /** @type {HTMLSelectElement} */ (this.requireElement('checkers-creator-color'));
        this.newGameButton = /** @type {HTMLButtonElement} */ (this.requireElement('checkers-new-game-button'));
        this.createMessage = this.requireElement('checkers-create-message');
        this.inviteBox = this.requireElement('checkers-invite-box');
        this.inviteUrl = /** @type {HTMLInputElement} */ (this.requireElement('checkers-invite-url'));
        this.copyInviteButton = /** @type {HTMLButtonElement} */ (this.requireElement('checkers-copy-invite-button'));
        this.openGameLink = /** @type {HTMLAnchorElement} */ (this.requireElement('checkers-open-game-link'));
        this.profileForm = /** @type {HTMLFormElement} */ (this.requireElement('checkers-profile-form'));
        this.displayName = /** @type {HTMLInputElement} */ (this.requireElement('checkers-display-name'));
        this.saveNameButton = /** @type {HTMLButtonElement} */ (this.requireElement('checkers-save-name-button'));
        this.currentName = this.requireElement('checkers-current-name');
        this.profileMessage = this.requireElement('checkers-profile-message');
        this.rejoinForm = /** @type {HTMLFormElement} */ (this.requireElement('checkers-rejoin-form'));
        this.rejoinUrl = /** @type {HTMLInputElement} */ (this.requireElement('checkers-rejoin-url'));
        this.rejoinButton = /** @type {HTMLButtonElement} */ (this.requireElement('checkers-rejoin-button'));
        this.rejoinMessage = this.requireElement('checkers-rejoin-message');
        this.joinMessage = this.requireElement('checkers-join-message');
    }

    /** @param {string} id */
    requireElement(id) {
        const element = document.getElementById(id);
        if (!element) {
            throw new Error(`Checkers page initialization failed: missing #${id}.`);
        }
        return element;
    }

    init() {
        this.newGameForm.addEventListener('submit', (event) => void this.handleNewGame(event));
        this.copyInviteButton.addEventListener('click', () => void this.copyInvite());
        this.profileForm.addEventListener('submit', (event) => void this.handleProfileSave(event));
        this.rejoinForm.addEventListener('submit', (event) => void this.handleRejoin(event));

        void this.claimJoinToken().then((redirecting) => {
            if (!redirecting) {
                void Promise.all([this.loadProfile(), this.refreshGames()]);
            }
        });
    }

    /** @param {HTMLElement} element @param {string} message @param {string} [tone] */
    setMessage(element, message, tone = '') {
        element.textContent = message;
        element.dataset.tone = tone;
    }

    /** @param {unknown} error @param {string} fallback */
    errorMessage(error, fallback) {
        if (error instanceof Error && error.message.trim() !== '') {
            return error.message;
        }
        return fallback;
    }

    /** @param {unknown} value */
    titleCase(value) {
        if (typeof value !== 'string' || value === '') {
            return 'Unknown';
        }
        return value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
    }

    /** @param {string} gameId */
    gameHref(gameId) {
        return `/checkers/game.php?id=${encodeURIComponent(gameId)}`;
    }

    /** @param {string} value */
    absoluteUrl(value) {
        try {
            return new URL(value, window.location.origin).toString();
        } catch (_error) {
            return '';
        }
    }

    /** @param {string} key @param {string} value */
    persist(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch (_error) {
            // The lobby still works when storage is unavailable.
        }
    }

    /** @param {string} gameId @param {string} url */
    persistInvite(gameId, url) {
        if (gameId !== '' && url !== '') {
            this.persist(`${INVITE_STORAGE_PREFIX}${gameId}`, url);
        }
    }

    /** @param {string} gameId @param {unknown} link */
    persistRejoin(gameId, link) {
        const urlValue = link && typeof link === 'object' && 'url' in link
            ? /** @type {{url?: unknown}} */ (link).url
            : '';
        const url = typeof urlValue === 'string' ? this.absoluteUrl(urlValue) : '';
        if (gameId !== '' && url !== '') {
            this.persist(`${REJOIN_STORAGE_PREFIX}${gameId}`, url);
        }
        return url;
    }

    /** @param {unknown} payload */
    gameId(payload) {
        return payload && typeof payload === 'object' && 'id' in payload && typeof payload.id === 'string'
            ? payload.id
            : '';
    }

    /** @param {unknown} payload */
    normalizeGames(payload) {
        return Array.isArray(payload) ? payload : [];
    }

    /** @param {unknown} game */
    viewerColor(game) {
        if (!game || typeof game !== 'object' || !('viewer' in game)) {
            return '';
        }
        const viewer = game.viewer;
        return viewer && typeof viewer === 'object' && 'seat_color' in viewer && (viewer.seat_color === 'black' || viewer.seat_color === 'red')
            ? viewer.seat_color
            : '';
    }

    /** @param {unknown} game @param {string} color */
    player(game, color) {
        if (!game || typeof game !== 'object' || !('players' in game) || !Array.isArray(game.players)) {
            return null;
        }
        return game.players.find((player) => player && typeof player === 'object' && 'color' in player && player.color === color) || null;
    }

    /** @param {unknown} player @param {string} fallback */
    playerName(player, fallback) {
        return player && typeof player === 'object' && 'display_name' in player && typeof player.display_name === 'string' && player.display_name.trim() !== ''
            ? player.display_name
            : fallback;
    }

    /** @param {unknown} game */
    turnDescription(game) {
        if (!game || typeof game !== 'object') {
            return 'Unknown';
        }
        if ('status' in game && game.status === 'waiting') {
            return 'Waiting for opponent';
        }
        if ('status' in game && game.status === 'finished') {
            return 'Game finished';
        }
        if ('viewer' in game && game.viewer && typeof game.viewer === 'object' && 'controls_current_turn' in game.viewer && game.viewer.controls_current_turn === true) {
            return 'Your turn';
        }
        if ('side_to_move' in game && (game.side_to_move === 'black' || game.side_to_move === 'red')) {
            const player = this.player(game, game.side_to_move);
            return `${this.playerName(player, this.titleCase(game.side_to_move))}'s turn`;
        }
        return 'Waiting';
    }

    /** @param {unknown[]} games */
    renderGames(games) {
        this.gamesList.replaceChildren();
        if (games.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'checkers-state-message';
            empty.textContent = 'No checkers games yet. Start one above.';
            this.gamesList.append(empty);
            return;
        }

        const grid = document.createElement('div');
        grid.className = 'checkers-game-grid';
        games.forEach((game) => {
            const gameId = this.gameId(game);
            const viewerColor = this.viewerColor(game);
            const opponentColor = viewerColor === 'black' ? 'red' : viewerColor === 'red' ? 'black' : '';
            const opponent = opponentColor === '' ? null : this.player(game, opponentColor);
            const opponentName = opponentColor === ''
                ? 'Checkers table'
                : this.playerName(opponent, 'Waiting for opponent');
            const status = game && typeof game === 'object' && 'status' in game ? game.status : '';
            const yourTurn = game && typeof game === 'object' && 'viewer' in game && game.viewer && typeof game.viewer === 'object'
                && 'controls_current_turn' in game.viewer && game.viewer.controls_current_turn === true;

            const article = document.createElement('article');
            article.className = 'checkers-game-card';
            article.dataset.yourTurn = yourTurn ? 'true' : 'false';

            const kicker = document.createElement('span');
            kicker.className = 'checkers-kicker';
            kicker.textContent = this.titleCase(status);

            const heading = document.createElement('h3');
            heading.textContent = opponentColor === '' ? opponentName : `Against ${opponentName}`;

            const meta = document.createElement('dl');
            meta.className = 'checkers-game-meta';
            const rows = [
                ['Your color', viewerColor === '' ? 'Spectator' : this.titleCase(viewerColor)],
                ['Opponent', opponentName],
                ['Turn', this.turnDescription(game)],
            ];
            rows.forEach(([term, description], index) => {
                const dt = document.createElement('dt');
                dt.textContent = term;
                if (index === 0 && viewerColor !== '') {
                    dt.className = 'checkers-color';
                    dt.dataset.color = viewerColor;
                }
                const dd = document.createElement('dd');
                dd.textContent = description;
                meta.append(dt, dd);
            });

            article.append(kicker, heading, meta);
            if (gameId !== '') {
                const link = document.createElement('a');
                link.className = 'checkers-button checkers-button-small';
                link.href = this.gameHref(gameId);
                link.textContent = 'Open game';
                article.append(link);
            }
            grid.append(article);
        });
        this.gamesList.append(grid);
    }

    async refreshGames() {
        if (this.isRefreshing) {
            return;
        }
        this.isRefreshing = true;
        this.gamesList.setAttribute('aria-busy', 'true');
        const loading = document.createElement('p');
        loading.className = 'checkers-state-message';
        loading.textContent = 'Loading your games...';
        this.gamesList.replaceChildren(loading);
        try {
            this.games = this.normalizeGames(await this.api.listGames());
            this.renderGames(this.games);
        } catch (error) {
            const message = document.createElement('p');
            message.className = 'checkers-state-message';
            message.dataset.tone = 'error';
            message.textContent = this.errorMessage(error, 'Your games could not be loaded. Try refreshing in a moment.');
            this.gamesList.replaceChildren(message);
        } finally {
            this.isRefreshing = false;
            this.gamesList.removeAttribute('aria-busy');
        }
    }

    async loadProfile() {
        try {
            const profile = await this.api.getProfile();
            if (profile && typeof profile === 'object' && 'display_name' in profile && typeof profile.display_name === 'string' && profile.display_name.trim() !== '') {
                this.currentName.textContent = profile.display_name;
            }
        } catch (error) {
            this.setMessage(this.profileMessage, this.errorMessage(error, 'Your display name could not be loaded.'), 'error');
        }
    }

    /** @param {Event} event */
    async handleProfileSave(event) {
        event.preventDefault();
        const displayName = this.displayName.value.trim();
        if (displayName === '') {
            this.setMessage(this.profileMessage, 'Enter a display name before saving.', 'error');
            return;
        }
        this.saveNameButton.disabled = true;
        this.profileForm.setAttribute('aria-busy', 'true');
        this.setMessage(this.profileMessage, 'Saving display name...', '');
        try {
            const profile = await this.api.updateProfile(displayName);
            const savedName = profile && typeof profile === 'object' && 'display_name' in profile && typeof profile.display_name === 'string'
                ? profile.display_name
                : displayName;
            this.currentName.textContent = savedName;
            this.displayName.value = '';
            this.setMessage(this.profileMessage, 'Display name saved.', 'success');
            await this.refreshGames();
        } catch (error) {
            this.setMessage(this.profileMessage, this.errorMessage(error, 'The display name could not be saved.'), 'error');
        } finally {
            this.saveNameButton.disabled = false;
            this.profileForm.removeAttribute('aria-busy');
        }
    }

    /** @param {Event} event */
    async handleNewGame(event) {
        event.preventDefault();
        const selectedColor = this.creatorColor.value;
        const creatorColor = selectedColor === 'black' || selectedColor === 'red' ? selectedColor : 'random';
        this.newGameButton.disabled = true;
        this.newGameForm.setAttribute('aria-busy', 'true');
        this.inviteBox.hidden = true;
        this.setMessage(this.createMessage, 'Creating a new board...', '');
        try {
            const game = await this.api.createGame({ creatorColor });
            const gameId = this.gameId(game);
            if (gameId === '') {
                throw new Error('The new checkers game did not return an id.');
            }
            const invite = game && typeof game === 'object' && 'invite_link' in game ? game.invite_link : null;
            const inviteValue = invite && typeof invite === 'object' && 'url' in invite ? invite.url : '';
            const inviteUrl = typeof inviteValue === 'string' ? this.absoluteUrl(inviteValue) : '';
            if (inviteUrl === '') {
                throw new Error('The new checkers game did not return an invite link.');
            }
            const rejoin = game && typeof game === 'object' && 'rejoin_link' in game ? game.rejoin_link : null;
            this.persistInvite(gameId, inviteUrl);
            this.persistRejoin(gameId, rejoin);
            this.inviteUrl.value = inviteUrl;
            this.openGameLink.href = this.gameHref(gameId);
            this.openGameLink.hidden = false;
            this.inviteBox.hidden = false;
            this.setMessage(this.createMessage, 'Invite ready. Send the link to your opponent.', 'success');
            await this.refreshGames();
        } catch (error) {
            this.setMessage(this.createMessage, this.errorMessage(error, 'The game could not be created.'), 'error');
        } finally {
            this.newGameButton.disabled = false;
            this.newGameForm.removeAttribute('aria-busy');
        }
    }

    /** @param {string} text */
    async copyText(text) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            await navigator.clipboard.writeText(text);
            return;
        }
        const helper = document.createElement('textarea');
        helper.value = text;
        helper.setAttribute('readonly', 'readonly');
        helper.className = 'checkers-copy-helper';
        document.body.append(helper);
        helper.select();
        const copied = document.execCommand('copy');
        helper.remove();
        if (!copied) {
            throw new Error('Copy was not available. Select the link and copy it manually.');
        }
    }

    async copyInvite() {
        const url = this.inviteUrl.value;
        if (url === '') {
            return;
        }
        try {
            await this.copyText(url);
            this.setMessage(this.createMessage, 'Invite link copied.', 'success');
        } catch (error) {
            this.setMessage(this.createMessage, this.errorMessage(error, 'Copy failed. Select the link and copy it manually.'), 'error');
        }
    }

    cleanJoinParameter() {
        const url = new URL(window.location.href);
        url.searchParams.delete('join');
        window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
    }

    /** @param {unknown} error */
    joinErrorMessage(error) {
        if (error instanceof CheckersApiError) {
            const messages = {
                link_not_found: 'That invite link is invalid or no longer exists.',
                link_expired: 'That invite link has expired. Ask the other player for a new one.',
                link_already_claimed: 'That invite link has already been used.',
                link_revoked: 'That invite link was revoked. Ask the other player for a new one.',
                seat_unavailable: 'The invited seat is no longer available.',
                identity_already_seated: 'You already have a seat in this game.',
            };
            if (Object.prototype.hasOwnProperty.call(messages, error.error)) {
                return /** @type {Record<string, string>} */ (messages)[error.error];
            }
        }
        return this.errorMessage(error, 'The invite link could not be claimed.');
    }

    async claimJoinToken() {
        const params = new URLSearchParams(window.location.search);
        const token = params.get('join') || '';
        if (token === '') {
            return false;
        }
        this.joinMessage.hidden = false;
        this.setMessage(this.joinMessage, 'Claiming your checkers seat...', 'neutral');
        try {
            const game = await this.api.claimLink(token);
            const gameId = this.gameId(game);
            if (gameId === '') {
                throw new Error('The claimed checkers game did not return an id.');
            }
            const rejoin = game && typeof game === 'object' && 'rejoin_link' in game ? game.rejoin_link : null;
            this.persistRejoin(gameId, rejoin);
            window.location.assign(this.gameHref(gameId));
            return true;
        } catch (error) {
            this.setMessage(this.joinMessage, this.joinErrorMessage(error), 'error');
            this.cleanJoinParameter();
            return false;
        }
    }

    /** @param {string} value */
    parseRejoinLink(value) {
        const url = new URL(value, window.location.origin);
        if (url.origin !== window.location.origin || url.pathname !== '/checkers/game.php') {
            throw new Error('Paste a checkers rejoin link from this site.');
        }
        const gameId = url.searchParams.get('id') || '';
        const token = url.searchParams.get('rejoin') || '';
        if (gameId === '' || token === '') {
            throw new Error('That rejoin link is missing its game id or token.');
        }
        return { gameId, token };
    }

    /** @param {Event} event */
    async handleRejoin(event) {
        event.preventDefault();
        this.rejoinButton.disabled = true;
        this.rejoinForm.setAttribute('aria-busy', 'true');
        this.setMessage(this.rejoinMessage, 'Returning to your seat...', '');
        try {
            const { gameId, token } = this.parseRejoinLink(this.rejoinUrl.value.trim());
            const game = await this.api.rejoinGame(token, gameId);
            const returnedId = this.gameId(game) || gameId;
            const link = game && typeof game === 'object' && 'rejoin_link' in game ? game.rejoin_link : null;
            const returnedUrl = this.persistRejoin(returnedId, link);
            this.setMessage(this.rejoinMessage, 'Seat restored. Opening the game...', 'success');
            window.location.assign(returnedUrl || `${this.gameHref(returnedId)}&rejoin=${encodeURIComponent(token)}`);
        } catch (error) {
            this.setMessage(this.rejoinMessage, this.errorMessage(error, 'That rejoin link could not restore a seat.'), 'error');
        } finally {
            this.rejoinButton.disabled = false;
            this.rejoinForm.removeAttribute('aria-busy');
        }
    }
}

const boot = () => {
    try {
        const lobby = new CheckersLobby();
        lobby.init();
    } catch (error) {
        const message = document.getElementById('checkers-join-message');
        if (message) {
            message.hidden = false;
            message.dataset.tone = 'error';
            message.textContent = error instanceof Error ? error.message : 'The checkers lobby could not start.';
        }
    }
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot, { once: true });
} else {
    boot();
}
