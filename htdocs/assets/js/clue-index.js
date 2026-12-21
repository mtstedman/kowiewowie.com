import {
    ClueApi,
    ClueApiError,
    gameHref,
    parseClueLink,
    rejoinHref,
    saveClueLinks,
} from './clue-api.js';

const SUSPECTS = Object.freeze(['scarlett', 'mustard', 'white', 'green', 'peacock', 'plum']);

const titleCase = (value) => String(value || '')
    .replaceAll('_', ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase());

/** @param {ClueApi} api @param {string} value @param {string} suspect */
export const claimInviteRequest = (api, value, suspect) => {
    const parsed = parseClueLink(value, 'invite');
    return api.claimLink(parsed.token, suspect);
};

/** @param {ClueApi} api @param {string} value */
export const recoverSeatRequest = (api, value) => {
    const parsed = parseClueLink(value, 'rejoin');
    return api.rejoin(parsed.token, parsed.gameId);
};

export class ClueLobby {
    /** @param {ClueApi} [api] */
    constructor(api = new ClueApi()) {
        this.api = api;
        this.busy = { profile: false, create: false, claim: false, recovery: false, games: false };
        this.elements = this.resolveElements();
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const requireElement = (id) => {
            const element = document.getElementById(id);
            if (!element) throw new Error(`Clue lobby initialization failed: missing #${id}.`);
            return element;
        };
        return {
            alert: requireElement('clue-lobby-alert'),
            profileForm: requireElement('clue-profile-form'),
            displayName: requireElement('clue-display-name'),
            currentName: requireElement('clue-current-name'),
            saveProfile: requireElement('clue-save-profile'),
            profileMessage: requireElement('clue-profile-message'),
            createForm: requireElement('clue-create-form'),
            maxPlayers: requireElement('clue-max-players'),
            creatorSuspect: requireElement('clue-creator-suspect'),
            createButton: requireElement('clue-create-button'),
            createMessage: requireElement('clue-create-message'),
            createdLinks: requireElement('clue-created-links'),
            createdInvite: requireElement('clue-created-invite'),
            copyInvite: requireElement('clue-copy-invite'),
            openGame: requireElement('clue-open-game'),
            games: requireElement('clue-games-list'),
            inviteForm: requireElement('clue-invite-form'),
            inviteValue: requireElement('clue-invite-value'),
            inviteSuspect: requireElement('clue-invite-suspect'),
            claimInvite: requireElement('clue-claim-invite'),
            inviteMessage: requireElement('clue-invite-message'),
            recoveryForm: requireElement('clue-recovery-form'),
            recoveryValue: requireElement('clue-recovery-value'),
            recoverSeat: requireElement('clue-recover-seat'),
            recoveryMessage: requireElement('clue-recovery-message'),
        };
    }

    /** @param {HTMLElement} element @param {string} text @param {string} [tone] */
    message(element, text, tone = '') {
        element.textContent = text;
        element.dataset.tone = tone;
    }

    /** @param {unknown} error @param {string} fallback */
    errorMessage(error, fallback) {
        if (error instanceof ClueApiError) {
            const known = {
                link_not_found: 'That invitation is invalid or expired.',
                link_expired: 'That invitation has expired. Ask the host for a new one.',
                link_revoked: 'That invitation was revoked. Ask the host for a new one.',
                seat_unavailable: 'That table has no open seats.',
                suspect_unavailable: 'That suspect is already taken. Choose another suspect.',
                identity_already_seated: 'You already have a seat at this table.',
                rejoin_not_found: 'That recovery token is invalid or has already been replaced.',
                game_not_found: 'That Clue game could not be found.',
            };
            if (Object.prototype.hasOwnProperty.call(known, error.code)) {
                return /** @type {Record<string, string>} */ (known)[error.code];
            }
        }
        return error instanceof Error && error.message.trim() !== '' ? error.message : fallback;
    }

    /** @param {unknown} value */
    suspect(value) {
        return typeof value === 'string' && SUSPECTS.includes(value) ? value : 'scarlett';
    }

