import { BlokusApi, BlokusApiError } from './blokus-api.js';

const COLORS = ['blue', 'yellow', 'red', 'green'];
const LINK_PREFIX = 'blokus.links.';
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

export const gameUrl = (id) => `/blokus/game.php?game=${encodeURIComponent(id)}`;

export const tokenFromValue = (value, parameter) => {
    const trimmed = String(value || '').trim();
    if (trimmed === '') throw new Error('Enter a link or token.');
    const origin = typeof window === 'undefined' ? 'https://example.test' : window.location.origin;
    try {
        const url = new URL(trimmed, origin);
        if (url.origin === origin) return url.searchParams.get(parameter) || trimmed;
    } catch { /* Treat the value as a raw token. */ }
    return trimmed;
};

export const claimInviteRequest = (api, value) => api.claimLink(tokenFromValue(value, 'invite'));
export const recoverSeatRequest = (api, value) => api.rejoin(tokenFromValue(value, 'rejoin'));

export class BlokusLobby {
    constructor(api = new BlokusApi()) {
        this.api = api;
        this.busy = false;
        this.elements = this.resolveElements();
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const get = (id) => { const element = document.getElementById(id); if (!element) throw new Error(`Missing #${id}.`); return element; };
        return {
            alert: get('blokus-lobby-alert'), create: get('blokus-create-button'), createMessage: get('blokus-create-message'), createdLinks: get('blokus-created-links'),
            createdInvite: get('blokus-created-invite'), copyCreatedInvite: get('blokus-copy-created-invite'), openCreated: get('blokus-open-created-game'), games: get('blokus-games-list'),
            profileForm: get('blokus-profile-form'), displayName: get('blokus-display-name'), saveProfile: get('blokus-save-profile'), currentName: get('blokus-current-name'), profileMessage: get('blokus-profile-message'),
            inviteForm: get('blokus-invite-form'), inviteValue: get('blokus-invite-value'), claimInvite: get('blokus-claim-invite'), inviteMessage: get('blokus-invite-message'),
            recoveryForm: get('blokus-recovery-form'), recoveryValue: get('blokus-recovery-value'), recoverSeat: get('blokus-recover-seat'), recoveryMessage: get('blokus-recovery-message'),
        };
    }

    message(element, text = '', tone = '') { element.textContent = text; element.dataset.tone = tone; }
    errorMessage(error, fallback) {
        const known = { link_not_found: 'That invite is invalid or expired.', seat_unavailable: 'All four colors are already seated.', identity_already_seated: 'You already have a color in this game.', rejoin_not_found: 'That recovery token is invalid or has already been rotated.' };
        return error instanceof BlokusApiError && known[error.error] ? known[error.error] : (error instanceof Error && error.message ? error.message : fallback);
    }

    absoluteUrl(value) { try { return value ? new URL(value, window.location.origin).toString() : ''; } catch { return ''; } }
    storageGet(id) { try { return JSON.parse(localStorage.getItem(`${LINK_PREFIX}${id}`) || '{}'); } catch { return {}; } }
    storageSet(id, values) { try { localStorage.setItem(`${LINK_PREFIX}${id}`, JSON.stringify({ ...this.storageGet(id), ...values })); } catch { /* Optional persistence. */ } }
    persistSession(payload) {
        const game = payload?.game;
        if (!game?.id) throw new Error('The server did not return a Blokus game.');
        const values = {};
        if (typeof payload.play_url === 'string' && payload.play_url !== '') values.play_url = this.absoluteUrl(payload.play_url);
        if (typeof payload.spectate_url === 'string' && payload.spectate_url !== '') values.spectate_url = this.absoluteUrl(payload.spectate_url);
        if (typeof payload.rejoin_token === 'string' && payload.rejoin_token !== '') values.recovery_url = this.absoluteUrl(`${gameUrl(game.id)}&rejoin=${encodeURIComponent(payload.rejoin_token)}`);
        this.storageSet(game.id, values);
        return { game, ...this.storageGet(game.id) };
    }

    async copy(value, element) {
        if (!value) return;
        try { await navigator.clipboard.writeText(value); this.message(element, 'Link copied.', 'success'); }
        catch { this.message(element, 'Copy failed. Select the link and copy it manually.', 'error'); }
    }

