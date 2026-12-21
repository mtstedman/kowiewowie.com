import { ClueApi, ClueApiError, gameHref, loadClueLinks, rejoinHref, saveClueLinks } from './clue-api.js';
import { ClueBoardView } from './clue-board.js';
import { ClueNotebook } from './clue-notebook.js';

const POLL_MS = 5000;
const GAME_ID_PATTERN = /^[A-Za-z0-9-]{1,128}$/;

const titleCase = (value) => {
    const text = String(value || '').replaceAll('_', ' ').trim();
    return text === '' ? 'Unknown' : text.replace(/\b\w/g, (letter) => letter.toUpperCase());
};

export const clueViewerKey = (game) => game?.viewer?.owns_seat === true && Number.isInteger(game?.viewer?.seat_number)
    ? `seat-${game.viewer.seat_number}`
    : 'spectator';

/** Preserve an omitted state only when the server-resolved viewer has not changed. */
export const mergeClueGame = (current, incoming) => {
    const merged = { ...(current || {}), ...(incoming || {}) };
    if (incoming?.state === undefined) {
        merged.state = clueViewerKey(current) === clueViewerKey(incoming) ? current?.state ?? null : null;
    }
    return merged;
};

/** Pure gates: every active operation comes from the retained server options. */
export const clueActionAvailability = (game, { submitting = false, loading = false } = {}) => {
    const ownsSeat = game?.viewer?.owns_seat === true;
    const waiting = game?.status === 'waiting';
    const active = game?.status === 'active';
    const busy = submitting || (loading && !game);
    const options = active && game?.state?.options && typeof game.state.options === 'object' ? game.state.options : {};
    const showCards = Array.isArray(options.show_cards) ? options.show_cards.map(String) : [];
    const viewerSeat = game?.viewer?.seat_number;
    const viewerDetective = (Array.isArray(game?.state?.detectives) ? game.state.detectives : []).find((detective) => detective?.seat === viewerSeat);
    const hasFreeSeat = (game?.players?.length || 0) < Number(game?.max_players || 0);
    return {
        ownsSeat,
        waiting,
        active,
        canStart: ownsSeat && waiting && game?.viewer?.is_host === true && (game?.players?.length || 0) >= 3 && !busy,
        canCreateInvite: ownsSeat && waiting && game?.viewer?.is_host === true && hasFreeSeat && !busy,
        canLeave: ownsSeat && (waiting || (active && viewerDetective?.status !== undefined && viewerDetective.status !== 'left')) && !busy,
        canRoll: ownsSeat && active && options.can_roll === true && !busy,
        destinations: ownsSeat && active && Array.isArray(options.destinations) && !busy ? options.destinations.map(String) : [],
        passage: ownsSeat && active && typeof options.passage === 'string' && !busy ? options.passage : null,
        canSuggest: ownsSeat && active && options.can_suggest === true && !busy,
        canAccuse: ownsSeat && active && options.can_accuse === true && !busy,
        canEndTurn: ownsSeat && active && options.can_end_turn === true && !busy,
        showCards: ownsSeat && active && !busy ? showCards : [],
    };
};