    /** @param {unknown} bundle */
    saveBundle(bundle) {
        if (!bundle || typeof bundle !== 'object' || !('game' in bundle)) {
            throw new Error('The Clue service did not return a game.');
        }
        const value = /** @type {{game?: any, play_url?: unknown, spectate_url?: unknown, rejoin_token?: unknown}} */ (bundle);
        if (!value.game || typeof value.game.id !== 'string' || value.game.id === '') {
            throw new Error('The Clue service did not return a game id.');
        }
        saveClueLinks(value.game.id, value);
        return value;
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

    cleanSecretParameters() {
        const url = new URL(window.location.href);
        url.searchParams.delete('invite');
        url.searchParams.delete('rejoin');
        window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
    }

    /** @param {string} id */
    navigateToGame(id) {
        this.cleanSecretParameters();
        window.location.assign(gameHref(id));
    }

    /** @param {unknown} game */
    viewerSuspect(game) {
        if (!game || typeof game !== 'object') return '';
        const value = /** @type {{viewer?: {seat_number?: unknown}, players?: Array<{seat_number?: unknown, suspect?: unknown}>}} */ (game);
        if (!value.viewer || !Array.isArray(value.players)) return '';
        const seat = value.viewer.seat_number;
        const player = value.players.find((candidate) => candidate.seat_number === seat);
        return typeof player?.suspect === 'string' ? player.suspect : '';
    }

    /** @param {unknown} payload */
    normalizeGames(payload) {
        return Array.isArray(payload) ? payload : [];
    }

    /** @param {unknown[]} games */
    renderGames(games) {
        this.elements.games.replaceChildren();
        if (games.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'clue-state';
            empty.textContent = 'No saved Clue games yet. Create a case above or claim an invitation.';
            this.elements.games.append(empty);
            return;
        }

        const grid = document.createElement('div');
        grid.className = 'clue-game-grid';
        games.forEach((game) => {
            if (!game || typeof game !== 'object') return;
            const value = /** @type {{id?: unknown, players?: Array<{display_name?: unknown}>, max_players?: unknown, status?: unknown}} */ (game);
            const id = typeof value.id === 'string' ? value.id : '';
            const players = Array.isArray(value.players) ? value.players : [];
            const maximum = Number.isInteger(value.max_players) ? Number(value.max_players) : 0;
            const status = typeof value.status === 'string' ? value.status : 'unknown';
            const suspect = this.viewerSuspect(game);

            const article = document.createElement('article');
            article.className = 'clue-game-card';
            article.dataset.status = status;

            const kicker = document.createElement('span');
            kicker.className = 'clue-status';
            kicker.textContent = titleCase(status);
            const heading = document.createElement('h3');
            heading.textContent = suspect ? `${titleCase(suspect)}'s case` : 'Clue case';
            const occupancy = document.createElement('p');
            occupancy.textContent = `${players.length} of ${maximum} seats filled`;
            const names = document.createElement('p');
            names.className = 'clue-player-names';
            names.textContent = players.length > 0
                ? players.map((player) => typeof player?.display_name === 'string' ? player.display_name : 'Detective').join(', ')
                : 'Waiting for detectives';
            article.append(kicker, heading, occupancy, names);
            if (id !== '') {
                const link = document.createElement('a');
                link.className = 'clue-button';
                link.href = gameHref(id);
                link.textContent = 'Open game';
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
            this.renderGames(this.normalizeGames(await this.api.listGames()));
        } catch (error) {
            const message = document.createElement('p');
            message.className = 'clue-state';
            message.dataset.tone = 'error';
            message.textContent = this.errorMessage(error, 'Your saved games could not be loaded.');
            this.elements.games.replaceChildren(message);
        } finally {
            this.busy.games = false;
            this.elements.games.removeAttribute('aria-busy');
        }
    }

    async loadProfile() {
        try {
            const profile = await this.api.profile();
            if (profile && typeof profile.display_name === 'string') {
                this.elements.currentName.textContent = profile.display_name;
                this.elements.displayName.value = profile.display_name;
            }
        } catch (error) {
            this.message(this.elements.profileMessage, this.errorMessage(error, 'Your profile could not be loaded.'), 'error');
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
        this.elements.saveProfile.disabled = true;
        this.elements.profileForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.profileMessage, 'Saving your display name...', 'neutral');
        try {
            const profile = await this.api.updateProfile(displayName);
            this.elements.currentName.textContent = typeof profile?.display_name === 'string' ? profile.display_name : displayName;
            this.message(this.elements.profileMessage, 'Display name saved.', 'success');
            await this.refreshGames();
        } catch (error) {
            this.message(this.elements.profileMessage, this.errorMessage(error, 'The display name could not be saved.'), 'error');
        } finally {
            this.busy.profile = false;
            this.elements.saveProfile.disabled = false;
            this.elements.profileForm.removeAttribute('aria-busy');
        }
    }

    /** @param {Event} event */
    async createGame(event) {
        event.preventDefault();
        if (this.busy.create) return;
        this.busy.create = true;
        this.elements.createButton.disabled = true;
        this.elements.createForm.setAttribute('aria-busy', 'true');
        this.elements.createdLinks.hidden = true;
        this.message(this.elements.createMessage, 'Opening a new case...', 'neutral');
        try {
            const maximum = Number.parseInt(this.elements.maxPlayers.value, 10);
            const bundle = this.saveBundle(await this.api.createGame({
                max_players: maximum,
                suspect: this.suspect(this.elements.creatorSuspect.value),
            }));
            const invite = this.absoluteUrl(bundle.play_url);
            this.elements.createdInvite.value = invite;
            this.elements.openGame.href = gameHref(bundle.game.id);
            this.elements.createdLinks.hidden = false;
            this.message(this.elements.createMessage, `Case created for up to ${maximum} detectives. Share the invitation when you are ready.`, 'success');
            await this.refreshGames();
        } catch (error) {
            this.message(this.elements.createMessage, this.errorMessage(error, 'The Clue game could not be created.'), 'error');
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
            await navigator.clipboard.writeText(value);
            this.message(this.elements.createMessage, 'Invitation copied.', 'success');
        } catch (_error) {
            this.elements.createdInvite.focus();
            this.elements.createdInvite.select();
            this.message(this.elements.createMessage, 'Copy was unavailable. Select the invitation and copy it manually.', 'error');
        }
    }

    /** @param {Event} event */
    async claimInvite(event) {
        event.preventDefault();
        if (this.busy.claim) return;
        this.busy.claim = true;
        this.elements.claimInvite.disabled = true;
        this.elements.inviteForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.inviteMessage, 'Claiming your suspect...', 'neutral');
        try {
            const bundle = this.saveBundle(await claimInviteRequest(
                this.api,
                this.elements.inviteValue.value,
                this.suspect(this.elements.inviteSuspect.value),
            ));
            this.message(this.elements.inviteMessage, 'Seat claimed. Opening the case...', 'success');
            this.navigateToGame(bundle.game.id);
        } catch (error) {
            this.message(this.elements.inviteMessage, this.errorMessage(error, 'The invitation could not be claimed.'), 'error');
            this.busy.claim = false;
            this.elements.claimInvite.disabled = false;
            this.elements.inviteForm.removeAttribute('aria-busy');
        }
    }

    /** @param {Event} event */
    async recoverSeat(event) {
        event.preventDefault();
        if (this.busy.recovery) return;
        this.busy.recovery = true;
        this.elements.recoverSeat.disabled = true;
        this.elements.recoveryForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.recoveryMessage, 'Recovering your seat...', 'neutral');
        try {
            const bundle = this.saveBundle(await recoverSeatRequest(this.api, this.elements.recoveryValue.value));
            this.message(this.elements.recoveryMessage, 'Seat recovered. Opening the case...', 'success');
            this.navigateToGame(bundle.game.id);
        } catch (error) {
            this.message(this.elements.recoveryMessage, this.errorMessage(error, 'The seat could not be recovered.'), 'error');
            this.busy.recovery = false;
            this.elements.recoverSeat.disabled = false;
            this.elements.recoveryForm.removeAttribute('aria-busy');
        }
    }

    prefillSecretLinks() {
        const params = new URLSearchParams(window.location.search);
        const game = params.get('game') || '';
        const invite = params.get('invite') || '';
        const rejoin = params.get('rejoin') || '';
        if (invite !== '') this.elements.inviteValue.value = `${gameHref(game)}&invite=${encodeURIComponent(invite)}`;
        if (rejoin !== '') this.elements.recoveryValue.value = rejoinHref(game, rejoin);
    }

    init() {
        this.elements.profileForm.addEventListener('submit', (event) => void this.saveProfile(event));
        this.elements.createForm.addEventListener('submit', (event) => void this.createGame(event));
        this.elements.copyInvite.addEventListener('click', () => void this.copyCreatedInvite());
        this.elements.inviteForm.addEventListener('submit', (event) => void this.claimInvite(event));
        this.elements.recoveryForm.addEventListener('submit', (event) => void this.recoverSeat(event));
        this.prefillSecretLinks();
        void Promise.all([this.loadProfile(), this.refreshGames()]);
    }
}

const boot = () => {
    try {
        new ClueLobby().init();
    } catch (error) {
        const alert = document.getElementById('clue-lobby-alert');
        if (alert) {
            alert.hidden = false;
            alert.dataset.tone = 'error';
            alert.textContent = error instanceof Error ? error.message : 'The Clue lobby could not start.';
        }
    }
};

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
}
