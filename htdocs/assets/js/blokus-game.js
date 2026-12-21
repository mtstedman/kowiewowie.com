import { BlokusApi, BlokusApiError } from './blokus-api.js';
import { BlokusBoardView, buildPlacementPayload, placementControlsEnabled } from './blokus-board.js';

const COLORS = ['blue', 'yellow', 'red', 'green'];
const POLL_MS = 5000;
const LINK_PREFIX = 'blokus.links.';
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());

export const mergeGameView = (previous, incoming) => {
    if (!incoming || typeof incoming !== 'object') return { game: previous, accepted: false, changed: false };
    const nextVersion = Number(incoming.state_version);
    const previousVersion = previous ? Number(previous.state_version) : -1;
    if (!Number.isInteger(nextVersion) || (previous && Number.isInteger(previousVersion) && nextVersion < previousVersion)) {
        return { game: previous, accepted: false, changed: false };
    }
    const game = { ...(previous || {}), ...incoming };
    if (previous && !Object.prototype.hasOwnProperty.call(incoming, 'state')) game.state = previous.state;
    if (previous && !Object.prototype.hasOwnProperty.call(incoming, 'piece_catalog')) game.piece_catalog = previous.piece_catalog;
    return { game, accepted: true, changed: !previous || nextVersion > previousVersion };
};

export const isConflictError = (error) => error?.status === 409 || ['state_conflict', 'stale_version', 'version_conflict'].includes(error?.error);

export const shouldAnnounceGameUpdate = (previous, current) => Boolean(previous && current && (
    previous.status !== current.status
    || Number(previous.state_version) < Number(current.state_version)
    || previous.state?.turn !== current.state?.turn
    || previous.state?.current_color !== current.state?.current_color
));

export class BlokusGameController {
    constructor(root, api = new BlokusApi()) {
        this.root = root;
        this.api = api;
        this.gameId = '';
        this.spectateToken = '';
        this.game = null;
        this.stateVersion = -1;
        this.loading = false;
        this.submitting = false;
        this.pollTimer = 0;
        this.selectionFits = false;
        this.selectionKey = null;
        this.loadError = '';
        this.placementError = '';
        this.elements = this.resolveElements();
        this.board = new BlokusBoardView(this.elements.board, this.elements.pieces, {
            onSelectionChange: (selection, fits) => {
                const nextKey = JSON.stringify(selection);
                if (this.selectionKey !== null && nextKey !== this.selectionKey) this.showError('', 'placement');
                this.selectionKey = nextKey;
                this.selectionFits = fits;
                this.renderControls();
            },
            onMessage: (text, tone) => this.message(this.elements.boardMessage, text, tone),
        });
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const get = (id) => { const element = document.getElementById(id); if (!element) throw new Error(`Missing #${id}.`); return element; };
        return {
            summary: get('blokus-game-summary'), error: get('blokus-game-error'), live: get('blokus-live-status'), turn: get('blokus-turn-status'), viewer: get('blokus-viewer-status'),
            rotate: get('blokus-rotate-button'), reflect: get('blokus-reflect-button'), clear: get('blokus-clear-button'), confirm: get('blokus-confirm-button'), zoom: get('blokus-board-zoom'),
            board: get('blokus-board'), boardMessage: get('blokus-board-message'), pieces: get('blokus-piece-list'), seats: get('blokus-seat-list'), skipped: get('blokus-skipped-colors'),
            result: get('blokus-result-section'), scores: get('blokus-score-list'), winners: get('blokus-winners'),
            invite: get('blokus-game-invite'), copyInvite: get('blokus-copy-game-invite'), spectate: get('blokus-game-spectate'), copySpectate: get('blokus-copy-game-spectate'),
            recovery: get('blokus-game-recovery'), copyRecovery: get('blokus-copy-game-recovery'), linksMessage: get('blokus-links-message'),
        };
    }