export class ClueGameController {
    /** @param {Element} root @param {ClueApi} [api] */
    constructor(root, api = new ClueApi()) {
        this.root = root;
        this.api = api;
        this.gameId = '';
        this.game = null;
        this.definition = null;
        this.stateVersion = -1;
        this.loading = false;
        this.submitting = false;
        this.pollTimer = 0;
        this.destroyed = false;
        this.selectedDestination = '';
        this.needsFullState = false;
        this.errorSource = '';
        /** @type {string[]|null} */
        this.historyEntries = [];
        this.elements = this.resolveElements();
        this.board = new ClueBoardView(this.elements.board, {
            onSelect: (destination) => this.selectDestination(destination),
            onMessage: (message, tone) => this.message(this.elements.actionMessage, message, tone),
        });
        this.notebook = new ClueNotebook(this.elements.notebook);
        this.visibilityHandler = () => { if (!document.hidden) this.refresh({ quiet: true }); };
        this.teardownHandler = () => this.teardown();
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const requireElement = (id) => {
            const element = document.getElementById(id);
            if (!element) throw new Error(`Clue game initialization failed: missing #${id}.`);
            return element;
        };
        return {
            summary: requireElement('clue-game-summary'), error: requireElement('clue-game-error'), turnStatus: requireElement('clue-turn-status'), viewerStatus: requireElement('clue-viewer-status'),
            board: requireElement('clue-board'), seatList: requireElement('clue-seat-list'), actionPanel: requireElement('clue-action-panel'), guidance: requireElement('clue-action-guidance'), actionMessage: requireElement('clue-action-message'),
            startButton: requireElement('clue-start-button'), rollButton: requireElement('clue-roll-button'), passageButton: requireElement('clue-passage-button'), endTurnButton: requireElement('clue-end-turn-button'), leaveButton: requireElement('clue-leave-button'),
            moveForm: requireElement('clue-move-form'), destination: requireElement('clue-destination-select'), moveButton: requireElement('clue-move-button'),
            suggestForm: requireElement('clue-suggest-form'), suggestSuspect: requireElement('clue-suggest-suspect'), suggestWeapon: requireElement('clue-suggest-weapon'), suggestButton: requireElement('clue-suggest-button'),
            showCardForm: requireElement('clue-show-card-form'), showCard: requireElement('clue-show-card-select'), showCardButton: requireElement('clue-show-card-button'),
            accuseForm: requireElement('clue-accuse-form'), accuseSuspect: requireElement('clue-accuse-suspect'), accuseWeapon: requireElement('clue-accuse-weapon'), accuseRoom: requireElement('clue-accuse-room'), accuseButton: requireElement('clue-accuse-button'),
            resultSection: requireElement('clue-result-section'), result: requireElement('clue-result'), solution: requireElement('clue-solution'),
            linksSection: requireElement('clue-links-section'), inviteUrl: requireElement('clue-invite-url'), spectateUrl: requireElement('clue-spectate-url'), rejoinUrl: requireElement('clue-rejoin-url'), createInvite: requireElement('clue-create-invite'), copyInvite: requireElement('clue-copy-invite'), copySpectate: requireElement('clue-copy-spectate'), copyRejoin: requireElement('clue-copy-rejoin'), linksMessage: requireElement('clue-links-message'),
            claimSection: requireElement('clue-claim-section'), claimSuspect: requireElement('clue-claim-suspect'), claimButton: requireElement('clue-claim-button'), claimMessage: requireElement('clue-claim-message'),
            handSection: requireElement('clue-hand-section'), hand: requireElement('clue-hand'), knownCards: requireElement('clue-known-cards'), notebookSection: requireElement('clue-notebook-section'), notebook: requireElement('clue-notebook'), history: requireElement('clue-history'), announcer: requireElement('clue-announcer'),
        };
    }

    /** @param {HTMLElement} element @param {string} text @param {string} [tone] */
    message(element, text, tone = '') { element.textContent = text; element.dataset.tone = tone; }
    announce(text) { if (text) this.elements.announcer.textContent = text; }
    showError(text, source = 'load') {
        this.elements.error.hidden = text === '';
        this.message(this.elements.error, text, text ? 'error' : '');
        this.errorSource = text === '' ? '' : source;
        if (text) this.announce(text);
    }

    /** @param {unknown} error @param {string} fallback */
    errorMessage(error, fallback) {
        const known = {
            state_conflict: 'The case changed before your action arrived. The latest state is now shown.',
            seat_required: 'Only a seated detective can do that.', game_not_found: 'That Clue game was not found.', game_not_active: 'This case is not active.',
            not_your_turn: 'It is not your turn.', wrong_phase: 'That action is not available in this phase.', unreachable_destination: 'That destination cannot be reached by this roll.',
            card_not_matching: 'Choose one of the matching cards supplied by the server.', suggestion_unavailable: 'A suggestion is not available now.', no_passage: 'There is no secret passage from this room.',
            suspect_unavailable: 'That suspect is already occupied.', seat_unavailable: 'This table has no open seat.', link_not_found: 'That invitation is invalid or expired.', rejoin_not_found: 'That recovery link is invalid or has already been replaced.',
        };
        const code = error instanceof ClueApiError ? error.code : '';
        return known[code] || (error instanceof Error && error.message.trim() !== '' ? error.message : fallback);
    }

