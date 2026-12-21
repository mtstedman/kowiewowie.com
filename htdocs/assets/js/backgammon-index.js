import { BackgammonApi, BackgammonApiError } from './backgammon-api.js';

const INVITE_STORAGE_PREFIX = 'wowie.backgammon.invite.';
const REJOIN_STORAGE_PREFIX = 'wowie.backgammon.rejoin.';

export class BackgammonLobby {
    /** @param {BackgammonApi} [api] */
    constructor(api = new BackgammonApi()) {
        this.api = api;
        this.busy = { profile: false, create: false, games: false, join: false, rejoin: false };
        this.elements = this.resolveElements();
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const requireElement = (id) => {
            const element = document.getElementById(id);
            if (!element) throw new Error(`Backgammon lobby initialization failed: missing #${id}.`);
            return element;
        };
        return {
            alert: requireElement('backgammon-lobby-alert'),
            profileForm: requireElement('backgammon-profile-form'),
            displayName: requireElement('backgammon-display-name'),
            currentName: requireElement('backgammon-current-name'),
            saveProfile: requireElement('backgammon-save-profile'),
            profileMessage: requireElement('backgammon-profile-message'),
            createForm: requireElement('backgammon-create-form'),
            creatorColor: requireElement('backgammon-creator-color'),
            createButton: requireElement('backgammon-create-button'),
            createMessage: requireElement('backgammon-create-message'),
            createdLinks: requireElement('backgammon-created-links'),
            createdInvite: requireElement('backgammon-created-invite'),
            copyInvite: requireElement('backgammon-copy-invite'),
            openGame: requireElement('backgammon-open-game'),
            games: requireElement('backgammon-games-list'),
            rejoinForm: requireElement('backgammon-rejoin-form'),
            rejoinUrl: requireElement('backgammon-rejoin-url'),
            rejoinButton: requireElement('backgammon-rejoin-button'),
            rejoinMessage: requireElement('backgammon-rejoin-message'),
        };
    }

    /** @param {HTMLElement} element @param {string} text @param {string} [tone] */
    message(element, text, tone = '') {
        element.textContent = text;
        element.dataset.tone = tone;
    }

    clearAlert() {
        this.elements.alert.hidden = true;
        this.message(this.elements.alert, '', '');
    }

    /** @param {unknown} error @param {string} fallback @param {boolean} [preserveExisting] */
    showErrorAlert(error, fallback, preserveExisting = false) {
        const text = this.errorMessage(error, fallback);
        if (!preserveExisting || this.elements.alert.hidden || this.elements.alert.textContent === '') {
            this.elements.alert.hidden = false;
            this.message(this.elements.alert, text, 'error');
        }
        return text;
    }

    /** @param {unknown} error @param {string} fallback */
    errorMessage(error, fallback) {
        if (error instanceof BackgammonApiError) {
            const known = {
                link_not_found: 'That invitation is invalid or no longer exists.',
                link_expired: 'That invitation has expired. Ask the other player for a new one.',
                link_already_claimed: 'That invitation has already been used.',
                identity_already_seated: 'You already have a seat in this game.',
                seat_unavailable: 'The invited seat is no longer available.',
                rejoin_not_found: 'That rejoin link is invalid or has already been replaced.',
                rejoin_game_mismatch: 'That rejoin link belongs to a different game.',
                game_not_found: 'That backgammon game could not be found.',
                network_error: 'The backgammon service could not be reached. Check your connection and try again.',
            };
            if (Object.prototype.hasOwnProperty.call(known, error.error)) {
                return /** @type {Record<string, string>} */ (known)[error.error];
            }
        }
        return error instanceof Error && error.message.trim() !== '' ? error.message : fallback;
    }

    /** @param {unknown} value */
    titleCase(value) {
        return typeof value === 'string' && value !== ''
            ? value.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
            : 'Unknown';
    }

    /** @param {string} gameId */
    gameHref(gameId) {
        return `/backgammon/game.php?id=${encodeURIComponent(gameId)}`;
    }

