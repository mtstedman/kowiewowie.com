import { BackgammonApi, BackgammonApiError } from './backgammon-api.js';
import { BackgammonBoardView, displayPoint } from './backgammon-board.js';

const POLL_MS = 5000;
const INVITE_PREFIX = 'wowie.backgammon.invite.';
const REJOIN_PREFIX = 'wowie.backgammon.rejoin.';
const GAME_ID_PATTERN = /^[A-Za-z0-9_-]{1,128}$/;

const titleCase = (value) => {
    const text = String(value || '').replaceAll('_', ' ').trim();
    return text === '' ? 'Unknown' : text.replace(/\b\w/g, (letter) => letter.toUpperCase());
};
const sameLocation = (left, right) => String(left) === String(right);
const diceText = (dice) => Array.isArray(dice) && dice.length >= 2 ? `${dice[0]}-${dice[1]}` : 'no roll';

export const mergeBackgammonGame = (previous, incoming) => {
    if (!incoming || typeof incoming !== 'object') return { game: previous, accepted: false, changed: false };
    const nextVersion = Number(incoming.state_version);
    const currentVersion = previous ? Number(previous.state_version) : -1;
    if (!Number.isInteger(nextVersion) || (previous && Number.isInteger(currentVersion) && nextVersion < currentVersion)) {
        return { game: previous, accepted: false, changed: false };
    }
    return {
        game: { ...(previous || {}), ...incoming },
        accepted: true,
        changed: !previous || nextVersion > currentVersion,
    };
};

export const backgammonActionAvailability = (game, busy = false) => {
    const active = game?.status === 'active';
    const ownsSeat = game?.viewer?.owns_seat === true;
    const controls = active && game?.viewer?.controls_current_turn === true;
    return {
        canRoll: !busy && controls && game?.phase === 'roll',
        canMove: !busy && controls && game?.phase === 'move' && Array.isArray(game?.legal_steps) && game.legal_steps.length > 0,
        canUndo: !busy && controls && game?.can_undo === true,
        canEndTurn: !busy && controls && game?.can_end_turn === true,
        canResign: !busy && active && ownsSeat,
    };
};

export const formatBackgammonTurn = (turn) => {
    if (!turn || typeof turn !== 'object') return '';
    const color = turn.color === 'black' ? 'black' : 'white';
    const roll = diceText(turn.dice);
    if (turn.passed === true) return `${roll}: passed`;
    const moves = (Array.isArray(turn.steps) ? turn.steps : []).map((step) => {
        const from = step?.from === 'bar' ? 'bar' : displayPoint(Number(step?.from), color);
        const to = step?.to === 'off' ? 'off' : displayPoint(Number(step?.to), color);
        return `${from}/${to}${step?.hit === true ? '*' : ''}`;
    });
    return `${roll}: ${moves.length > 0 ? moves.join(', ') : 'no moves'}`;
};