    readGameId() { const value = new URLSearchParams(window.location.search).get('game') || ''; return GAME_ID_PATTERN.test(value) ? value : ''; }
    readToken(name) { return new URLSearchParams(window.location.search).get(name) || ''; }
    cleanSecretParameters() { const url = new URL(window.location.href); url.searchParams.delete('invite'); url.searchParams.delete('rejoin'); window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`); }
    absoluteUrl(value) { try { return value ? new URL(String(value), window.location.origin).toString() : ''; } catch { return ''; } }
    availability() { return clueActionAvailability(this.game, { submitting: this.submitting, loading: this.loading }); }
    player(seat) { return (Array.isArray(this.game?.players) ? this.game.players : []).find((player) => Number(player?.seat_number) === Number(seat)) || null; }
    playerName(seat) { return String(this.player(seat)?.display_name || `Seat ${seat}`); }
    suspect(id) { return (Array.isArray(this.definition?.suspects) ? this.definition.suspects : []).find((item) => item?.id === id) || null; }
    weapon(id) { return (Array.isArray(this.definition?.weapons) ? this.definition.weapons : []).find((item) => item?.id === id) || null; }
    room(id) { return (Array.isArray(this.definition?.rooms) ? this.definition.rooms : []).find((item) => item?.id === id) || null; }
    cardLabel(id) { return this.suspect(id)?.label || this.weapon(id)?.label || this.room(id)?.label || titleCase(id); }
    locationLabel(id) { return this.room(id)?.label || String(id || '').replace(/^r(\d+)c(\d+)$/, 'Hall row $1, column $2'); }

    applyGame(incoming, { announce = true } = {}) {
        if (!incoming || typeof incoming !== 'object') return false;
        const version = Number(incoming.state_version);
        if (!Number.isInteger(version) || version < this.stateVersion) return false;
        const previous = this.game;
        const previousViewer = clueViewerKey(previous);
        const nextViewer = clueViewerKey(incoming);
        const viewerChanged = previous !== null && previousViewer !== nextViewer;
        const stateRestored = incoming.state !== undefined && this.game?.state == null;
        const changed = previous === null || version > this.stateVersion || viewerChanged || stateRestored;
        this.game = mergeClueGame(this.game, incoming);
        this.stateVersion = version;
        this.needsFullState = incoming.state === undefined && viewerChanged;
        if (incoming.state !== undefined) this.needsFullState = false;
        if (viewerChanged) { this.selectedDestination = ''; this.historyEntries = null; }
        this.notebook.setContext(this.gameId, this.game?.viewer?.owns_seat ? this.game.viewer.seat_number : null);
        if (changed) this.renderGame();
        else {
            this.renderStatus();
            this.renderSeats();
            this.renderLinks();
        }
        if (announce && previous && changed) this.announceChange(previous);
        return changed;
    }

    announceChange(previous) {
        const messages = [];
        if (previous?.status === 'waiting' && this.game?.status === 'active') messages.push('The Clue game has started.');
        const viewerSeat = this.game?.viewer?.seat_number;
        const ownsSeat = this.game?.viewer?.owns_seat === true && Number.isInteger(viewerSeat);
        if (ownsSeat && this.game?.status === 'active' && previous?.state?.turn_seat !== this.game?.state?.turn_seat && viewerSeat === this.game?.state?.turn_seat) messages.push('It is your turn.');
        if (ownsSeat && previous?.state?.pending?.responder_seat !== viewerSeat && this.game?.state?.pending?.responder_seat === viewerSeat) messages.push('You must privately choose a card to show.');
        if (previous?.status !== 'finished' && this.game?.status === 'finished') messages.push(this.resultText());
        this.announce(messages.join(' '));
    }

    populateSelect(select, items) {
        const key = JSON.stringify(items.map((item) => [String(item?.id || ''), String(item?.label || item?.id || 'Unknown')]));
        if (select.dataset.optionsKey === key) return;
        const current = select.value;
        const fragment = document.createDocumentFragment();
        items.forEach((item) => { const option = document.createElement('option'); option.value = String(item?.id || ''); option.textContent = String(item?.label || item?.id || 'Unknown'); fragment.append(option); });
        select.replaceChildren(fragment);
        select.dataset.optionsKey = key;
        if ([...select.options].some((option) => option.value === current)) select.value = current;
    }

    setDefinition(definition) {
        this.definition = definition;
        this.board.setDefinition(definition);
        this.notebook.setDefinition(definition);
        const suspects = Array.isArray(definition?.suspects) ? definition.suspects : [];
        const weapons = Array.isArray(definition?.weapons) ? definition.weapons : [];
        const rooms = Array.isArray(definition?.rooms) ? definition.rooms : [];
        [this.elements.suggestSuspect, this.elements.accuseSuspect, this.elements.claimSuspect].forEach((select) => this.populateSelect(select, suspects));
        [this.elements.suggestWeapon, this.elements.accuseWeapon].forEach((select) => this.populateSelect(select, weapons));
        this.populateSelect(this.elements.accuseRoom, rooms);
    }

    renderGame() {
        this.renderStatus();
        this.renderSeats();
        this.renderBoard();
        this.renderActions();
        this.renderPrivateState();
        this.renderHistory();
        this.renderLinks();
        this.renderResult();
    }

    renderStatus() {
        const status = this.game?.status || 'loading';
        const state = this.game?.state;
        const viewerSeat = this.game?.viewer?.seat_number;
        this.root.setAttribute('data-phase', status);
        this.elements.viewerStatus.textContent = this.game?.viewer?.owns_seat ? `Playing seat ${viewerSeat}` : 'Spectating';
        if (status === 'waiting') {
            this.elements.summary.textContent = `${this.game?.players?.length || 0} of ${this.game?.max_players || '?'} detectives seated. The host can start with at least three.`;
            this.elements.turnStatus.textContent = 'Waiting room';
        } else if (status === 'active' && state) {
            const responder = state.pending?.responder_seat;
            this.elements.summary.textContent = responder ? `${this.playerName(responder)} must answer a suggestion.` : `${this.playerName(state.turn_seat)} is investigating.`;
            this.elements.turnStatus.textContent = responder ? `Response: seat ${responder}` : `Turn ${state.turn_number}: seat ${state.turn_seat}`;
        } else if (status === 'finished') {
            this.elements.summary.textContent = this.resultText();
            this.elements.turnStatus.textContent = 'Case closed';
        } else if (status === 'abandoned') {
            this.elements.summary.textContent = 'This table was abandoned.';
            this.elements.turnStatus.textContent = 'Abandoned';
        } else {
            this.elements.summary.textContent = 'Loading the case...';
            this.elements.turnStatus.textContent = 'Loading';
        }
    }

    renderSeats() {
        const detectiveStatus = new Map((Array.isArray(this.game?.state?.detectives) ? this.game.state.detectives : []).map((detective) => [Number(detective.seat), detective]));
        const fragment = document.createDocumentFragment();
        const players = Array.isArray(this.game?.players) ? this.game.players : [];
        players.forEach((player) => {
            const item = document.createElement('li');
            const seat = Number(player.seat_number);
            const detective = detectiveStatus.get(seat);
            item.dataset.current = this.game?.state?.turn_seat === seat ? 'true' : 'false';
            const host = this.game?.host_seat === seat ? ', host' : '';
            const status = detective?.status ? `, ${titleCase(detective.status)}` : '';
            item.textContent = `Seat ${seat}: ${player.display_name} as ${this.suspect(player.suspect)?.label || titleCase(player.suspect)}${host}${status}`;
            fragment.append(item);
        });
        const occupiedSeats = new Set(players.map((player) => Number(player?.seat_number)));
        for (let seat = 1; seat <= Number(this.game?.max_players || 0); seat += 1) {
            if (occupiedSeats.has(seat)) continue;
            const item = document.createElement('li'); item.textContent = `Seat ${seat}: open`; fragment.append(item);
        }
        this.elements.seatList.replaceChildren(fragment);
    }

    renderBoard() {
        const available = this.availability();
        this.board.setState({ tokens: this.game?.state?.tokens, weapons: this.game?.state?.weapons, destinations: available.destinations, busy: this.submitting });
    }

    guidanceText() {
        const available = this.availability();
        if (!this.game) return 'Loading the case...';
        if (this.game.status === 'waiting') {
            if (!available.ownsSeat) return this.readToken('invite') ? 'Choose an available suspect to claim this invitation.' : 'You are watching the waiting room.';
            if (this.game.viewer.is_host) return available.canStart ? 'At least three detectives are seated. You may start the game.' : 'Invite more detectives; the host can start with at least three.';
            return 'Waiting for the host to start the game.';
        }
        if (!available.ownsSeat) return this.game.status === 'finished' ? 'The final result is public.' : 'Spectators can follow the public board and history.';
        if (available.showCards.length) return 'You are the required responder. Choose exactly which matching card to show privately.';
        if (available.canRoll || available.passage || available.canSuggest) return 'It is your turn. Use only the actions enabled below.';
        if (available.destinations.length) return 'Choose one server-provided legal destination, then confirm Move.';
        if (available.canEndTurn) return 'You may make an accusation or end your turn.';
        return 'Waiting for another detective.';
    }

    renderActions() {
        const available = this.availability();
        this.elements.guidance.textContent = this.guidanceText();
        this.elements.startButton.hidden = !available.canStart;
        this.elements.rollButton.hidden = !available.canRoll;
        this.elements.passageButton.hidden = !available.passage;
        if (available.passage) this.elements.passageButton.textContent = `Passage to ${this.room(available.passage)?.label || titleCase(available.passage)}`;
        this.elements.endTurnButton.hidden = !available.canEndTurn;
        this.elements.leaveButton.hidden = !available.canLeave;
        this.elements.leaveButton.disabled = this.submitting;

        this.elements.moveForm.hidden = available.destinations.length === 0;
        const destinationItems = available.destinations.map((id) => ({ id, label: this.locationLabel(id) }));
        this.populateSelect(this.elements.destination, destinationItems);
        if (available.destinations.includes(this.selectedDestination)) this.elements.destination.value = this.selectedDestination;
        else this.selectedDestination = this.elements.destination.value || '';
        this.elements.moveButton.disabled = this.submitting || this.selectedDestination === '';

        this.elements.suggestForm.hidden = !available.canSuggest;
        this.elements.suggestButton.disabled = this.submitting;
        this.elements.showCardForm.hidden = available.showCards.length === 0;
        this.populateSelect(this.elements.showCard, available.showCards.map((id) => ({ id, label: this.cardLabel(id) })));
        this.elements.showCardButton.disabled = this.submitting || available.showCards.length === 0;
        this.elements.accuseForm.hidden = !available.canAccuse;
        this.elements.accuseButton.disabled = this.submitting;
    }

    renderPrivateState() {
        const owns = this.game?.viewer?.owns_seat === true;
        const state = this.game?.state;
        this.elements.handSection.hidden = !owns || !state;
        this.elements.notebookSection.hidden = !owns || !this.definition;
        const hand = owns && Array.isArray(state?.hand) ? state.hand : [];
        const handFragment = document.createDocumentFragment();
        if (hand.length === 0) { const item = document.createElement('li'); item.textContent = 'No private cards are available.'; handFragment.append(item); }
        hand.forEach((card) => { const item = document.createElement('li'); item.textContent = this.cardLabel(card); handFragment.append(item); });
        this.elements.hand.replaceChildren(handFragment);
        const known = owns && Array.isArray(state?.known_cards) ? state.known_cards : [];
        this.elements.knownCards.replaceChildren();
        if (known.length > 0) {
            const heading = document.createElement('h3'); heading.textContent = 'Cards shown to you';
            const list = document.createElement('ul'); list.className = 'clue-card-list';
            known.forEach((entry) => { const item = document.createElement('li'); item.textContent = `${this.playerName(entry.from_seat)} showed ${this.cardLabel(entry.card)}`; list.append(item); });
            this.elements.knownCards.append(heading, list);
        }
    }

    historyText(entry) {
        const actor = this.playerName(entry?.seat);
        switch (entry?.type) {
            case 'roll': return `${actor} rolled ${(Array.isArray(entry.dice) ? entry.dice : []).join(' + ')}.`;
            case 'move': return `${actor} moved to ${this.locationLabel(entry.to)}.`;
            case 'passage': return `${actor} took the secret passage to ${this.locationLabel(entry.to)}.`;
            case 'suggest': return `${actor} suggested ${this.cardLabel(entry.suspect)} with the ${this.cardLabel(entry.weapon)} in the ${this.cardLabel(entry.room)}.`;
            case 'pass': return `${actor} could not disprove the suggestion.`;
            case 'show': return typeof entry.card === 'string' ? `${actor} privately showed ${this.cardLabel(entry.card)} to ${this.playerName(entry.to_seat)}.` : `${actor} privately showed a card to ${this.playerName(entry.to_seat)}.`;
            case 'no_disproof': return `No detective could disprove ${actor}'s suggestion.`;
            case 'accuse': return `${actor} accused ${this.cardLabel(entry.suspect)} with the ${this.cardLabel(entry.weapon)} in the ${this.cardLabel(entry.room)} — ${entry.correct ? 'correct' : 'wrong'}.`;
            case 'leave': return `${actor} left the game.`;
            case 'win': return `${actor} won the case (${titleCase(entry.termination)}).`;
            default: return `${actor} took an action.`;
        }
    }

    renderHistory() {
        const log = Array.isArray(this.game?.state?.log) ? this.game.state.log : [];
        const entries = log.map((entry) => JSON.stringify(entry));
        const previousEntries = Array.isArray(this.historyEntries) ? this.historyEntries : [];
        if (this.historyEntries !== null && entries.length === previousEntries.length && entries.every((entry, index) => entry === previousEntries[index])) return;
        const canAppend = this.historyEntries !== null && previousEntries.length > 0
            && entries.length >= previousEntries.length
            && previousEntries.every((entry, index) => entries[index] === entry);
        const nearBottom = !Number.isFinite(this.elements.history.scrollHeight)
            || this.elements.history.scrollHeight - this.elements.history.scrollTop - this.elements.history.clientHeight < 48;
        if (!canAppend) this.elements.history.replaceChildren();
        const start = canAppend ? previousEntries.length : 0;
        if (entries.length === 0) { const item = document.createElement('li'); item.textContent = 'No actions yet.'; this.elements.history.append(item); }
        for (let index = start; index < log.length; index += 1) {
            const item = document.createElement('li'); item.textContent = this.historyText(log[index]); this.elements.history.append(item);
        }
        if (entries.length > previousEntries.length && nearBottom) this.elements.history.scrollTop = this.elements.history.scrollHeight;
        this.historyEntries = entries;
    }

    renderLinks() {
        const owns = this.game?.viewer?.owns_seat === true;
        const links = loadClueLinks(this.gameId);
        const available = this.availability();
        this.elements.linksSection.hidden = !owns;
        this.elements.inviteUrl.value = this.absoluteUrl(links.play_url || '');
        this.elements.spectateUrl.value = this.absoluteUrl(links.spectate_url || gameHref(this.gameId));
        this.elements.rejoinUrl.value = this.absoluteUrl(links.rejoin_token ? rejoinHref(this.gameId, links.rejoin_token) : '');
        this.elements.createInvite.hidden = !available.canCreateInvite;
        this.elements.copyInvite.hidden = !available.canCreateInvite;
        this.elements.copyInvite.disabled = !available.canCreateInvite || !this.elements.inviteUrl.value || this.submitting;
        this.elements.copySpectate.disabled = !this.elements.spectateUrl.value || this.submitting;
        this.elements.copyRejoin.disabled = !this.elements.rejoinUrl.value || this.submitting;
        this.elements.createInvite.disabled = !available.canCreateInvite || this.submitting;
        this.elements.claimSection.hidden = owns || !this.readToken('invite') || this.game?.status !== 'waiting';
        this.elements.claimButton.disabled = this.submitting;
    }

    resultText() {
        const winner = this.game?.winner_seat ?? this.game?.state?.winner_seat;
        if (winner) return `${this.playerName(winner)} solved the case${this.game?.termination === 'last_detective' ? ' as the last active detective' : ''}.`;
        return this.game?.status === 'abandoned' ? 'The table was abandoned.' : 'The case is closed.';
    }

    renderResult() {
        const finished = this.game?.status === 'finished';
        this.elements.resultSection.hidden = !finished;
        this.elements.result.textContent = finished ? this.resultText() : '';
        const solution = finished ? this.game?.state?.solution : null;
        this.elements.solution.textContent = solution ? `Solution: ${this.cardLabel(solution.suspect)}, ${this.cardLabel(solution.weapon)}, ${this.cardLabel(solution.room)}.` : '';
    }

    selectDestination(destination) {
        this.selectedDestination = destination;
        this.elements.destination.value = destination;
        this.elements.moveButton.disabled = this.submitting || destination === '';
        this.board.setSelected(destination);
    }

    async refresh({ force = false, quiet = false } = {}) {
        if (this.destroyed || this.loading || this.submitting || this.gameId === '') return;
        this.loading = true;
        if (!quiet) this.message(this.elements.actionMessage, 'Loading the case...', 'neutral');
        try {
            const sinceVersion = force || this.stateVersion < 0 || this.needsFullState ? null : this.stateVersion;
            const game = await this.api.game(this.gameId, sinceVersion);
            this.applyGame(game);
            if (this.needsFullState) this.applyGame(await this.api.game(this.gameId), { announce: false });
            if (this.errorSource === 'load') this.showError('');
            if (!quiet) this.message(this.elements.actionMessage, 'Case loaded.', 'success');
        } catch (error) {
            const message = this.errorMessage(error, 'The Clue game could not be loaded.');
            this.showError(message, 'load');
            if (!quiet) this.message(this.elements.actionMessage, message, 'error');
        } finally { this.loading = false; }
    }

    async runAction(input, pendingMessage, successMessage = '') {
        if (this.submitting || !this.game) return;
        this.submitting = true;
        this.renderActions();
        this.message(this.elements.actionMessage, pendingMessage, 'neutral');
        try {
            const game = await this.api.action(this.gameId, { ...input, expected_version: this.stateVersion });
            this.applyGame(game);
            this.showError('');
            this.message(this.elements.actionMessage, successMessage || 'Action completed.', 'success');
        } catch (error) {
            const message = this.errorMessage(error, 'That Clue action failed.');
            if (error instanceof ClueApiError && error.code === 'state_conflict') await this.refreshAfterConflict();
            this.showError(message, 'action');
            this.message(this.elements.actionMessage, message, 'error');
        } finally { this.submitting = false; if (this.game) this.renderGame(); }
    }

    async refreshAfterConflict() {
        try { const latest = await this.api.game(this.gameId); this.applyGame(latest, { announce: false }); } catch { /* Preserve the conflict message. */ }
    }

    async restoreSeatFromUrl() {
        const token = this.readToken('rejoin');
        if (!token) return null;
        try {
            const bundle = await this.api.rejoin(token, this.gameId);
            saveClueLinks(this.gameId, bundle);
            this.cleanSecretParameters();
            this.applyGame(bundle.game, { announce: false });
            return 'Seat restored. Your recovery link was rotated and saved in this browser.';
        } catch (error) { return this.errorMessage(error, 'That recovery link could not restore this seat.'); }
    }

    async claimInvitation() {
        const token = this.readToken('invite');
        if (!token || this.submitting) return;
        this.submitting = true;
        this.elements.claimButton.disabled = true;
        try {
            const bundle = await this.api.claimLink(token, this.elements.claimSuspect.value);
            saveClueLinks(this.gameId, bundle);
            this.cleanSecretParameters();
            this.applyGame(bundle.game);
            this.message(this.elements.claimMessage, 'Invitation claimed. Save the private recovery link.', 'success');
        } catch (error) { this.message(this.elements.claimMessage, this.errorMessage(error, 'The invitation could not be claimed.'), 'error'); }
        finally { this.submitting = false; if (this.game) this.renderGame(); }
    }

    async createInvitation() {
        if (this.submitting || !this.availability().canCreateInvite) return;
        this.submitting = true;
        this.renderLinks();
        try {
            const links = await this.api.createLink(this.gameId);
            saveClueLinks(this.gameId, links);
            this.renderLinks();
            this.message(this.elements.linksMessage, 'A new invitation is ready.', 'success');
        } catch (error) { this.message(this.elements.linksMessage, this.errorMessage(error, 'The invitation could not be created.'), 'error'); }
        finally { this.submitting = false; this.renderLinks(); }
    }

    async copy(value, label) {
        if (!value) return this.message(this.elements.linksMessage, `No ${label} is available.`, 'error');
        try { await navigator.clipboard.writeText(value); this.message(this.elements.linksMessage, `${titleCase(label)} copied.`, 'success'); }
        catch { this.message(this.elements.linksMessage, `Copy failed. Select the ${label} field and copy it manually.`, 'error'); }
    }

    bind() {
        this.elements.startButton.addEventListener('click', () => this.runAction({ type: 'start' }, 'Starting the game...'));
        this.elements.rollButton.addEventListener('click', () => this.runAction({ type: 'roll' }, 'Rolling the dice...'));
        this.elements.passageButton.addEventListener('click', () => this.runAction({ type: 'passage' }, 'Taking the secret passage...'));
        this.elements.endTurnButton.addEventListener('click', () => this.runAction({ type: 'end_turn' }, 'Ending your turn...'));
        this.elements.leaveButton.addEventListener('click', () => { if (window.confirm('Leave this Clue game?')) this.runAction({ type: 'leave' }, 'Leaving the game...'); });
        this.elements.destination.addEventListener('change', () => this.selectDestination(this.elements.destination.value));
        this.elements.moveForm.addEventListener('submit', (event) => { event.preventDefault(); if (this.availability().destinations.includes(this.elements.destination.value)) this.runAction({ type: 'move', destination: this.elements.destination.value }, 'Moving...'); });
        this.elements.suggestForm.addEventListener('submit', (event) => { event.preventDefault(); if (this.availability().canSuggest) this.runAction({ type: 'suggest', suspect: this.elements.suggestSuspect.value, weapon: this.elements.suggestWeapon.value }, 'Making the suggestion...'); });
        this.elements.showCardForm.addEventListener('submit', (event) => { event.preventDefault(); if (this.availability().showCards.includes(this.elements.showCard.value)) this.runAction({ type: 'show_card', card_id: this.elements.showCard.value }, 'Showing the selected card privately...'); });
        this.elements.accuseForm.addEventListener('submit', (event) => {
            event.preventDefault();
            if (!this.availability().canAccuse) return;
            const suspect = this.cardLabel(this.elements.accuseSuspect.value); const weapon = this.cardLabel(this.elements.accuseWeapon.value); const room = this.cardLabel(this.elements.accuseRoom.value);
            if (window.confirm(`Accuse ${suspect} with the ${weapon} in the ${room}? A wrong accusation eliminates you.`)) this.runAction({ type: 'accuse', suspect: this.elements.accuseSuspect.value, weapon: this.elements.accuseWeapon.value, room: this.elements.accuseRoom.value }, 'Submitting the final accusation...');
        });
        this.elements.createInvite.addEventListener('click', () => this.createInvitation());
        this.elements.copyInvite.addEventListener('click', () => this.copy(this.elements.inviteUrl.value, 'invitation'));
        this.elements.copySpectate.addEventListener('click', () => this.copy(this.elements.spectateUrl.value, 'spectator link'));
        this.elements.copyRejoin.addEventListener('click', () => this.copy(this.elements.rejoinUrl.value, 'recovery link'));
        this.elements.claimButton.addEventListener('click', () => this.claimInvitation());
        document.addEventListener('visibilitychange', this.visibilityHandler);
        window.addEventListener('beforeunload', this.teardownHandler);
    }

    startPolling() { window.clearInterval(this.pollTimer); this.pollTimer = window.setInterval(() => this.refresh({ quiet: true }), POLL_MS); }
    teardown() { this.destroyed = true; window.clearInterval(this.pollTimer); this.pollTimer = 0; document.removeEventListener('visibilitychange', this.visibilityHandler); window.removeEventListener('beforeunload', this.teardownHandler); }

    async init() {
        this.bind();
        this.gameId = this.readGameId();
        if (!this.gameId) { this.showError('Open a Clue game with a valid game id.'); return; }
        try { this.setDefinition(await this.api.definition()); } catch (error) { this.showError(this.errorMessage(error, 'The mansion definition could not be loaded.')); return; }
        const restored = await this.restoreSeatFromUrl();
        await this.refresh({ force: true, quiet: Boolean(restored) });
        if (this.game?.viewer?.owns_seat && this.readToken('invite')) this.cleanSecretParameters();
        if (restored) this.message(this.elements.actionMessage, restored, restored.startsWith('Seat restored') ? 'success' : 'error');
        this.startPolling();
    }
}

const root = typeof document === 'undefined' ? null : document.querySelector('[data-clue-game]');
if (root) new ClueGameController(root).init();
