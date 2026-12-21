import { HearthmereApi, HearthmereApiError, parseHearthmereLink, rejoinUrl, saveLinks } from './hearthmere-api.js';

/** @typedef {{id: string}} HearthmereGameRef */
/** @typedef {{game: HearthmereGameRef, play_url?: string, rejoin_token?: string}} HearthmereBundle */

/** @param {string} id */
const gameUrl = (id) => `/hearthmere/game.php?game=${encodeURIComponent(id)}`;
/** @param {unknown} value */
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

/** @param {HearthmereApi} api @param {string} value */
export const claimInviteRequest = (api, value) => {
    const parsed = parseHearthmereLink(value);
    if (!parsed?.invite) throw new Error('Paste a Hearthmere invitation link from this site.');
    return api.claimLink(parsed.invite);
};

/** @param {HearthmereApi} api @param {string} value */
export const recoverSeatRequest = (api, value) => {
    const parsed = parseHearthmereLink(value);
    if (!parsed?.rejoin) throw new Error('Paste a Hearthmere recovery link from this site.');
    return api.rejoin(parsed.rejoin);
};

export class HearthmereLobby {
    /** @param {HearthmereApi} [api] */
    constructor(api = new HearthmereApi()) {
        this.api = api;
        this.busy = { profile: false, create: false, claim: false, recovery: false, games: false };
        this.elements = this.resolveElements();
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const requireElement = (id) => {
            const element = document.getElementById(id);
            if (!element) throw new Error(`Hearthmere lobby initialization failed: missing #${id}.`);
            return element;
        };
        return {
            alert: requireElement('hearthmere-lobby-alert'), profileForm: requireElement('hearthmere-profile-form'),
            displayName: requireElement('hearthmere-display-name'), currentName: requireElement('hearthmere-current-name'),
            saveProfile: requireElement('hearthmere-save-profile'), profileMessage: requireElement('hearthmere-profile-message'),
            createForm: requireElement('hearthmere-create-form'), maxPlayers: requireElement('hearthmere-max-players'),
            createButton: requireElement('hearthmere-create-button'), createMessage: requireElement('hearthmere-create-message'),
            createdLinks: requireElement('hearthmere-created-links'), createdInvite: requireElement('hearthmere-created-invite'),
            copyInvite: requireElement('hearthmere-copy-invite'), openGame: requireElement('hearthmere-open-game'),
            games: requireElement('hearthmere-games-list'), inviteForm: requireElement('hearthmere-invite-form'),
            inviteValue: requireElement('hearthmere-invite-value'), claimInvite: requireElement('hearthmere-claim-invite'),
            inviteMessage: requireElement('hearthmere-invite-message'), recoveryForm: requireElement('hearthmere-recovery-form'),
            recoveryValue: requireElement('hearthmere-recovery-value'), recoverSeat: requireElement('hearthmere-recover-seat'),
            recoveryMessage: requireElement('hearthmere-recovery-message'),
        };
    }

    /** @param {HTMLElement} element @param {string} text @param {string} [tone] */
    message(element, text, tone = '') {
        element.textContent = text;
        element.dataset.tone = tone;
    }

    /** @param {unknown} error @param {string} fallback */
    errorMessage(error, fallback) {
        if (error instanceof HearthmereApiError) {
            const known = {
                link_not_found: 'That invitation is invalid or expired.', link_expired: 'That invitation has expired. Ask the host for a new one.',
                link_revoked: 'That invitation was revoked. Ask the host for a new one.', seat_unavailable: 'That table has no open seats.',
                identity_already_seated: 'You already have a seat at this table.', rejoin_not_found: 'That recovery link is invalid or has already been replaced.',
                game_not_found: 'That Hearthmere game could not be found.',
            };
            if (Object.prototype.hasOwnProperty.call(known, error.code)) return /** @type {Record<string, string>} */ (known)[error.code];
        }
        return error instanceof Error && error.message.trim() !== '' ? error.message : fallback;
    }