    message(element, text = '', tone = '') { element.textContent = text; element.dataset.tone = tone; }
    showError(text = '', source = 'load') {
        if (source === 'placement') this.placementError = text;
        else this.loadError = text;
        const visible = this.placementError || this.loadError;
        this.elements.error.hidden = visible === '';
        this.message(this.elements.error, visible, visible ? 'error' : '');
    }
    errorMessage(error, fallback) {
        const messages = {
            seat_required: 'Only a seated player can place a piece.', spectator_forbidden: 'Spectators cannot place pieces.', not_your_turn: 'It is not your turn.',
            game_not_active: 'The game is not active yet.', piece_unavailable: 'That piece is no longer in your supply.', game_not_found: 'That Blokus game was not found.',
        };
        const ruleMessages = {
            out_of_bounds: 'Part of that piece is outside the board.',
            overlap: 'That placement overlaps a piece already on the board.',
            own_edge_contact: 'Your pieces may touch only at corners, not along an edge.',
            own_corner_required: 'That piece must touch one of your pieces diagonally.',
            starting_corner_required: 'Your first piece must cover your color’s starting corner.',
        };
        if (error instanceof BlokusApiError && messages[error.error]) return messages[error.error];
        const rule = typeof error?.details?.rule === 'string' ? error.details.rule : '';
        if (rule && ruleMessages[rule]) return ruleMessages[rule];
        if (rule) return `The server rejected that placement: ${rule.replaceAll('_', ' ')}. Choose a new position and try again.`;
        return error instanceof Error && error.message ? error.message : fallback;
    }

    storageGet() { try { return JSON.parse(localStorage.getItem(`${LINK_PREFIX}${this.gameId}`) || '{}'); } catch { return {}; } }
    storageSet(values) { try { localStorage.setItem(`${LINK_PREFIX}${this.gameId}`, JSON.stringify({ ...this.storageGet(), ...values })); } catch { /* Optional persistence. */ } }
    absoluteUrl(value) { try { return value ? new URL(value, window.location.origin).toString() : ''; } catch { return ''; } }
    recoveryUrl(token) { return token ? `${window.location.origin}/blokus/game.php?game=${encodeURIComponent(this.gameId)}&rejoin=${encodeURIComponent(token)}` : ''; }

    persistSession(payload) {
        const game = payload?.game;
        if (!game?.id) throw new Error('The server did not return a Blokus game.');
        if (this.gameId && game.id !== this.gameId) throw new Error('That link belongs to another Blokus game.');
        this.gameId = game.id;
        const links = {};
        if (typeof payload.play_url === 'string' && payload.play_url !== '') links.play_url = this.absoluteUrl(payload.play_url);
        if (typeof payload.spectate_url === 'string' && payload.spectate_url !== '') links.spectate_url = this.absoluteUrl(payload.spectate_url);
        if (typeof payload.rejoin_token === 'string' && payload.rejoin_token !== '') links.recovery_url = this.recoveryUrl(payload.rejoin_token);
        this.storageSet(links);
        return game;
    }

    applyGame(incoming, { announce = true } = {}) {
        const previous = this.game;
        const merged = mergeGameView(previous, incoming);
        if (!merged.accepted) return false;
        const announceUpdate = shouldAnnounceGameUpdate(previous, merged.game);
        this.game = merged.game;
        this.stateVersion = Number(this.game.state_version);
        this.board.setGame(this.game);
        this.render();
        if (announce && announceUpdate) this.announce(previous);
        return merged.changed || announceUpdate;
    }

    player(color) { return (Array.isArray(this.game?.players) ? this.game.players : []).find((player) => player?.color === color) || null; }
    playerName(color) { const name = this.player(color)?.display_name; return typeof name === 'string' && name.trim() ? name : titleCase(color); }
    canPlace() { return placementControlsEnabled(this.game, this.submitting); }

    announce(previous) {
        const announcements = [];
        if (previous.status === 'waiting' && this.game?.status === 'active') {
            announcements.push(`Game started. ${this.playerName(this.game?.state?.current_color)} has the first turn.`);
            if (this.canPlace()) announcements.push('It is your turn.');
        } else {
            if (previous.state?.turn !== this.game?.state?.turn && this.game?.state?.current_color) announcements.push(`${this.playerName(this.game.state.current_color)} now has the turn.`);
            if (previous.state?.current_color !== this.game?.state?.current_color && this.canPlace()) announcements.push('It is your turn.');
        }
        if (previous.status !== 'finished' && this.game?.status === 'finished') announcements.push(this.winnerText());
        if (announcements.length) this.message(this.elements.live, announcements.join(' '), 'success');
    }

    render() {
        const status = this.game?.status || 'waiting';
        const current = this.game?.state?.current_color || '';
        this.elements.summary.textContent = status === 'waiting'
            ? `Waiting for ${Math.max(0, 4 - (this.game?.players?.length || 0))} more player${4 - (this.game?.players?.length || 0) === 1 ? '' : 's'}. The fourth claim starts the game.`
            : status === 'finished' ? this.winnerText() : `${this.playerName(current)} (${titleCase(current)}) is choosing a piece.`;
        this.elements.turn.textContent = status === 'active' ? `${titleCase(current)} to move` : titleCase(status);
        this.elements.turn.dataset.tone = this.canPlace() ? 'success' : 'neutral';
        const viewerColor = this.game?.viewer?.color;
        this.elements.viewer.textContent = viewerColor ? `Playing ${titleCase(viewerColor)}` : 'Spectating';
        this.renderSeats(); this.renderSkipped(); this.renderResult(); this.renderLinks(); this.renderControls();
    }