    renderGames(games) {
        this.elements.games.replaceChildren();
        if (!Array.isArray(games) || games.length === 0) {
            const empty = document.createElement('p'); empty.className = 'blokus-state'; empty.textContent = 'No saved Blokus games yet.'; this.elements.games.append(empty); return;
        }
        const grid = document.createElement('div'); grid.className = 'blokus-game-grid';
        games.forEach((game) => {
            const article = document.createElement('article'); article.className = 'blokus-game-card';
            const heading = document.createElement('h3'); heading.textContent = `${titleCase(game.status)} game`;
            const seats = document.createElement('p'); seats.textContent = `${Array.isArray(game.players) ? game.players.length : 0} of 4 seats filled`;
            const viewer = document.createElement('p'); viewer.className = 'blokus-color-label'; viewer.dataset.color = game.viewer?.color || ''; viewer.textContent = game.viewer?.color ? `You are ${titleCase(game.viewer.color)}` : 'Spectating';
            const link = document.createElement('a'); link.className = 'blokus-button'; link.href = gameUrl(game.id); link.textContent = 'Open game';
            article.append(heading, seats, viewer, link); grid.append(article);
        });
        this.elements.games.append(grid);
    }

    async refreshGames() {
        try { const result = await this.api.listGames(); this.renderGames(result?.games); }
        catch (error) { this.elements.games.replaceChildren(Object.assign(document.createElement('p'), { className: 'blokus-state', textContent: this.errorMessage(error, 'Your games could not be loaded.') })); }
    }

    async loadProfile() {
        try { const profile = await this.api.getProfile(); if (typeof profile?.display_name === 'string') { this.elements.currentName.textContent = profile.display_name; this.elements.displayName.value = profile.display_name; } }
        catch (error) { this.message(this.elements.profileMessage, this.errorMessage(error, 'Your profile could not be loaded.'), 'error'); }
    }

    async createGame() {
        if (this.busy) return;
        this.busy = true; this.elements.create.disabled = true; this.message(this.elements.createMessage, 'Creating a four-player table...', 'neutral');
        try {
            const session = this.persistSession(await this.api.createGame());
            this.elements.createdInvite.value = session.play_url;
            this.elements.openCreated.href = gameUrl(session.game.id);
            this.elements.createdLinks.hidden = false;
            this.message(this.elements.createMessage, 'Game created. Share the invite with the next player.', 'success');
            await this.refreshGames();
        } catch (error) { this.message(this.elements.createMessage, this.errorMessage(error, 'The game could not be created.'), 'error'); }
        finally { this.busy = false; this.elements.create.disabled = false; }
    }

    async saveProfile(event) {
        event.preventDefault(); const name = this.elements.displayName.value.trim();
        if (!name) { this.message(this.elements.profileMessage, 'Enter a display name.', 'error'); return; }
        this.elements.saveProfile.disabled = true;
        try { const profile = await this.api.updateProfile(name); this.elements.currentName.textContent = profile?.display_name || name; this.message(this.elements.profileMessage, 'Display name saved.', 'success'); await this.refreshGames(); }
        catch (error) { this.message(this.elements.profileMessage, this.errorMessage(error, 'The display name could not be saved.'), 'error'); }
        finally { this.elements.saveProfile.disabled = false; }
    }

    async claimInvite(event) {
        event?.preventDefault(); this.elements.claimInvite.disabled = true; this.message(this.elements.inviteMessage, 'Claiming the next open color...', 'neutral');
        try { const session = this.persistSession(await claimInviteRequest(this.api, this.elements.inviteValue.value)); window.location.assign(gameUrl(session.game.id)); }
        catch (error) { this.message(this.elements.inviteMessage, this.errorMessage(error, 'The invite could not be claimed.'), 'error'); this.elements.claimInvite.disabled = false; }
    }

    async recover(event) {
        event.preventDefault(); this.elements.recoverSeat.disabled = true; this.message(this.elements.recoveryMessage, 'Recovering your seat...', 'neutral');
        try { const session = this.persistSession(await recoverSeatRequest(this.api, this.elements.recoveryValue.value)); window.location.assign(gameUrl(session.game.id)); }
        catch (error) { this.message(this.elements.recoveryMessage, this.errorMessage(error, 'The seat could not be recovered.'), 'error'); this.elements.recoverSeat.disabled = false; }
    }

    async claimQueryInvite() {
        const token = new URLSearchParams(window.location.search).get('invite');
        if (!token) return false;
        this.elements.inviteValue.value = token;
        await this.claimInvite();
        return true;
    }

    init() {
        this.elements.create.addEventListener('click', () => void this.createGame());
        this.elements.copyCreatedInvite.addEventListener('click', () => void this.copy(this.elements.createdInvite.value, this.elements.createMessage));
        this.elements.profileForm.addEventListener('submit', (event) => void this.saveProfile(event));
        this.elements.inviteForm.addEventListener('submit', (event) => void this.claimInvite(event));
        this.elements.recoveryForm.addEventListener('submit', (event) => void this.recover(event));
        void this.claimQueryInvite().then((redirecting) => { if (!redirecting) void Promise.all([this.loadProfile(), this.refreshGames()]); });
    }
}

if (typeof document !== 'undefined') {
    const root = document.querySelector('[data-blokus-lobby]');
    if (root) new BlokusLobby().init();
}
