import { MahjongApi, MahjongApiError } from './mahjong-api.js';
import { MahjongBoardView } from './mahjong-board.js';

const POLL_MS = 5000;
const INVITE_PREFIX = 'wowie.mahjong.invite.';
const REJOIN_PREFIX = 'wowie.mahjong.rejoin.';
const GAME_ID_PATTERN = /^[A-Za-z0-9_-]{1,128}$/;
const SEATS = Object.freeze(['east', 'south', 'west', 'north']);
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
const actionsFor = (game) => Array.isArray(game?.legal_actions) ? game.legal_actions : (Array.isArray(game?.table?.legal_actions) ? game.table.legal_actions : []);

export const mergeMahjongGame = (previous, incoming) => {
    if (!incoming || typeof incoming !== 'object') return { game: previous, accepted: false, changed: false };
    const nextVersion = Number(incoming.state_version); const currentVersion = previous ? Number(previous.state_version) : -1;
    if (!Number.isInteger(nextVersion) || (previous && Number.isInteger(currentVersion) && nextVersion < currentVersion)) return { game: previous, accepted: false, changed: false };
    const game = { ...(previous || {}), ...incoming };
    if (previous?.table && !Object.prototype.hasOwnProperty.call(incoming, 'table')) game.table = previous.table;
    if (previous?.legal_actions && !Object.prototype.hasOwnProperty.call(incoming, 'legal_actions')) game.legal_actions = previous.legal_actions;
    if (previous?.moves && !Object.prototype.hasOwnProperty.call(incoming, 'moves')) game.moves = previous.moves;
    return { game, accepted: true, changed: !previous || nextVersion > currentVersion };
};

export const mahjongActionAvailability = (game, busy = false) => {
    const legal = !busy && game?.viewer?.owns_seat === true ? actionsFor(game) : [];
    const has = (type, claim = '') => legal.some((action) => action?.type === type && (claim === '' || action?.claim === claim));
    return {
        canDiscard: has('discard'), canKong: has('declare_kong') || has('claim', 'kong'),
        canWin: has('declare_win') || has('claim', 'win'), canPung: has('claim', 'pung'),
        canChow: has('claim', 'chow'), canPass: has('pass'), canResign: has('resign'),
    };
};

export class MahjongGameController {
    constructor(root, api = new MahjongApi()) {
        this.root = root; this.api = api; this.gameId = ''; this.game = null; this.stateVersion = -1;
        this.loading = false; this.submitting = false; this.linkBusy = false; this.pollTimer = 0; this.errorSource = '';
        this.elements = this.resolveElements();
        this.board = new MahjongBoardView(this.elements.board, {
            onSelectionChange: () => this.renderActions(),
            onMessage: (text, tone) => this.message(this.elements.boardMessage, text, tone),
        });
        this.visibilityHandler = () => { if (!document.hidden) this.refresh({ quiet: true }); };
        this.teardownHandler = () => window.clearInterval(this.pollTimer);
    }

    /** @returns {any} */
    resolveElements() {
        const required = (id) => { const element = document.getElementById(id); if (!element) throw new Error(`Mahjong game initialization failed: missing #${id}.`); return element; };
        const elements = {
            summary: required('mahjong-game-summary'), error: required('mahjong-game-error'), turnStatus: required('mahjong-turn-status'), seatStatus: required('mahjong-seat-status'),
            board: required('mahjong-board'), boardMessage: required('mahjong-board-message'), wall: required('mahjong-wall-remaining'), phase: required('mahjong-phase'), viewer: required('mahjong-viewer-player'),
            discardButton: required('mahjong-discard-button'), kongButton: required('mahjong-kong-button'), winButton: required('mahjong-win-button'), pungButton: required('mahjong-pung-button'), chowButton: required('mahjong-chow-button'), passButton: required('mahjong-pass-button'), resignButton: required('mahjong-resign-button'),
            resultSection: required('mahjong-result-section'), resultText: required('mahjong-result-text'), inviteSection: required('mahjong-invite-section'), inviteUrl: required('mahjong-invite-url'), newInviteButton: required('mahjong-new-invite-button'), copyInviteButton: required('mahjong-copy-invite-button'), inviteMessage: required('mahjong-invite-message'),
            watchUrl: required('mahjong-watch-url'), copyWatchButton: required('mahjong-copy-watch-button'), rejoinRow: required('mahjong-rejoin-row'), rejoinUrl: required('mahjong-game-rejoin-url'), copyRejoinButton: required('mahjong-copy-rejoin-button'), linksMessage: required('mahjong-links-message'), history: required('mahjong-history'), announcer: required('mahjong-announcer'),
            players: {},
        };
        SEATS.forEach((seat) => { elements.players[seat] = required(`mahjong-${seat}-player`); }); return elements;
    }

