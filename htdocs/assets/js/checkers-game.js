import { CheckersApi, CheckersApiError } from './checkers-api.js';
import { CheckersBoardView } from './checkers-board.js';

const POLL_MS = 5000;
const NOTIFICATION_KEY = 'wowie.checkers.turnNotificationsEnabled';
const INVITE_PREFIX = 'wowie.checkers.invite.';
const REJOIN_PREFIX = 'wowie.checkers.rejoin.';
const GAME_ID_PATTERN = /^[A-Za-z0-9_-]{1,128}$/;

const titleCase = (value) => {
    const text = String(value || '').replaceAll('_', ' ').trim();
    return text === '' ? 'Unknown' : text.replace(/\b\w/g, (letter) => letter.toUpperCase());
};

const formatClock = (milliseconds) => {
    const seconds = Math.floor(Math.max(0, Number(milliseconds) || 0) / 1000);
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remainder = seconds % 60;
    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${String(remainder).padStart(2, '0')}`
        : `${minutes}:${String(remainder).padStart(2, '0')}`;
};

export class CheckersGameController {
    constructor(root, api = new CheckersApi()) {
        this.root = root;
        this.api = api;
        this.gameId = '';
        this.game = null;
        this.stateVersion = -1;
        this.loading = false;
        this.submitting = false;
        this.pollTimer = 0;
        this.clockTimer = 0;
        this.clockReceivedAt = 0;
        this.notificationsEnabled = false;
        this.elements = this.resolveElements();
        this.board = new CheckersBoardView(this.elements.board, {
            onMove: (path) => this.submitMove(path),
            onMessage: (message, tone) => this.message(this.elements.boardMessage, message, tone),
        });
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const byId = (id) => document.getElementById(id);
        return {
            summary: byId('checkers-game-summary'), error: byId('checkers-game-error'),
            turnStatus: byId('checkers-turn-status'), seatStatus: byId('checkers-seat-status'),
            takebackButton: byId('checkers-takeback-button'), declineButton: byId('checkers-decline-takeback-button'),
            resignButton: byId('checkers-resign-button'), board: byId('checkers-board'), boardMessage: byId('checkers-board-message'),
            blackPlayer: byId('checkers-black-player'), redPlayer: byId('checkers-red-player'), viewerPlayer: byId('checkers-viewer-player'),
            blackClock: byId('checkers-black-clock'), redClock: byId('checkers-red-clock'), captured: byId('checkers-captured-counts'),
            resultSection: byId('checkers-result-section'), resultText: byId('checkers-result-text'),
            inviteSection: byId('checkers-invite-section'), inviteUrl: byId('checkers-game-invite-url'),
            copyInviteButton: byId('checkers-copy-game-invite-button'), newInviteButton: byId('checkers-new-game-invite-button'), inviteMessage: byId('checkers-game-invite-message'),
            linksSection: byId('checkers-links-section'), spectatorUrl: byId('checkers-spectator-url'),
            createSpectatorButton: byId('checkers-create-spectator-button'), copySpectatorButton: byId('checkers-copy-spectator-button'),
            rejoinUrl: byId('checkers-game-rejoin-url'), copyRejoinButton: byId('checkers-copy-game-rejoin-button'), linksMessage: byId('checkers-links-message'),
            profileForm: byId('checkers-game-profile-form'), displayName: byId('checkers-game-display-name'), saveNameButton: byId('checkers-game-save-name-button'),
            notificationToggle: byId('checkers-turn-notifications'), profileMessage: byId('checkers-profile-message'), moveList: byId('checkers-move-list'),
        };
    }

    message(element, text = '', tone = '') {
        if (!element) return;
        element.textContent = text;
        element.dataset.tone = tone;
    }

    showError(text) {
        this.elements.error.hidden = text === '';
        this.message(this.elements.error, text, 'error');
        if (text !== '') this.message(this.elements.boardMessage, text, 'error');
    }

    errorMessage(error, fallback) {
        const messages = {
            seat_required: 'Only a seated player can do that.',
            game_not_found: 'That checkers game was not found.',
            game_not_active: 'This game is not active.',
            not_your_turn: 'It is not your turn.',
            state_conflict: 'The board changed before your move arrived. The latest position is now shown.',
            illegal_move: `That move is not legal${typeof error?.details?.rule === 'string' ? ` (${error.details.rule})` : ''}.`,
            takeback_unavailable: 'A takeback is not available right now.',
            takeback_already_requested: 'A takeback has already been requested.',
            seat_unavailable: 'The invited seat is no longer available.',
            rejoin_game_mismatch: 'That rejoin link belongs to another game.',
        };
        return error instanceof CheckersApiError && messages[error.error]
            ? messages[error.error]
            : (typeof error?.message === 'string' && error.message.trim() !== '' ? error.message : fallback);
    }

    storageGet(key) {
        try { return window.localStorage.getItem(key) || ''; } catch { return ''; }
    }

    storageSet(key, value) {
        try { window.localStorage.setItem(key, value); } catch { /* The game remains playable without storage. */ }
    }

    absoluteUrl(value) {
        try { return new URL(String(value || ''), window.location.origin).toString(); } catch { return ''; }
    }

    player(color) {
        return (Array.isArray(this.game?.players) ? this.game.players : []).find((player) => player?.color === color) || null;
    }

    playerName(color) {
        const player = this.player(color);
        const name = typeof player?.display_name === 'string' ? player.display_name.trim() : '';
        return name || titleCase(color);
    }

    viewerColor() {
        return ['black', 'red'].includes(this.game?.viewer?.seat_color) ? this.game.viewer.seat_color : '';
    }

    ownsSeat() {
        return this.game?.viewer?.owns_seat === true;
    }

    controlsTurn() {
        return this.game?.viewer?.controls_current_turn === true && this.game?.status === 'active';
    }

    readGameId() {
        const value = new URLSearchParams(window.location.search).get('id') || '';
        return GAME_ID_PATTERN.test(value) ? value : '';
    }

    readRejoinToken() {
        return new URLSearchParams(window.location.search).get('rejoin') || '';
    }

    cleanRejoinToken() {
        const url = new URL(window.location.href);
        url.searchParams.delete('rejoin');
        window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
    }

    persistRejoin(link) {
        const url = link && typeof link === 'object' ? this.absoluteUrl(link.url) : '';
        if (url !== '') this.storageSet(`${REJOIN_PREFIX}${this.gameId}`, url);
        return url;
    }

    async restoreSeatFromUrl() {
        const token = this.readRejoinToken();
        if (token === '') return null;
        this.message(this.elements.boardMessage, 'Restoring your checkers seat...', 'neutral');
        try {
            const game = await this.api.rejoinGame(token, this.gameId);
            this.persistRejoin(game?.rejoin_link);
            this.cleanRejoinToken();
            this.applyGame(game, { announce: false });
            return { text: 'Seat restored. Save the rejoin link shown on this page.', tone: 'success', error: false };
        } catch (error) {
            return { text: this.errorMessage(error, 'That rejoin link could not restore this seat.'), tone: 'error', error: true };
        }
    }

    async loadProfile() {
        try {
            const profile = await this.api.getProfile();
            const name = typeof profile?.display_name === 'string' ? profile.display_name : '';
            this.elements.displayName.value = name;
        } catch {
            // The board does not depend on profile editing.
        }
    }

    mergeGame(incoming) {
        return { ...(this.game || {}), ...(incoming || {}) };
    }

    applyGame(incoming, { announce = true } = {}) {
        if (!incoming || typeof incoming !== 'object') return false;
        const version = Number(incoming.state_version);
        if (!Number.isInteger(version) || version < this.stateVersion) return false;

        const previous = this.game;
        const changed = previous === null || version > this.stateVersion;
        if (incoming.clock && typeof incoming.clock === 'object') this.clockReceivedAt = Date.now();
        this.game = this.mergeGame(incoming);
        this.stateVersion = version;
        if (!changed) {
            this.renderClocks();
            return false;
        }

        this.board.setGame(this.game);
        this.renderGame();
        if (announce && previous) this.announceChange(previous);
        return true;
    }

    announceChange(previous) {
        const announcements = [];
        const previousPly = Number(previous?.current_ply) || 0;
        const currentPly = Number(this.game?.current_ply) || 0;
        if (currentPly > previousPly && this.game?.last_move) {
            const captures = Array.isArray(this.game.last_move.captures) ? this.game.last_move.captures.length : 0;
            announcements.push(`${titleCase(this.game.last_move.color)} played ${this.game.last_move.notation || this.game.last_move.path?.join(' to ')}${captures ? ` and captured ${captures} piece${captures === 1 ? '' : 's'}` : ''}.`);
        }
        if (previous.viewer?.controls_current_turn !== true && this.controlsTurn()) {
            announcements.push('It is your turn.');
            this.notifyTurn();
        }
        if (previous.status !== 'finished' && this.game.status === 'finished') {
            announcements.push(this.resultText());
        }
        if (announcements.length > 0) this.message(this.elements.boardMessage, announcements.join(' '), 'success');
    }

    renderGame() {
        const status = this.game?.status || 'waiting';
        const side = this.game?.side_to_move || 'black';
        this.elements.summary.textContent = status === 'waiting'
            ? 'Waiting for the second player to claim the invite.'
            : (status === 'finished' ? this.resultText() : `${this.playerName(side)} has the move.`);
        this.elements.turnStatus.textContent = status === 'active' ? `${titleCase(side)} to move` : titleCase(status);
        this.elements.turnStatus.dataset.tone = this.controlsTurn() ? 'success' : 'neutral';
        this.elements.seatStatus.textContent = this.ownsSeat() ? `Playing ${titleCase(this.viewerColor())}` : 'Spectating';
        this.elements.blackPlayer.textContent = this.player('black')?.claimed ? this.playerName('black') : 'Open seat';
        this.elements.redPlayer.textContent = this.player('red')?.claimed ? this.playerName('red') : 'Open seat';
        this.elements.viewerPlayer.textContent = this.ownsSeat() ? this.playerName(this.viewerColor()) : 'Spectator';
        this.elements.captured.textContent = `Black lost ${Number(this.game?.captured?.black) || 0} · Red lost ${Number(this.game?.captured?.red) || 0}`;
        this.renderActions();
        this.renderLinks();
        this.renderMoves();
        this.renderResult();
        this.renderClocks();
    }

    renderActions() {
        const canAct = this.ownsSeat() && this.game?.status === 'active';
        const takeback = this.game?.takeback || {};
        this.elements.resignButton.hidden = !canAct;
        this.elements.resignButton.disabled = this.submitting;
        this.elements.takebackButton.hidden = !canAct || (Number(this.game?.current_ply) || 0) < 1;
        this.elements.declineButton.hidden = !(canAct && takeback.viewer_can_accept === true);
        let action = 'request';
        if (takeback.viewer_requested === true) action = 'cancel';
        else if (takeback.viewer_can_accept === true) action = 'accept';
        this.elements.takebackButton.dataset.action = action;
        this.elements.takebackButton.textContent = action === 'request' ? 'Request takeback' : `${titleCase(action)} takeback`;
        this.elements.takebackButton.disabled = this.submitting;
        this.elements.declineButton.disabled = this.submitting;
    }

    renderLinks() {
        const owns = this.ownsSeat();
        const waiting = owns && this.game?.status === 'waiting';
        this.elements.inviteSection.hidden = !waiting;
        this.elements.linksSection.hidden = !owns;
        if (waiting) this.elements.inviteUrl.value = this.storageGet(`${INVITE_PREFIX}${this.gameId}`);
        if (owns) {
            const rejoin = this.storageGet(`${REJOIN_PREFIX}${this.gameId}`);
            this.elements.rejoinUrl.value = rejoin;
            this.elements.copyRejoinButton.disabled = rejoin === '';
        }
    }

    resultText() {
        const reason = {
            no_pieces: 'the opponent had no pieces left',
            no_moves: 'the opponent had no legal moves',
            resignation: 'the opponent resigned',
            no_progress: 'the no-progress limit was reached',
        }[this.game?.termination] || 'the game ended';
        const winner = this.game?.winner_color;
        return winner === 'black' || winner === 'red'
            ? `${this.playerName(winner)} (${titleCase(winner)}) won because ${reason}.`
            : `The game is a draw because ${reason}.`;
    }

    renderResult() {
        const finished = this.game?.status === 'finished';
        this.elements.resultSection.hidden = !finished;
        this.elements.resultText.textContent = finished ? this.resultText() : '';
    }

    renderMoves() {
        const moves = Array.isArray(this.game?.moves) ? this.game.moves : [];
        if (moves.length === 0) {
            const item = document.createElement('li');
            item.textContent = 'No moves yet.';
            this.elements.moveList.replaceChildren(item);
            return;
        }
        const fragment = document.createDocumentFragment();
        moves.forEach((move) => {
            const item = document.createElement('li');
            item.textContent = `${move.ply}. ${titleCase(move.color)} ${move.notation || (Array.isArray(move.path) ? move.path.join('–') : '')}${move.crowned ? ' (king)' : ''}`;
            fragment.append(item);
        });
        this.elements.moveList.replaceChildren(fragment);
        this.elements.moveList.scrollTop = this.elements.moveList.scrollHeight;
    }

    clockRemaining(color) {
        const clock = this.game?.clock;
        let value = Number(clock?.[`${color}_ms`]) || 0;
        if (clock?.running_color === color && this.game?.status === 'active' && this.clockReceivedAt > 0) {
            value += Math.max(0, Date.now() - this.clockReceivedAt);
        }
        return Math.max(0, value);
    }

    renderClocks() {
        ['black', 'red'].forEach((color) => {
            const element = this.elements[`${color}Clock`];
            element.textContent = formatClock(this.clockRemaining(color));
            element.dataset.running = this.game?.clock?.running_color === color ? 'true' : 'false';
            if (element.dataset.running === 'true') element.setAttribute('aria-current', 'true');
            else element.removeAttribute('aria-current');
        });
    }

    async refresh({ force = false, quiet = false } = {}) {
        if (this.loading || this.submitting || this.gameId === '') return;
        this.loading = true;
        if (!quiet) this.message(this.elements.boardMessage, 'Loading the board...', 'neutral');
        try {
            const game = force
                ? await this.api.getGame(this.gameId)
                : await this.api.getGame(this.gameId, { sinceVersion: this.stateVersion >= 0 ? this.stateVersion : undefined });
            this.applyGame(game);
            this.showError('');
            if (!quiet) this.message(this.elements.boardMessage, this.controlsTurn() ? 'Your turn. Select a piece to begin.' : 'Board loaded. Waiting for the next move.', 'success');
        } catch (error) {
            this.showError(this.errorMessage(error, 'The checkers game could not be loaded.'));
        } finally {
            this.loading = false;
        }
    }

    async runAction(operation, pendingMessage, successMessage, { reloadOnRuleError = false } = {}) {
        if (this.submitting) return;
        this.submitting = true;
        this.board.setBusy(true);
        this.renderActions();
        this.message(this.elements.boardMessage, pendingMessage, 'neutral');
        try {
            const game = await operation();
            this.applyGame(game);
            this.showError('');
            if (successMessage !== '') this.message(this.elements.boardMessage, successMessage, 'success');
        } catch (error) {
            const message = this.errorMessage(error, 'That checkers action failed.');
            if (reloadOnRuleError || ['state_conflict', 'illegal_move'].includes(error?.error)) {
                this.board.clearSelection({ render: false });
                try {
                    const latest = await this.api.getGame(this.gameId);
                    this.applyGame(latest, { announce: false });
                } catch {
                    // Keep the original rule or conflict error visible.
                }
            }
            this.showError(message);
        } finally {
            this.submitting = false;
            this.board.setBusy(false);
            this.renderActions();
        }
    }

    submitMove(path) {
        if (!this.controlsTurn()) return;
        return this.runAction(
            () => this.api.submitMove(this.gameId, { path, expectedVersion: this.stateVersion }),
            `Playing ${path.join(' → ')}...`,
            '',
            { reloadOnRuleError: true },
        );
    }

    handleTakeback() {
        const action = this.elements.takebackButton.dataset.action;
        if (action === 'cancel') {
            return this.runAction(() => this.api.cancelTakeback(this.gameId), 'Canceling takeback...', 'Takeback request canceled.');
        }
        return this.runAction(
            () => this.api.requestTakeback(this.gameId),
            action === 'accept' ? 'Accepting takeback...' : 'Requesting takeback...',
            action === 'accept' ? 'Takeback accepted.' : 'Takeback requested.',
        );
    }

    declineTakeback() {
        return this.runAction(() => this.api.cancelTakeback(this.gameId), 'Declining takeback...', 'Takeback declined.');
    }

    resign() {
        if (!this.ownsSeat() || !window.confirm('Resign this checkers game?')) return;
        return this.runAction(() => this.api.resignGame(this.gameId), 'Resigning...', '');
    }

    async createInvite() {
        await this.runAction(async () => {
            const link = await this.api.createLink(this.gameId, { type: 'play' });
            const url = this.absoluteUrl(link?.url);
            if (url === '') throw new Error('The server did not return an invite link.');
            this.storageSet(`${INVITE_PREFIX}${this.gameId}`, url);
            this.elements.inviteUrl.value = url;
            return this.game;
        }, 'Creating invite...', 'Invite link ready.');
    }

    async createSpectatorLink() {
        await this.runAction(async () => {
            const link = await this.api.createLink(this.gameId, { type: 'spectate' });
            const url = this.absoluteUrl(link?.url);
            if (url === '') throw new Error('The server did not return a spectator link.');
            this.elements.spectatorUrl.value = url;
            this.elements.copySpectatorButton.disabled = false;
            return this.game;
        }, 'Creating spectator link...', 'Spectator link ready.');
    }

    async copy(value, successElement, successMessage) {
        if (!value) {
            this.message(successElement, 'No link is available yet.', 'error');
            return;
        }
        try {
            await navigator.clipboard.writeText(value);
            this.message(successElement, successMessage, 'success');
        } catch {
            const input = [this.elements.inviteUrl, this.elements.spectatorUrl, this.elements.rejoinUrl].find((item) => item.value === value);
            input?.focus();
            input?.select();
            this.message(successElement, 'Copy failed. The link is selected for manual copying.', 'error');
        }
    }

    async saveProfile(event) {
        event.preventDefault();
        const name = this.elements.displayName.value.trim();
        this.elements.saveNameButton.disabled = true;
        try {
            await this.api.updateProfile(name);
            this.message(this.elements.profileMessage, 'Display name saved.', 'success');
            await this.refresh({ force: true, quiet: true });
        } catch (error) {
            this.message(this.elements.profileMessage, this.errorMessage(error, 'The display name could not be saved.'), 'error');
        } finally {
            this.elements.saveNameButton.disabled = false;
        }
    }

    restoreNotifications() {
        this.notificationsEnabled = this.storageGet(NOTIFICATION_KEY) === 'true';
        this.elements.notificationToggle.checked = this.notificationsEnabled;
    }

    async toggleNotifications() {
        if (!this.elements.notificationToggle.checked) {
            this.notificationsEnabled = false;
            this.storageSet(NOTIFICATION_KEY, 'false');
            this.message(this.elements.profileMessage, 'Turn notifications disabled.', 'neutral');
            return;
        }
        if (!('Notification' in window)) {
            this.elements.notificationToggle.checked = false;
            this.message(this.elements.profileMessage, 'This browser does not support notifications.', 'error');
            return;
        }
        const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
        this.notificationsEnabled = permission === 'granted';
        this.elements.notificationToggle.checked = this.notificationsEnabled;
        this.storageSet(NOTIFICATION_KEY, this.notificationsEnabled ? 'true' : 'false');
        this.message(this.elements.profileMessage, this.notificationsEnabled ? 'Turn notifications enabled.' : 'Notification permission was not granted.', this.notificationsEnabled ? 'success' : 'error');
    }

    notifyTurn() {
        if (!this.notificationsEnabled || !('Notification' in window) || Notification.permission !== 'granted') return;
        if (document.hidden) new Notification('Your checkers turn', { body: `It is your move as ${titleCase(this.viewerColor())}.` });
    }

    startPolling() {
        window.clearInterval(this.pollTimer);
        this.pollTimer = window.setInterval(() => this.refresh({ quiet: true }), POLL_MS);
        window.clearInterval(this.clockTimer);
        this.clockTimer = window.setInterval(() => this.renderClocks(), 1000);
    }

    handleVisibilityChange() {
        if (!document.hidden) this.refresh({ quiet: true });
    }

    bind() {
        this.elements.takebackButton.addEventListener('click', () => this.handleTakeback());
        this.elements.declineButton.addEventListener('click', () => this.declineTakeback());
        this.elements.resignButton.addEventListener('click', () => this.resign());
        this.elements.newInviteButton.addEventListener('click', () => this.createInvite());
        this.elements.copyInviteButton.addEventListener('click', () => this.copy(this.elements.inviteUrl.value, this.elements.inviteMessage, 'Invite copied.'));
        this.elements.createSpectatorButton.addEventListener('click', () => this.createSpectatorLink());
        this.elements.copySpectatorButton.addEventListener('click', () => this.copy(this.elements.spectatorUrl.value, this.elements.linksMessage, 'Spectator link copied.'));
        this.elements.copyRejoinButton.addEventListener('click', () => this.copy(this.elements.rejoinUrl.value, this.elements.linksMessage, 'Rejoin link copied.'));
        this.elements.profileForm.addEventListener('submit', (event) => this.saveProfile(event));
        this.elements.notificationToggle.addEventListener('change', () => this.toggleNotifications());
        document.addEventListener('visibilitychange', () => this.handleVisibilityChange());
        window.addEventListener('beforeunload', () => {
            window.clearInterval(this.pollTimer);
            window.clearInterval(this.clockTimer);
        });
    }

    async init() {
        this.bind();
        this.restoreNotifications();
        this.gameId = this.readGameId();
        if (this.gameId === '') {
            this.showError('Open a checkers game with a valid game id.');
            return;
        }
        const [rejoinResult] = await Promise.all([this.restoreSeatFromUrl(), this.loadProfile()]);
        await this.refresh({ force: true, quiet: rejoinResult !== null });
        if (rejoinResult?.error) this.showError(rejoinResult.text);
        else if (rejoinResult) this.message(this.elements.boardMessage, rejoinResult.text, rejoinResult.tone);
        this.startPolling();
    }
}

const root = typeof document === 'undefined' ? null : document.querySelector('[data-checkers-game]');
if (root) new CheckersGameController(root).init();