    renderSeats() {
        const fragment = document.createDocumentFragment();
        COLORS.forEach((color) => {
            const player = this.player(color);
            const item = document.createElement('li'); item.className = 'blokus-seat'; item.dataset.color = color;
            if (this.game?.state?.current_color === color && this.game?.status === 'active') item.setAttribute('aria-current', 'true');
            const swatch = document.createElement('span'); swatch.className = 'blokus-seat-swatch'; swatch.setAttribute('aria-label', `${titleCase(color)} color marker`);
            const name = document.createElement('strong'); name.textContent = player?.display_name || 'Open seat';
            const detail = document.createElement('span'); detail.className = 'blokus-seat-status';
            const remaining = this.game?.state?.remaining?.[color];
            detail.textContent = `${titleCase(color)}${player ? ` · ${Array.isArray(remaining) ? remaining.length : 21} pieces${this.game?.viewer?.color === color ? ' · You' : ''}` : ''}`;
            item.append(swatch, name, detail); fragment.append(item);
        });
        this.elements.seats.replaceChildren(fragment);
    }

    renderSkipped() {
        const skipped = Array.isArray(this.game?.state?.blocked) ? this.game.state.blocked : [];
        this.elements.skipped.textContent = `Skipped colors: ${skipped.length ? skipped.map(titleCase).join(', ') : 'none'}`;
    }

    winnerText() {
        const winners = Array.isArray(this.game?.state?.winners) ? this.game.state.winners : [];
        if (winners.length === 0) return 'The game is finished.';
        if (winners.length === 1) return `${this.playerName(winners[0])} (${titleCase(winners[0])}) wins.`;
        return `Tie: ${winners.map((color) => `${this.playerName(color)} (${titleCase(color)})`).join(' and ')}.`;
    }

    renderResult() {
        const finished = this.game?.status === 'finished'; this.elements.result.hidden = !finished;
        if (!finished) return;
        const fragment = document.createDocumentFragment();
        COLORS.forEach((color) => { const term = document.createElement('dt'); term.className = 'blokus-color-label'; term.dataset.color = color; term.textContent = titleCase(color); const value = document.createElement('dd'); value.textContent = String(Number(this.game?.state?.scores?.[color]) || 0); fragment.append(term, value); });
        this.elements.scores.replaceChildren(fragment); this.elements.winners.textContent = this.winnerText();
    }

    renderLinks() {
        const links = this.storageGet();
        this.elements.invite.value = links.play_url || '';
        this.elements.spectate.value = links.spectate_url || '';
        this.elements.recovery.value = links.recovery_url || '';
        this.elements.copyInvite.disabled = !links.play_url || this.game?.status !== 'waiting';
        this.elements.copySpectate.disabled = !links.spectate_url;
        this.elements.copyRecovery.disabled = !links.recovery_url || !this.game?.viewer?.color;
    }

    renderControls() {
        const enabled = this.canPlace();
        this.board.setInteractive(enabled);
        this.board.setBusy(this.submitting);
        this.elements.rotate.disabled = !enabled || !this.board.getPlacement();
        this.elements.reflect.disabled = !enabled || !this.board.getPlacement();
        this.elements.clear.disabled = !this.board.getPlacement() || this.submitting;
        this.elements.confirm.disabled = !enabled || !this.board.getPlacement() || !this.selectionFits;
        this.elements.reflect.setAttribute('aria-pressed', this.board.getPlacement()?.reflected ? 'true' : 'false');
    }

    async refresh({ force = false, quiet = false } = {}) {
        if (this.loading || this.submitting || !this.gameId) return;
        this.loading = true;
        if (!quiet) this.message(this.elements.boardMessage, 'Loading the latest board...', 'neutral');
        try {
            const game = await this.api.getGame(this.gameId, { sinceVersion: force || this.stateVersion < 0 ? undefined : this.stateVersion, token: this.spectateToken || undefined });
            this.applyGame(game);
            this.showError('', 'load');
            if (!quiet) this.message(this.elements.boardMessage, this.canPlace() ? 'Your turn. Choose a remaining piece.' : 'Board updated.', 'success');
        } catch (error) { this.showError(this.errorMessage(error, 'The Blokus game could not be loaded.')); }
        finally { this.loading = false; }
    }