    /** @param {unknown} bundle @returns {HearthmereBundle} */
    saveBundle(bundle) {
        if (!bundle || typeof bundle !== 'object') throw new Error('The Hearthmere service did not return a game.');
        const value = /** @type {{game?: {id?: unknown}, play_url?: unknown, rejoin_token?: unknown}} */ (bundle);
        if (!value.game || typeof value.game.id !== 'string' || value.game.id === '') {
            throw new Error('The Hearthmere service did not return a game.');
        }
        saveLinks(value.game.id, value);
        return /** @type {HearthmereBundle} */ (value);
    }

    /** @param {unknown} value */
    absoluteUrl(value) {
        if (typeof value !== 'string' || value === '') return '';
        try { return new URL(value, window.location.origin).toString(); } catch (_error) { return ''; }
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
        window.location.assign(gameUrl(id));
    }

    /** @param {unknown} payload */
    renderGames(payload) {
        const games = Array.isArray(payload) ? payload : [];
        this.elements.games.replaceChildren();
        if (games.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'hearthmere-state';
            empty.textContent = 'No saved Hearthmere games yet. Create a settlement or accept an invitation.';
            this.elements.games.append(empty);
            return;
        }
        const grid = document.createElement('div');
        grid.className = 'hearthmere-game-grid';
        games.forEach((game) => {
            if (!game || typeof game !== 'object') return;
            const value = /** @type {{id?: unknown, seats?: Array<{display_name?: unknown}>, max_players?: unknown, status?: unknown}} */ (game);
            const id = typeof value.id === 'string' ? value.id : '';
            const seats = Array.isArray(value.seats) ? value.seats : [];
            const maximum = Number.isInteger(value.max_players) ? Number(value.max_players) : 0;
            const article = document.createElement('article');
            article.className = 'hearthmere-game-card';
            article.dataset.status = typeof value.status === 'string' ? value.status : 'unknown';
            const status = document.createElement('span');
            status.className = 'hearthmere-status';
            status.textContent = titleCase(article.dataset.status);
            const heading = document.createElement('h3');
            heading.textContent = 'Hearthmere settlement';
            const occupancy = document.createElement('p');
            occupancy.textContent = `${seats.length} of ${maximum} seats filled`;
            const names = document.createElement('p');
            names.className = 'hearthmere-seat-names';
            names.textContent = seats.length ? seats.map((seat) => typeof seat?.display_name === 'string' ? seat.display_name : 'Settler').join(', ') : 'Waiting for settlers';
            article.append(status, heading, occupancy, names);
            if (id !== '') {
                const link = document.createElement('a');
                link.className = 'hearthmere-button';
                link.href = gameUrl(id);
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
        try { this.renderGames(await this.api.listGames()); }
        catch (error) {
            const state = document.createElement('p');
            state.className = 'hearthmere-state';
            state.dataset.tone = 'error';
            state.textContent = this.errorMessage(error, 'Your saved games could not be loaded.');
            this.elements.games.replaceChildren(state);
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
        } catch (error) { this.message(this.elements.profileMessage, this.errorMessage(error, 'Your profile could not be loaded.'), 'error'); }
    }

    /** @param {Event} event */
    async saveProfile(event) {
        event.preventDefault();
        if (this.busy.profile) return;
        const name = this.elements.displayName.value.trim();
        if (name === '') { this.message(this.elements.profileMessage, 'Enter a display name before saving.', 'error'); return; }
        this.busy.profile = true;
        this.elements.saveProfile.disabled = true;
        this.elements.profileForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.profileMessage, 'Saving your display name...', 'neutral');
        try {
            const profile = await this.api.saveProfile(name);
            this.elements.currentName.textContent = typeof profile?.display_name === 'string' ? profile.display_name : name;
            this.message(this.elements.profileMessage, 'Display name saved.', 'success');
            await this.refreshGames();
        } catch (error) { this.message(this.elements.profileMessage, this.errorMessage(error, 'The display name could not be saved.'), 'error'); }
        finally { this.busy.profile = false; this.elements.saveProfile.disabled = false; this.elements.profileForm.removeAttribute('aria-busy'); }
    }

    /** @param {Event} event */
    async createGame(event) {
        event.preventDefault();
        if (this.busy.create) return;
        this.busy.create = true;
        this.elements.createButton.disabled = true;
        this.elements.createForm.setAttribute('aria-busy', 'true');
        this.elements.createdLinks.hidden = true;
        this.message(this.elements.createMessage, 'Preparing the shore...', 'neutral');
        try {
            const maximum = Number.parseInt(this.elements.maxPlayers.value, 10);
            if (![2, 3, 4].includes(maximum)) throw new Error('Choose two, three or four seats.');
            const bundle = this.saveBundle(await this.api.createGame(maximum));
            this.elements.createdInvite.value = this.absoluteUrl(bundle.play_url);
            this.elements.openGame.href = gameUrl(bundle.game.id);
            this.elements.createdLinks.hidden = false;
            this.message(this.elements.createMessage, `Settlement created for up to ${maximum} players.`, 'success');
            await this.refreshGames();
        } catch (error) { this.message(this.elements.createMessage, this.errorMessage(error, 'The Hearthmere game could not be created.'), 'error'); }
        finally { this.busy.create = false; this.elements.createButton.disabled = false; this.elements.createForm.removeAttribute('aria-busy'); }
    }

    async copyCreatedInvite() {
        if (this.elements.createdInvite.value === '') return;
        try { await navigator.clipboard.writeText(this.elements.createdInvite.value); this.message(this.elements.createMessage, 'Invitation copied.', 'success'); }
        catch (_error) { this.elements.createdInvite.focus(); this.elements.createdInvite.select(); this.message(this.elements.createMessage, 'Copy was unavailable. Select the invitation and copy it manually.', 'error'); }
    }

    /** @param {Event} event */
    async claimInvite(event) {
        event.preventDefault();
        if (this.busy.claim) return;
        this.busy.claim = true;
        this.elements.claimInvite.disabled = true;
        this.elements.inviteForm.setAttribute('aria-busy', 'true');
        this.message(this.elements.inviteMessage, 'Claiming your seat...', 'neutral');
        try {
            const bundle = this.saveBundle(await claimInviteRequest(this.api, this.elements.inviteValue.value));
            this.message(this.elements.inviteMessage, 'Seat claimed. Opening the settlement...', 'success');
            this.navigateToGame(bundle.game.id);
        } catch (error) {
            this.message(this.elements.inviteMessage, this.errorMessage(error, 'The invitation could not be claimed.'), 'error');
            this.busy.claim = false; this.elements.claimInvite.disabled = false; this.elements.inviteForm.removeAttribute('aria-busy');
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
            this.message(this.elements.recoveryMessage, 'Seat recovered. Opening the settlement...', 'success');
            this.navigateToGame(bundle.game.id);
        } catch (error) {
            this.message(this.elements.recoveryMessage, this.errorMessage(error, 'The seat could not be recovered.'), 'error');
            this.busy.recovery = false; this.elements.recoverSeat.disabled = false; this.elements.recoveryForm.removeAttribute('aria-busy');
        }
    }

    prefillSecretLinks() {
        const params = new URLSearchParams(window.location.search);
        const game = params.get('game') || '';
        const invite = params.get('invite') || '';
        const rejoin = params.get('rejoin') || '';
        if (game && invite) this.elements.inviteValue.value = `${gameUrl(game)}&invite=${encodeURIComponent(invite)}`;
        if (game && rejoin) this.elements.recoveryValue.value = rejoinUrl(game, rejoin);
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
    try { new HearthmereLobby().init(); }
    catch (error) {
        const alert = document.getElementById('hearthmere-lobby-alert');
        if (alert) { alert.hidden = false; alert.dataset.tone = 'error'; alert.textContent = error instanceof Error ? error.message : 'The Hearthmere lobby could not start.'; }
    }
};

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
    else boot();
}