export class BackgammonGameController {
    constructor(root, api = new BackgammonApi()) {
        this.root = root;
        this.api = api;
        this.gameId = '';
        this.game = null;
        this.stateVersion = -1;
        this.loading = false;
        this.submitting = false;
        this.linkBusy = false;
        this.pollTimer = 0;
        this.errorSource = '';
        this.elements = this.resolveElements();
        this.board = new BackgammonBoardView(this.elements.board, {
            diceElement: this.elements.dice,
            rollTextElement: this.elements.rollText,
            onMove: (step) => this.submitStep(step),
            onMessage: (message, tone) => this.message(this.elements.boardMessage, message, tone),
        });
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const requireElement = (id) => {
            const element = document.getElementById(id);
            if (!element) throw new Error(`Backgammon game initialization failed: missing #${id}.`);
            return element;
        };
        return {
            summary: requireElement('backgammon-game-summary'), error: requireElement('backgammon-game-error'),
            turnStatus: requireElement('backgammon-turn-status'), seatStatus: requireElement('backgammon-seat-status'),
            board: requireElement('backgammon-board'), boardMessage: requireElement('backgammon-board-message'),
            dice: requireElement('backgammon-dice'), rollText: requireElement('backgammon-roll-text'),
            rollButton: requireElement('backgammon-roll-button'), undoButton: requireElement('backgammon-undo-button'),
            endTurnButton: requireElement('backgammon-end-turn-button'), resignButton: requireElement('backgammon-resign-button'),
            whitePlayer: requireElement('backgammon-white-player'), blackPlayer: requireElement('backgammon-black-player'),
            viewerPlayer: requireElement('backgammon-viewer-player'), pipCounts: requireElement('backgammon-pip-counts'),
            offCounts: requireElement('backgammon-off-counts'), openingRoll: requireElement('backgammon-opening-roll'),
            resultSection: requireElement('backgammon-result-section'), resultText: requireElement('backgammon-result-text'),
            inviteSection: requireElement('backgammon-invite-section'), inviteUrl: requireElement('backgammon-invite-url'),
            copyInviteButton: requireElement('backgammon-copy-invite-button'), newInviteButton: requireElement('backgammon-new-invite-button'),
            inviteMessage: requireElement('backgammon-invite-message'), linksSection: requireElement('backgammon-links-section'),
            watchUrl: requireElement('backgammon-watch-url'), copyWatchButton: requireElement('backgammon-copy-watch-button'),
            rejoinRow: requireElement('backgammon-rejoin-row'), rejoinUrl: requireElement('backgammon-game-rejoin-url'),
            copyRejoinButton: requireElement('backgammon-copy-rejoin-button'), linksMessage: requireElement('backgammon-links-message'),
            history: requireElement('backgammon-turn-history'), announcer: requireElement('backgammon-announcer'),
        };
    }

    message(element, text = '', tone = '') {
        if (!element) return;
        element.textContent = text;
        element.dataset.tone = tone;
    }

    showError(text, source = 'load') {
        if (text === '') {
            this.elements.error.hidden = true;
            this.message(this.elements.error, '', '');
            this.errorSource = '';
            return;
        }
        this.elements.error.hidden = false;
        this.message(this.elements.error, text, 'error');
        this.message(this.elements.boardMessage, text, 'error');
        this.errorSource = source;
    }

    errorMessage(error, fallback) {
        const rule = typeof error?.details?.rule === 'string' ? ` (${error.details.rule})` : '';
        const messages = {
            seat_required: 'Only a seated player can do that.',
            game_not_found: 'That backgammon game was not found.',
            game_not_active: 'This game is not active.',
            not_your_turn: 'It is not your turn.',
            state_conflict: 'The board changed before that action arrived. The latest position is now shown.',
            illegal_move: `That checker move is not legal${rule}.`,
            validation_failed: 'That action was not valid.',
            rejoin_not_found: 'That rejoin link is invalid or has been replaced.',
            rejoin_game_mismatch: 'That rejoin link belongs to another game.',
            seat_unavailable: 'That seat is no longer available.',
            network_error: 'The backgammon service could not be reached. Check your connection and try again.',
        };
        return error instanceof BackgammonApiError && Object.prototype.hasOwnProperty.call(messages, error.error)
            ? messages[error.error]
            : (typeof error?.message === 'string' && error.message.trim() !== '' ? error.message : fallback);
    }

    storageGet(key) {
        try { return window.localStorage.getItem(key) || ''; } catch { return ''; }
    }

    storageSet(key, value) {
        try { window.localStorage.setItem(key, value); } catch { /* Storage is optional. */ }
    }

    absoluteUrl(value) {
        try { return new URL(String(value || ''), window.location.origin).toString(); } catch { return ''; }
    }

    persistLink(prefix, link) {
        const value = link && typeof link === 'object' ? this.absoluteUrl(link.url) : '';
        if (value !== '' && this.gameId !== '') this.storageSet(`${prefix}${this.gameId}`, value);
        return value;
    }