    /** @param {unknown} value */
    absoluteUrl(value) {
        if (typeof value !== 'string' || value === '') return '';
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
            // Storage policy must not block the lobby.
        }
    }

    /** @param {string} key */
    stored(key) {
        try {
            return window.localStorage.getItem(key) || '';
        } catch (_error) {
            return '';
        }
    }

    /** @param {string} gameId @param {unknown} link */
    persistLink(gameId, link, prefix) {
        const value = link && typeof link === 'object' && 'url' in link
            ? /** @type {{url?: unknown}} */ (link).url
            : '';
        const url = this.absoluteUrl(value);
        if (gameId !== '' && url !== '') this.persist(`${prefix}${gameId}`, url);
        return url;
    }

    /** @param {string} gameId @param {unknown} link */
    persistInvite(gameId, link) {
        return this.persistLink(gameId, link, INVITE_STORAGE_PREFIX);
    }

    /** @param {string} gameId @param {unknown} link */
    persistRejoin(gameId, link) {
        return this.persistLink(gameId, link, REJOIN_STORAGE_PREFIX);
    }

    /** @param {string} gameId */
    resumeHref(gameId) {
        const saved = this.stored(`${REJOIN_STORAGE_PREFIX}${gameId}`);
        if (saved === '') return this.gameHref(gameId);
        try {
            const url = new URL(saved, window.location.origin);
            return url.origin === window.location.origin && url.pathname === '/backgammon/game.php'
                ? url.toString()
                : this.gameHref(gameId);
        } catch (_error) {
            return this.gameHref(gameId);
        }
    }

    /** @param {unknown} payload */
    gameId(payload) {
        return payload && typeof payload === 'object' && 'id' in payload && typeof payload.id === 'string'
            ? payload.id
            : '';
    }

    /** @param {unknown} game */
    viewerColor(game) {
        if (!game || typeof game !== 'object' || !('viewer' in game)) return '';
        const viewer = game.viewer;
        return viewer && typeof viewer === 'object' && 'seat_color' in viewer && (viewer.seat_color === 'white' || viewer.seat_color === 'black')
            ? viewer.seat_color
            : '';
    }

    /** @param {unknown} game @param {string} color */
    player(game, color) {
        if (!game || typeof game !== 'object' || !('players' in game) || !Array.isArray(game.players)) return null;
        return game.players.find((candidate) => candidate && typeof candidate === 'object' && 'color' in candidate && candidate.color === color) || null;
    }

    /** @param {unknown} player @param {string} fallback */
    playerName(player, fallback) {
        return player && typeof player === 'object' && 'display_name' in player && typeof player.display_name === 'string' && player.display_name.trim() !== ''
            ? player.display_name
            : fallback;
    }

    /** @param {unknown} game */
    turnDescription(game) {
        if (!game || typeof game !== 'object') return 'Unknown';
        if ('status' in game && game.status === 'waiting') return 'Waiting for opponent';
        if ('status' in game && game.status === 'finished') return 'Game finished';
        if ('viewer' in game && game.viewer && typeof game.viewer === 'object' && 'controls_current_turn' in game.viewer && game.viewer.controls_current_turn === true) {
            return 'Your turn';
        }
        if ('side_to_move' in game && (game.side_to_move === 'white' || game.side_to_move === 'black')) {
            return `${this.playerName(this.player(game, game.side_to_move), this.titleCase(game.side_to_move))}'s turn`;
        }
        return 'Waiting';
    }

    /** @param {unknown[]} games */
    renderGames(games) {
        this.elements.games.replaceChildren();
        if (games.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'backgammon-state';
            empty.textContent = 'No backgammon games yet. Start one above.';
            this.elements.games.append(empty);
            return;
        }

        const grid = document.createElement('div');
        grid.className = 'backgammon-game-grid';
        games.forEach((game) => {
            if (!game || typeof game !== 'object') return;
            const gameId = this.gameId(game);
            const viewerColor = this.viewerColor(game);
            const opponentColor = viewerColor === 'white' ? 'black' : viewerColor === 'black' ? 'white' : '';
            const opponentName = opponentColor === ''
                ? 'Backgammon table'
                : this.playerName(this.player(game, opponentColor), 'Waiting for opponent');
            const status = 'status' in game && typeof game.status === 'string' ? game.status : 'unknown';
            const yourTurn = 'viewer' in game && game.viewer && typeof game.viewer === 'object'
                && 'controls_current_turn' in game.viewer && game.viewer.controls_current_turn === true;

            const article = document.createElement('article');
            article.className = 'backgammon-game-card';
            article.dataset.yourTurn = yourTurn ? 'true' : 'false';

            const kicker = document.createElement('span');
            kicker.className = 'backgammon-status';
            kicker.textContent = this.titleCase(status);
            const heading = document.createElement('h3');
            heading.textContent = opponentColor === '' ? opponentName : `Against ${opponentName}`;
            const meta = document.createElement('dl');
            meta.className = 'backgammon-game-meta';
            const rows = [
                ['Your color', viewerColor === '' ? 'Spectator' : this.titleCase(viewerColor)],
                ['Opponent', opponentName],
                ['Turn', this.turnDescription(game)],
            ];
            rows.forEach(([term, description], index) => {
                const dt = document.createElement('dt');
                dt.textContent = term;
                if (index === 0 && viewerColor !== '') {
                    dt.className = 'backgammon-color';
                    dt.dataset.color = viewerColor;
                }
                const dd = document.createElement('dd');
                dd.textContent = description;
                meta.append(dt, dd);
            });
            article.append(kicker, heading, meta);

            if (gameId !== '') {
                const link = document.createElement('a');
                link.className = 'backgammon-button';
                link.href = this.resumeHref(gameId);
                link.textContent = viewerColor === '' ? 'Watch game' : 'Resume game';
                article.append(link);
            }
            grid.append(article);
        });
        this.elements.games.append(grid);
    }

    async refreshGames() {
        if (this.busy.games) return;
        this.busy.games = true;
        this.elements.games.setAttribute('aria-busy', 'true');
        try {
            const games = await this.api.listGames({ limit: 50, offset: 0 });
            this.renderGames(Array.isArray(games) ? games : []);
        } catch (error) {
            const text = this.showErrorAlert(error, 'Your saved games could not be loaded.', true);
            const message = document.createElement('p');
            message.className = 'backgammon-state';
            message.dataset.tone = 'error';
            message.textContent = text;
            this.elements.games.replaceChildren(message);
        } finally {
            this.busy.games = false;
            this.elements.games.removeAttribute('aria-busy');
        }
    }

    async loadProfile() {
        try {
            const profile = await this.api.getProfile();
            if (profile && typeof profile === 'object' && 'display_name' in profile && typeof profile.display_name === 'string') {
                this.elements.currentName.textContent = profile.display_name;
                this.elements.displayName.value = profile.display_name;
            }
        } catch (error) {
            const text = this.showErrorAlert(error, 'Your display name could not be loaded.', true);
            this.message(this.elements.profileMessage, text, 'error');
        }
    }

    /** @param {Event} event */
    async saveProfile(event) {
        event.preventDefault();
        if (this.busy.profile) return;
        const displayName = this.elements.displayName.value.trim();
        if (displayName === '') {
            this.message(this.elements.profileMessage, 'Enter a display name before saving.', 'error');
            return;
        }
        this.busy.profile = true;
        this.clearAlert();
        this.elements.saveProfile.disabled = true;
        this.elements.profileForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.profileMessage, 'Saving your display name...', 'neutral');
        try {
            const profile = await this.api.updateProfile(displayName);
            const savedName = profile && typeof profile === 'object' && 'display_name' in profile && typeof profile.display_name === 'string'
                ? profile.display_name
                : displayName;
            this.elements.currentName.textContent = savedName;
            this.message(this.elements.profileMessage, 'Display name saved.', 'success');
            await this.refreshGames();
        } catch (error) {
            const text = this.showErrorAlert(error, 'The display name could not be saved.');
            this.message(this.elements.profileMessage, text, 'error');
        } finally {
            this.busy.profile = false;
            this.elements.saveProfile.disabled = false;
            this.elements.profileForm.removeAttribute('aria-busy');
        }
    }

    /** @param {unknown} value @returns {'white'|'black'|'random'} */
    creatorColor(value) {
        return value === 'white' || value === 'black' ? value : 'random';
    }

    /** @param {Event} event */
    async createGame(event) {
        event.preventDefault();
        if (this.busy.create) return;
        this.busy.create = true;
        this.clearAlert();
        this.elements.createButton.disabled = true;
        this.elements.createForm.setAttribute('aria-busy', 'true');
        this.elements.createdLinks.hidden = true;
        this.message(this.elements.createMessage, 'Setting up a new board...', 'neutral');
        try {
            const game = await this.api.createGame(this.creatorColor(this.elements.creatorColor.value));
            const gameId = this.gameId(game);
            if (gameId === '') throw new Error('The backgammon service did not return a game id.');
            const value = /** @type {{invite_link?: unknown, rejoin_link?: unknown}} */ (game);
            const inviteUrl = this.persistInvite(gameId, value.invite_link);
            if (inviteUrl === '') throw new Error('The backgammon service did not return an invitation.');
            this.persistRejoin(gameId, value.rejoin_link);
            this.elements.createdInvite.value = inviteUrl;
            this.elements.openGame.href = this.gameHref(gameId);
            this.elements.createdLinks.hidden = false;
            this.message(this.elements.createMessage, 'Game created. Share the invitation when you are ready.', 'success');
            await this.refreshGames();
        } catch (error) {
            const text = this.showErrorAlert(error, 'The backgammon game could not be created.');
            this.message(this.elements.createMessage, text, 'error');
        } finally {
            this.busy.create = false;
            this.elements.createButton.disabled = false;
            this.elements.createForm.removeAttribute('aria-busy');
        }
    }

    async copyCreatedInvite() {
        const value = this.elements.createdInvite.value;
        if (value === '') return;
        try {
            if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') throw new Error('Clipboard unavailable.');
            await navigator.clipboard.writeText(value);
            this.message(this.elements.createMessage, 'Invitation copied.', 'success');
        } catch (_error) {
            this.elements.createdInvite.focus();
            this.elements.createdInvite.select();
            this.message(this.elements.createMessage, 'Copy was unavailable. Select the invitation and copy it manually.', 'error');
        }
    }

    cleanJoinParameter() {
        const url = new URL(window.location.href);
        url.searchParams.delete('join');
        window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
    }

    /** @param {string} gameId */
    navigateToGame(gameId) {
        this.cleanJoinParameter();
        window.location.assign(this.gameHref(gameId));
    }

    async claimJoinToken() {
        const token = new URLSearchParams(window.location.search).get('join') || '';
        if (token === '' || this.busy.join) return false;
        this.busy.join = true;
        this.elements.alert.hidden = false;
        this.message(this.elements.alert, 'Claiming your backgammon seat...', 'neutral');
        try {
            const game = await this.api.claimLink(token);
            const gameId = this.gameId(game);
            if (gameId === '') throw new Error('The claimed backgammon game did not return an id.');
            const value = /** @type {{rejoin_link?: unknown}} */ (game);
            this.persistRejoin(gameId, value.rejoin_link);
            this.navigateToGame(gameId);
            return true;
        } catch (error) {
            this.message(this.elements.alert, this.errorMessage(error, 'The invitation could not be claimed.'), 'error');
            this.cleanJoinParameter();
            this.busy.join = false;
            return false;
        }
    }

    /** @param {string} value */
    parseRejoinLink(value) {
        let url;
        try {
            url = new URL(value, window.location.origin);
        } catch (_error) {
            throw new Error('Enter a valid backgammon rejoin link.');
        }
        if (url.origin !== window.location.origin || url.pathname !== '/backgammon/game.php') {
            throw new Error('Paste a backgammon rejoin link from this site.');
        }
        const gameId = url.searchParams.get('id') || '';
        const token = url.searchParams.get('rejoin') || '';
        if (gameId === '' || token === '') throw new Error('That rejoin link is missing its game id or token.');
        return { gameId, token };
    }

    /** @param {Event} event */
    async rejoinGame(event) {
        event.preventDefault();
        if (this.busy.rejoin) return;
        this.busy.rejoin = true;
        this.clearAlert();
        this.elements.rejoinButton.disabled = true;
        this.elements.rejoinForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.rejoinMessage, 'Returning to your seat...', 'neutral');
        try {
            const { gameId, token } = this.parseRejoinLink(this.elements.rejoinUrl.value.trim());
            const game = await this.api.rejoin(token, gameId);
            const returnedId = this.gameId(game) || gameId;
            const value = game && typeof game === 'object' ? /** @type {{rejoin_link?: unknown}} */ (game) : {};
            const returnedUrl = this.persistRejoin(returnedId, value.rejoin_link);
            this.message(this.elements.rejoinMessage, 'Seat restored. Opening the game...', 'success');
            window.location.assign(returnedUrl || `${this.gameHref(returnedId)}&rejoin=${encodeURIComponent(token)}`);
        } catch (error) {
            const text = this.showErrorAlert(error, 'That rejoin link could not restore a seat.');
            this.message(this.elements.rejoinMessage, text, 'error');
            this.busy.rejoin = false;
            this.elements.rejoinButton.disabled = false;
            this.elements.rejoinForm.removeAttribute('aria-busy');
        }
    }

    init() {
        this.elements.profileForm.addEventListener('submit', (event) => void this.saveProfile(event));
        this.elements.createForm.addEventListener('submit', (event) => void this.createGame(event));
        this.elements.copyInvite.addEventListener('click', () => void this.copyCreatedInvite());
        this.elements.rejoinForm.addEventListener('submit', (event) => void this.rejoinGame(event));
        void this.claimJoinToken().then((redirecting) => {
            if (!redirecting) void Promise.all([this.loadProfile(), this.refreshGames()]);
        });
    }
}

const boot = () => {
    try {
        new BackgammonLobby().init();
    } catch (error) {
        const alert = document.getElementById('backgammon-lobby-alert');
        if (alert) {
            alert.hidden = false;
            alert.dataset.tone = 'error';
            alert.textContent = error instanceof Error ? error.message : 'The backgammon lobby could not start.';
        }
    }
};

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
}