    message(element, text = '', tone = '') { element.textContent = text; element.dataset.tone = tone; }
    announce(text) { this.elements.announcer.textContent = ''; this.elements.announcer.textContent = text; }
    showError(text, source = 'load') {
        this.elements.error.hidden = text === ''; this.message(this.elements.error, text, text === '' ? '' : 'error');
        if (text !== '') this.message(this.elements.boardMessage, text, 'error'); this.errorSource = text === '' ? '' : source;
    }
    errorMessage(error, fallback) {
        const messages = { seat_required: 'Only a seated player can do that.', game_not_found: 'That Mahjong game was not found.', game_not_active: 'This game is not active.', not_your_turn: 'It is not your turn.', state_conflict: 'The table changed before that action arrived. The latest position is now shown.', illegal_discard: 'That tile cannot be discarded.', invalid_claim: 'That claim is not legal.', rejoin_not_found: 'That rejoin link is invalid or has been replaced.', rejoin_game_mismatch: 'That rejoin link belongs to another game.', network_error: 'The Mahjong service could not be reached.' };
        return error instanceof MahjongApiError && messages[error.error] ? messages[error.error] : (typeof error?.message === 'string' && error.message.trim() ? error.message : fallback);
    }
    storageGet(key) { try { return window.localStorage.getItem(key) || ''; } catch { return ''; } }
    storageSet(key, value) { try { window.localStorage.setItem(key, value); } catch { /* optional */ } }
    absoluteUrl(value) { try { return new URL(String(value || ''), window.location.origin).toString(); } catch { return ''; } }
    persistLink(prefix, link) { const value = link && typeof link === 'object' ? this.absoluteUrl(link.url) : ''; if (value && this.gameId) this.storageSet(`${prefix}${this.gameId}`, value); return value; }
    player(seat) { return (Array.isArray(this.game?.players) ? this.game.players : []).find((player) => player?.seat === seat) || null; }
    playerName(seat) { const name = this.player(seat)?.display_name; return typeof name === 'string' && name.trim() ? name : titleCase(seat); }
    ownsSeat() { return this.game?.viewer?.owns_seat === true; }
    readGameId() { const value = new URLSearchParams(window.location.search).get('id') || ''; return GAME_ID_PATTERN.test(value) ? value : ''; }
    readRejoinToken() { return new URLSearchParams(window.location.search).get('rejoin') || ''; }
    cleanRejoinToken() { const url = new URL(window.location.href); url.searchParams.delete('rejoin'); window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`); }
    watchUrl() { return this.gameId ? this.absoluteUrl(`/mahjong/game.php?id=${encodeURIComponent(this.gameId)}`) : ''; }

    async restoreSeatFromUrl() {
        const token = this.readRejoinToken(); if (!token) return null;
        this.message(this.elements.boardMessage, 'Restoring your Mahjong seat...', 'neutral');
        try {
            const game = await this.api.rejoin(token, this.gameId); this.persistLink(REJOIN_PREFIX, game?.rejoin_link); this.cleanRejoinToken(); this.applyGame(game, { announce: false });
            return { error: false, text: 'Seat restored. Keep your private rejoin link.' };
        } catch (error) { return { error: true, text: this.errorMessage(error, 'That rejoin link could not restore this seat.') }; }
    }

    applyGame(incoming, { announce = true } = {}) {
        const previous = this.game; const merged = mergeMahjongGame(previous, incoming); if (!merged.accepted) return false;
        this.game = merged.game; this.stateVersion = Number(this.game.state_version); this.board.setGame(this.game); this.render();
        if (announce && previous && merged.changed) this.announceChanges(previous); return merged.changed;
    }
    announceChanges(previous) {
        const messages = [];
        if (previous?.table?.last_discard?.tile?.id !== this.game?.table?.last_discard?.tile?.id && this.game?.table?.last_discard) messages.push(`${this.playerName(this.game.table.last_discard.seat)} discarded ${this.game.table.last_discard.tile.code}.`);
        if (previous?.viewer?.controls_current_turn !== true && this.game?.viewer?.controls_current_turn === true) messages.push('It is your turn.');
        if (previous?.status !== 'finished' && this.game?.status === 'finished') messages.push(this.resultText());
        if (messages.length) { const text = messages.join(' '); this.announce(text); this.message(this.elements.boardMessage, text, 'success'); }
    }
    render() {
        const status = this.game?.status || 'waiting'; const table = this.game?.table;
        this.elements.summary.textContent = status === 'waiting' ? 'Waiting for four players to take their seats.' : (status === 'finished' ? this.resultText() : `${this.playerName(table?.current_seat)} is playing.`);
        this.elements.turnStatus.textContent = status === 'active' ? `${titleCase(table?.current_seat)} · ${titleCase(table?.phase)}` : titleCase(status);
        this.elements.seatStatus.textContent = this.ownsSeat() ? `Playing ${titleCase(this.game?.viewer?.seat)}` : 'Watching';
        this.elements.wall.textContent = String(Number(table?.wall_remaining ?? this.game?.wall_remaining) || 0); this.elements.phase.textContent = titleCase(table?.phase || this.game?.phase || status);
        this.elements.viewer.textContent = this.ownsSeat() ? this.playerName(this.game.viewer.seat) : 'Spectator';
        SEATS.forEach((seat) => { const player = this.player(seat); this.elements.players[seat].textContent = player?.claimed ? this.playerName(seat) : 'Open seat'; });
        this.renderActions(); this.renderLinks(); this.renderHistory(); this.renderResult();
    }
    renderActions() {
        const available = mahjongActionAvailability(this.game, this.submitting);
        const controls = [['discardButton', available.canDiscard], ['kongButton', available.canKong], ['winButton', available.canWin], ['pungButton', available.canPung], ['chowButton', available.canChow], ['passButton', available.canPass], ['resignButton', available.canResign]];
        controls.forEach(([name, visible]) => { this.elements[name].hidden = !visible; this.elements[name].disabled = this.submitting; });
    }
    renderLinks() {
        const owns = this.ownsSeat(); const waiting = owns && this.game?.status === 'waiting'; this.elements.inviteSection.hidden = !waiting;
        this.elements.watchUrl.value = this.watchUrl(); this.elements.copyWatchButton.disabled = !this.elements.watchUrl.value;
        if (waiting) { this.elements.inviteUrl.value = this.storageGet(`${INVITE_PREFIX}${this.gameId}`); this.elements.copyInviteButton.disabled = !this.elements.inviteUrl.value; this.elements.newInviteButton.disabled = this.linkBusy; }
        const rejoin = owns ? this.storageGet(`${REJOIN_PREFIX}${this.gameId}`) : ''; this.elements.rejoinRow.hidden = !owns; this.elements.rejoinUrl.value = rejoin; this.elements.copyRejoinButton.disabled = !rejoin;
    }
    renderHistory() {
        const moves = Array.isArray(this.game?.moves) ? this.game.moves : []; const fragment = document.createDocumentFragment();
        if (!moves.length) { const item = document.createElement('li'); item.textContent = 'No moves yet.'; fragment.append(item); }
        moves.forEach((move, index) => { const item = document.createElement('li'); item.textContent = `${index + 1}. ${titleCase(move?.seat)} ${titleCase(move?.type || move?.action || 'move')}`; fragment.append(item); });
        this.elements.history.replaceChildren(fragment);
    }
    resultText() {
        if (this.game?.termination === 'wall_exhausted') return 'The wall was exhausted. The hand is drawn.';
        if (this.game?.termination === 'resign') return `${this.playerName(this.game?.winner_seat)} wins by resignation.`;
        return this.game?.winner_seat ? `${this.playerName(this.game.winner_seat)} wins the hand.` : 'The hand has ended.';
    }
    renderResult() { const finished = this.game?.status === 'finished'; this.elements.resultSection.hidden = !finished; this.elements.resultText.textContent = finished ? this.resultText() : ''; }

    legal(type, claim = '') { return actionsFor(this.game).filter((action) => action?.type === type && (!claim || action?.claim === claim)); }
    chosenAction(kind) {
        const ids = this.board.selectedTileIds();
        if (kind === 'discard') return this.legal('discard').find((action) => ids.length === 1 && Number(action.tile_id) === ids[0]) || null;
        if (kind === 'kong') return this.legal('declare_kong').find((action) => ids.length === 1 && Number(action.tile_id) === ids[0]) || this.legal('claim', 'kong').find((action) => this.board.matchesSelection(action)) || null;
        if (kind === 'win') return this.legal('declare_win')[0] || this.legal('claim', 'win')[0] || null;
        if (kind === 'pung' || kind === 'chow') return this.legal('claim', kind).find((action) => this.board.matchesSelection(action)) || null;
        if (kind === 'pass' || kind === 'resign') return this.legal(kind)[0] || null;
        return null;
    }
    async runAction(kind) {
        if (this.submitting) return false; const action = this.chosenAction(kind);
        if (!action) { this.message(this.elements.boardMessage, ['discard', 'kong', 'pung', 'chow'].includes(kind) ? 'Select the tile or tiles for that action.' : 'That action is not currently legal.', 'error'); return false; }
        if (kind === 'resign' && !window.confirm('Resign this Mahjong game?')) return false;
        this.submitting = true; this.board.setBusy(true); this.renderActions(); this.message(this.elements.boardMessage, `${titleCase(kind)} in progress...`, 'neutral');
        try {
            const expectedVersion = action.type === 'resign' ? undefined : this.stateVersion;
            const game = await this.api.submitAction(this.gameId, action, expectedVersion); this.board.clearSelection({ render: false }); this.applyGame(game); this.showError(''); return true;
        } catch (error) {
            const text = this.errorMessage(error, 'That Mahjong action failed.');
            if (error?.status === 409 && error?.error === 'state_conflict') await this.refresh({ force: true, quiet: true });
            this.showError(text, 'action'); return false;
        } finally { this.submitting = false; this.board.setBusy(false); this.renderActions(); }
    }

    async createInvite() {
        if (this.linkBusy || !this.ownsSeat() || this.game?.status !== 'waiting') return false; this.linkBusy = true; this.renderLinks();
        try { const link = await this.api.createLink(this.gameId); const url = this.persistLink(INVITE_PREFIX, link); this.elements.inviteUrl.value = url; this.message(this.elements.inviteMessage, 'Invitation ready.', 'success'); return true; }
        catch (error) { this.message(this.elements.inviteMessage, this.errorMessage(error, 'An invitation could not be created.'), 'error'); return false; }
        finally { this.linkBusy = false; this.renderLinks(); }
    }
    async copy(value, target, success) { try { await navigator.clipboard.writeText(value); this.message(target, success, 'success'); return true; } catch { this.message(target, 'Copy failed. Select the link and copy it manually.', 'error'); return false; } }
    async refresh({ force = false, quiet = false } = {}) {
        if (this.loading || (!force && this.submitting) || !this.gameId) return false; this.loading = true; if (!quiet) this.message(this.elements.boardMessage, 'Loading the latest table...', 'neutral');
        try {
            const game = await this.api.getGame(this.gameId, { sinceVersion: force || this.stateVersion < 0 ? undefined : this.stateVersion }); const changed = this.applyGame(game);
            if (this.errorSource === 'load') this.showError(''); if (!quiet) this.message(this.elements.boardMessage, this.game?.viewer?.controls_current_turn ? 'Your turn.' : 'Table updated.', 'success'); return changed;
        } catch (error) { if (this.errorSource !== 'action') this.showError(this.errorMessage(error, 'The Mahjong game could not be loaded.'), 'load'); return false; }
        finally { this.loading = false; }
    }
    startPolling() { window.clearInterval(this.pollTimer); this.pollTimer = window.setInterval(() => this.refresh({ quiet: true }), POLL_MS); }
    bind() {
        ['discard', 'kong', 'win', 'pung', 'chow', 'pass', 'resign'].forEach((kind) => this.elements[`${kind}Button`].addEventListener('click', () => this.runAction(kind)));
        this.elements.newInviteButton.addEventListener('click', () => this.createInvite());
        this.elements.copyInviteButton.addEventListener('click', () => this.copy(this.elements.inviteUrl.value, this.elements.inviteMessage, 'Invitation copied.'));
        this.elements.copyWatchButton.addEventListener('click', () => this.copy(this.elements.watchUrl.value, this.elements.linksMessage, 'Watch link copied.'));
        this.elements.copyRejoinButton.addEventListener('click', () => this.copy(this.elements.rejoinUrl.value, this.elements.linksMessage, 'Rejoin link copied.'));
        document.addEventListener('visibilitychange', this.visibilityHandler); window.addEventListener('beforeunload', this.teardownHandler);
    }
    async init() {
        this.bind(); this.gameId = this.readGameId(); if (!this.gameId) { this.showError('Open a Mahjong game with a valid game id.'); return; }
        const rejoin = await this.restoreSeatFromUrl(); await this.refresh({ force: true, quiet: rejoin !== null });
        if (rejoin?.error) this.showError(rejoin.text, 'action'); else if (rejoin) this.message(this.elements.boardMessage, rejoin.text, 'success'); this.startPolling();
    }
}

const root = typeof document === 'undefined' ? null : document.querySelector('[data-mahjong-game]');
if (typeof HTMLElement !== 'undefined' && root instanceof HTMLElement) new MahjongGameController(root).init();