    player(color) {
        return (Array.isArray(this.game?.players) ? this.game.players : []).find((player) => player?.color === color) || null;
    }

    playerName(color) {
        const name = this.player(color)?.display_name;
        return typeof name === 'string' && name.trim() !== '' ? name : titleCase(color);
    }

    viewerColor() {
        return ['white', 'black'].includes(this.game?.viewer?.seat_color) ? this.game.viewer.seat_color : '';
    }

    ownsSeat() { return this.game?.viewer?.owns_seat === true; }

    readGameId() {
        const value = new URLSearchParams(window.location.search).get('id') || '';
        return GAME_ID_PATTERN.test(value) ? value : '';
    }

    readRejoinToken() { return new URLSearchParams(window.location.search).get('rejoin') || ''; }

    cleanRejoinToken() {
        const url = new URL(window.location.href);
        url.searchParams.delete('rejoin');
        window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`);
    }

    watchUrl() {
        return this.gameId === '' ? '' : this.absoluteUrl(`/backgammon/game.php?id=${encodeURIComponent(this.gameId)}`);
    }

    async restoreSeatFromUrl() {
        const token = this.readRejoinToken();
        if (token === '') return null;
        this.message(this.elements.boardMessage, 'Restoring your backgammon seat...', 'neutral');
        try {
            const game = await this.api.rejoin(token, this.gameId);
            this.persistLink(REJOIN_PREFIX, game?.rejoin_link);
            this.cleanRejoinToken();
            this.applyGame(game, { announce: false });
            return { error: false, text: 'Seat restored. Keep the private rejoin link shown on this page.' };
        } catch (error) {
            return { error: true, text: this.errorMessage(error, 'That rejoin link could not restore this seat.') };
        }
    }

    applyGame(incoming, { announce = true } = {}) {
        const previous = this.game;
        const merged = mergeBackgammonGame(previous, incoming);
        if (!merged.accepted) return false;
        this.game = merged.game;
        this.stateVersion = Number(this.game.state_version);
        this.board.setGame(this.game);
        this.renderGame();
        if (announce && previous && merged.changed) this.announceChange(previous);
        return merged.changed;
    }

    announce(text) {
        this.elements.announcer.textContent = '';
        this.elements.announcer.textContent = text;
    }

    announceChange(previous) {
        const announcements = [];
        const oldDice = Array.isArray(previous?.turn?.dice) ? previous.turn.dice.join(',') : '';
        const newDice = Array.isArray(this.game?.turn?.dice) ? this.game.turn.dice.join(',') : '';
        if (newDice !== '' && newDice !== oldDice) announcements.push(`${this.playerName(this.game.side_to_move)} rolled ${this.game.turn.dice[0]} and ${this.game.turn.dice[1]}.`);
        const oldTurn = Number(previous?.last_turn?.number) || 0;
        const newTurn = Number(this.game?.last_turn?.number) || 0;
        if (newTurn > oldTurn) announcements.push(`${titleCase(this.game.last_turn.color)} completed ${formatBackgammonTurn(this.game.last_turn)}.`);
        if (previous?.viewer?.controls_current_turn !== true && this.game?.viewer?.controls_current_turn === true) announcements.push('It is your turn.');
        if (previous?.status !== 'finished' && this.game?.status === 'finished') announcements.push(this.resultText());
        if (announcements.length > 0) {
            const text = announcements.join(' ');
            this.announce(text);
            this.message(this.elements.boardMessage, text, 'success');
        }
    }

    renderGame() {
        const status = this.game?.status || 'waiting';
        const side = this.game?.side_to_move;
        this.elements.summary.textContent = status === 'waiting'
            ? 'Waiting for the second player to claim the invitation.'
            : (status === 'finished' ? this.resultText() : `${this.playerName(side)} has the turn.`);
        this.elements.turnStatus.textContent = status === 'active' ? `${titleCase(side)} to ${this.game?.phase === 'roll' ? 'roll' : 'move'}` : titleCase(status);
        this.elements.turnStatus.dataset.tone = this.game?.viewer?.controls_current_turn === true ? 'success' : 'neutral';
        this.elements.seatStatus.textContent = this.ownsSeat() ? `Playing ${titleCase(this.viewerColor())}` : 'Watching';
        this.elements.whitePlayer.textContent = this.player('white')?.claimed ? this.playerName('white') : 'Open seat';
        this.elements.blackPlayer.textContent = this.player('black')?.claimed ? this.playerName('black') : 'Open seat';
        this.elements.viewerPlayer.textContent = this.ownsSeat() ? this.playerName(this.viewerColor()) : 'Spectator';
        this.elements.pipCounts.textContent = `White ${Number(this.game?.pip_counts?.white) || 0} · Black ${Number(this.game?.pip_counts?.black) || 0}`;
        this.elements.offCounts.textContent = `White ${Number(this.game?.board?.off?.white) || 0} · Black ${Number(this.game?.board?.off?.black) || 0}`;
        const opening = this.game?.opening_roll;
        this.elements.openingRoll.textContent = opening ? `White ${opening.white} · Black ${opening.black}` : 'Waiting for opponent';
        this.renderActions();
        this.renderLinks();
        this.renderHistory();
        this.renderResult();
    }

    renderActions() {
        const available = backgammonActionAvailability(this.game);
        const controls = [
            { button: this.elements.rollButton, visible: available.canRoll },
            { button: this.elements.undoButton, visible: available.canUndo },
            { button: this.elements.endTurnButton, visible: available.canEndTurn },
            { button: this.elements.resignButton, visible: available.canResign },
        ];
        controls.forEach(({ button, visible }) => {
            button.hidden = !visible;
            button.disabled = this.submitting;
        });
    }

    renderLinks() {
        const owns = this.ownsSeat();
        const waiting = owns && this.game?.status === 'waiting';
        this.elements.inviteSection.hidden = !waiting;
        this.elements.linksSection.hidden = !this.game;
        this.elements.watchUrl.value = this.watchUrl();
        this.elements.copyWatchButton.disabled = this.elements.watchUrl.value === '';
        if (waiting) {
            this.elements.inviteUrl.value = this.storageGet(`${INVITE_PREFIX}${this.gameId}`);
            this.elements.copyInviteButton.disabled = this.elements.inviteUrl.value === '';
            this.elements.newInviteButton.disabled = this.linkBusy;
        }
        const rejoin = owns ? this.storageGet(`${REJOIN_PREFIX}${this.gameId}`) : '';
        this.elements.rejoinRow.hidden = !owns;
        this.elements.rejoinUrl.value = rejoin;
        this.elements.copyRejoinButton.disabled = rejoin === '';
    }

    resultText() {
        const winner = this.game?.winner_color;
        if (!['white', 'black'].includes(winner)) return 'The game has ended.';
        const winType = this.game?.win_type ? titleCase(this.game.win_type).toLowerCase() : 'game';
        const reason = this.game?.termination === 'resigned' ? ' by resignation' : '';
        return `${this.playerName(winner)} (${titleCase(winner)}) won a ${winType}${reason}.`; 
    }

    renderResult() {
        const finished = this.game?.status === 'finished';
        this.elements.resultSection.hidden = !finished;
        this.elements.resultText.textContent = finished ? this.resultText() : '';
    }

    renderHistory() {
        const turns = Array.isArray(this.game?.turns) ? this.game.turns : [];
        if (turns.length === 0) {
            const item = document.createElement('li');
            item.textContent = 'No completed turns yet.';
            this.elements.history.replaceChildren(item);
            return;
        }
        const fragment = document.createDocumentFragment();
        turns.forEach((turn) => {
            const item = document.createElement('li');
            item.textContent = `${turn.number}. ${titleCase(turn.color)} ${formatBackgammonTurn(turn)}`;
            fragment.append(item);
        });
        this.elements.history.replaceChildren(fragment);
        this.elements.history.scrollTop = this.elements.history.scrollHeight;
    }

    legalStep(action) {
        return (Array.isArray(this.game?.legal_steps) ? this.game.legal_steps : []).find((step) => sameLocation(step.from, action.from) && sameLocation(step.to, action.to) && Number(step.die) === Number(action.die)) || null;
    }

    actionAllowed(type) {
        const available = backgammonActionAvailability(this.game, this.submitting);
        return {
            roll: available.canRoll,
            undo: available.canUndo,
            end_turn: available.canEndTurn,
            resign: available.canResign,
        }[type] === true;
    }

    async refreshAfterConflict() {
        try {
            const latest = await this.api.getGame(this.gameId);
            this.applyGame(latest, { announce: false });
        } catch {
            // The original conflict or legality error remains visible.
        }
    }

    async runAction(action, pendingMessage) {
        if (this.submitting) return false;
        if (action?.type === 'move') {
            if (!backgammonActionAvailability(this.game).canMove || !this.legalStep(action)) return false;
        } else if (!this.actionAllowed(action?.type)) return false;
        this.submitting = true;
        this.board.setBusy(true);
        this.board.setRolling(action.type === 'roll');
        this.renderActions();
        this.message(this.elements.boardMessage, pendingMessage, 'neutral');
        try {
            const expectedVersion = action.type === 'resign' ? undefined : this.stateVersion;
            const game = await this.api.act(this.gameId, action, expectedVersion);
            this.applyGame(game);
            this.showError('');
            return true;
        } catch (error) {
            const text = this.errorMessage(error, 'That backgammon action failed.');
            if (['state_conflict', 'illegal_move'].includes(error?.error)) {
                this.board.clearSelection({ render: false });
                await this.refreshAfterConflict();
            }
            this.showError(text, 'action');
            return false;
        } finally {
            this.submitting = false;
            this.board.setBusy(false);
            this.board.setRolling(false);
            this.renderActions();
        }
    }

    submitStep(step) {
        if (!step || !backgammonActionAvailability(this.game).canMove) return false;
        const matching = (Array.isArray(this.game?.legal_steps) ? this.game.legal_steps : [])
            .filter((candidate) => sameLocation(candidate.from, step.from) && sameLocation(candidate.to, step.to))
            .sort((left, right) => Number(left.die) - Number(right.die));
        if (matching.length === 0) return false;
        const selected = matching[0];
        const color = this.game?.side_to_move === 'black' ? 'black' : 'white';
        const describe = (location) => location === 'bar' || location === 'off' ? location : displayPoint(Number(location), color);
        return this.runAction(
            { type: 'move', from: selected.from, to: selected.to, die: Number(selected.die) },
            `Moving ${describe(selected.from)} to ${describe(selected.to)}...`,
        );
    }

    roll() { return this.runAction({ type: 'roll' }, 'Rolling dice...'); }
    undo() { return this.runAction({ type: 'undo' }, 'Undoing the last checker...'); }
    endTurn() { return this.runAction({ type: 'end_turn' }, 'Ending the turn...'); }

    resign() {
        if (!backgammonActionAvailability(this.game).canResign || !window.confirm('Resign this backgammon game?')) return false;
        return this.runAction({ type: 'resign' }, 'Resigning...');
    }

    async createInvite() {
        if (this.linkBusy || !this.ownsSeat() || this.game?.status !== 'waiting') return false;
        this.linkBusy = true;
        this.renderLinks();
        this.message(this.elements.inviteMessage, 'Creating a new invitation...', 'neutral');
        try {
            const link = await this.api.createLink(this.gameId);
            const url = this.persistLink(INVITE_PREFIX, link);
            if (url === '') throw new Error('The server did not return an invitation link.');
            this.elements.inviteUrl.value = url;
            this.message(this.elements.inviteMessage, 'Invitation ready.', 'success');
            return true;
        } catch (error) {
            this.message(this.elements.inviteMessage, this.errorMessage(error, 'A new invitation could not be created.'), 'error');
            return false;
        } finally {
            this.linkBusy = false;
            this.renderLinks();
        }
    }

    async copy(value, messageElement, successMessage) {
        if (!value) {
            this.message(messageElement, 'No link is available yet.', 'error');
            return false;
        }
        try {
            await navigator.clipboard.writeText(value);
            this.message(messageElement, successMessage, 'success');
            return true;
        } catch {
            const inputs = [this.elements.inviteUrl, this.elements.watchUrl, this.elements.rejoinUrl];
            const input = inputs.find((candidate) => candidate.value === value);
            input?.focus();
            input?.select();
            this.message(messageElement, 'Copy failed. The link is selected for manual copying.', 'error');
            return false;
        }
    }

    async refresh({ force = false, quiet = false } = {}) {
        if (this.loading || this.submitting || this.gameId === '') return false;
        this.loading = true;
        if (!quiet) this.message(this.elements.boardMessage, 'Loading the latest board...', 'neutral');
        try {
            const game = await this.api.getGame(this.gameId, { sinceVersion: force || this.stateVersion < 0 ? undefined : this.stateVersion });
            const changed = this.applyGame(game);
            if (this.errorSource === 'load') this.showError('');
            if (!quiet) this.message(this.elements.boardMessage, this.game?.viewer?.controls_current_turn ? 'Your turn.' : 'Board updated.', 'success');
            return changed;
        } catch (error) {
            if (this.errorSource !== 'action') this.showError(this.errorMessage(error, 'The backgammon game could not be loaded.'), 'load');
            return false;
        } finally {
            this.loading = false;
        }
    }

    startPolling() {
        window.clearInterval(this.pollTimer);
        this.pollTimer = window.setInterval(() => this.refresh({ quiet: true }), POLL_MS);
    }

    handleVisibilityChange() {
        if (!document.hidden) this.refresh({ quiet: true });
    }

    bind() {
        this.elements.rollButton.addEventListener('click', () => this.roll());
        this.elements.undoButton.addEventListener('click', () => this.undo());
        this.elements.endTurnButton.addEventListener('click', () => this.endTurn());
        this.elements.resignButton.addEventListener('click', () => this.resign());
        this.elements.newInviteButton.addEventListener('click', () => this.createInvite());
        this.elements.copyInviteButton.addEventListener('click', () => this.copy(this.elements.inviteUrl.value, this.elements.inviteMessage, 'Invitation copied.'));
        this.elements.copyWatchButton.addEventListener('click', () => this.copy(this.elements.watchUrl.value, this.elements.linksMessage, 'Watch link copied.'));
        this.elements.copyRejoinButton.addEventListener('click', () => this.copy(this.elements.rejoinUrl.value, this.elements.linksMessage, 'Rejoin link copied.'));
        document.addEventListener('visibilitychange', () => this.handleVisibilityChange());
        window.addEventListener('beforeunload', () => window.clearInterval(this.pollTimer));
    }

    async init() {
        this.bind();
        this.gameId = this.readGameId();
        if (this.gameId === '') {
            this.showError('Open a backgammon game with a valid game id.');
            return;
        }
        const rejoin = await this.restoreSeatFromUrl();
        await this.refresh({ force: true, quiet: rejoin !== null });
        if (rejoin?.error) this.showError(rejoin.text, 'action');
        else if (rejoin) this.message(this.elements.boardMessage, rejoin.text, 'success');
        this.startPolling();
    }
}

const root = typeof document === 'undefined' ? null : document.querySelector('[data-backgammon-game]');
if (typeof HTMLElement !== 'undefined' && root instanceof HTMLElement) new BackgammonGameController(root).init();