    async submitPlacement() {
        if (this.submitting || !this.canPlace()) return false;
        const selection = this.board.getPlacement();
        if (!selection || !this.board.previewFits()) return false;
        const payload = buildPlacementPayload(selection, this.stateVersion);
        this.showError('', 'placement');
        this.submitting = true; this.renderControls(); this.message(this.elements.boardMessage, `Submitting ${payload.piece_id} at ${payload.x}, ${payload.y}...`, 'neutral');
        try {
            const game = await this.api.submitMove(this.gameId, {
                pieceId: payload.piece_id, rotation: payload.rotation, reflected: payload.reflected, x: payload.x, y: payload.y, expectedVersion: payload.expected_version,
            });
            this.applyGame(game); this.board.clearSelection(); this.selectionFits = false; this.showError('', 'placement');
            this.message(this.elements.boardMessage, 'Piece placed.', 'success'); return true;
        } catch (error) {
            const conflict = isConflictError(error);
            let message;
            if (conflict) {
                try { this.applyGame(await this.api.getGame(this.gameId, { token: this.spectateToken || undefined }), { announce: false }); } catch { /* Keep the conflict message and current preview. */ }
                message = 'The board changed before your placement arrived. The latest board is shown; reposition or confirm your preview again.';
            } else {
                message = this.errorMessage(error, 'The server rejected that placement. Choose a new position and try again.');
            }
            this.showError(message, 'placement');
            this.message(this.elements.boardMessage, message, 'error');
            return false;
        } finally { this.submitting = false; this.renderControls(); }
    }

    async copy(value) {
        if (!value) { this.message(this.elements.linksMessage, 'No link is available.', 'error'); return; }
        try { await navigator.clipboard.writeText(value); this.message(this.elements.linksMessage, 'Link copied.', 'success'); }
        catch { this.message(this.elements.linksMessage, 'Copy failed. Select the link and copy it manually.', 'error'); }
    }

    cleanSecret(name) { const url = new URL(window.location.href); url.searchParams.delete(name); window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`); }

    async restoreFromQuery() {
        const params = new URLSearchParams(window.location.search);
        const invite = params.get('invite') || '';
        const rejoin = params.get('rejoin') || '';
        this.spectateToken = params.get('spectate') || '';
        if (rejoin) {
            const payload = await this.api.rejoin(rejoin); const game = this.persistSession(payload); this.cleanSecret('rejoin'); this.applyGame(game, { announce: false });
            this.message(this.elements.boardMessage, 'Seat recovered. Your recovery token was rotated; save the new link.', 'success'); return true;
        }
        if (invite) {
            const payload = await this.api.claimLink(invite); const game = this.persistSession(payload); this.cleanSecret('invite'); this.applyGame(game, { announce: false });
            this.message(this.elements.boardMessage, `Seat claimed as ${titleCase(game.viewer?.color)}.`, 'success'); return true;
        }
        return false;
    }

    bind() {
        this.elements.rotate.addEventListener('click', () => this.board.rotate());
        this.elements.reflect.addEventListener('click', () => this.board.reflect());
        this.elements.clear.addEventListener('click', () => this.board.clearSelection());
        this.elements.confirm.addEventListener('click', () => void this.submitPlacement());
        this.elements.zoom.addEventListener('input', () => this.board.setScale(this.elements.zoom.value));
        this.elements.copyInvite.addEventListener('click', () => void this.copy(this.elements.invite.value));
        this.elements.copySpectate.addEventListener('click', () => void this.copy(this.elements.spectate.value));
        this.elements.copyRecovery.addEventListener('click', () => void this.copy(this.elements.recovery.value));
        document.addEventListener('visibilitychange', () => { if (!document.hidden) void this.refresh({ quiet: true }); });
    }

    async init() {
        this.gameId = new URLSearchParams(window.location.search).get('game') || '';
        if (!this.gameId) { this.showError('This Blokus link is missing a game id. Return to the lobby and open a game.'); return; }
        this.bind(); this.board.setScale(this.elements.zoom.value);
        try { const restored = await this.restoreFromQuery(); if (!restored) await this.refresh({ force: true }); }
        catch (error) { this.showError(this.errorMessage(error, 'That Blokus link could not be opened.')); }
        this.pollTimer = window.setInterval(() => void this.refresh({ quiet: true }), POLL_MS);
    }
}

if (typeof document !== 'undefined') {
    const root = document.querySelector('[data-blokus-game]');
    if (root) void new BlokusGameController(root).init();
}
