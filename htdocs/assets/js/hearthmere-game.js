import { HearthmereApi, HearthmereApiError, loadLinks, rejoinUrl, saveLinks } from './hearthmere-api.js';
import { HearthmereBoardView, hearthmereTargetLabel } from './hearthmere-board.js';
import { HearthmereHandView } from './hearthmere-hand.js';

const POLL_MS = 5000;
const GAME_ID_PATTERN = /^[A-Za-z0-9-]{1,128}$/;
const SEAT_SHAPES = Object.freeze(['circle', 'diamond', 'square', 'triangle']);
const ACTION_LABELS = Object.freeze({ setup_place: 'place your first cottage and trail', roll: 'roll the dice', discard: 'discard goods', move_fog: 'move the fog', build_trail: 'build a trail', build_cottage: 'build a cottage', build_hall: 'build a hall', buy_tiding: 'buy a tiding', bank_trade: 'trade with the bank', offer_trade: 'offer a trade', respond_trade: 'answer the trade', confirm_trade: 'complete the trade', cancel_trade: 'cancel the trade', play_tiding: 'play a tiding', end_turn: 'end your turn', leave: 'leave the game' });

/** @param {unknown} value */
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
/** @param {any} game */
const viewerKey = (game) => Number.isInteger(game?.viewer_seat) ? `seat-${game.viewer_seat}` : 'spectator';

/** Preserve omitted views only for the same server-resolved viewer and reject stale versions. */
export const mergeHearthmereGame = (current, incoming) => {
    if (!incoming || typeof incoming !== 'object') return { game: current, accepted: false, changed: false, viewerChanged: false };
    const nextVersion = Number(incoming.version); const currentVersion = current ? Number(current.version) : -1;
    if (!Number.isInteger(nextVersion) || (current && Number.isInteger(currentVersion) && nextVersion < currentVersion)) return { game: current, accepted: false, changed: false, viewerChanged: false };
    const viewerChanged = current !== null && viewerKey(current) !== viewerKey(incoming);
    const hasView = incoming.view !== undefined;
    const game = { ...(current || {}), ...incoming };
    if (!hasView) game.view = viewerChanged ? null : current?.view ?? null;
    return { game, accepted: true, changed: !current || nextVersion > currentVersion || viewerChanged || hasView, viewerChanged };
};

/** Every active action is copied from view.options; waiting controls use only the HTTP game envelope. */
export const hearthmereActionAvailability = (game, { submitting = false } = {}) => {
    const seated = Number.isInteger(game?.viewer_seat); const waiting = game?.status === 'waiting'; const active = game?.status === 'active';
    const options = seated && active && game?.view?.options && typeof game.view.options === 'object' ? game.view.options : null;
    const actions = !submitting && options && Array.isArray(options.actions) ? options.actions.map(String) : [];
    return {
        seated, waiting, active, actions,
        canStart: !submitting && seated && waiting && game.viewer_seat === game.host_seat && (game.seats?.length || 0) >= 2,
        canInvite: !submitting && seated && waiting && game.viewer_seat === game.host_seat && (game.seats?.length || 0) < Number(game.max_players || 0),
        canLeave: !submitting && seated && (waiting || actions.includes('leave')),
        trailEdges: options && Array.isArray(options.trail_edges) ? options.trail_edges.map(Number) : [],
        cottageVertices: options && Array.isArray(options.cottage_vertices) ? options.cottage_vertices.map(Number) : [],
        hallVertices: options && Array.isArray(options.hall_vertices) ? options.hall_vertices.map(Number) : [],
        setup: options && Array.isArray(options.setup) ? options.setup : [],
        fogTargets: options && Array.isArray(options.fog_targets) ? options.fog_targets : [],
        playableTidings: options && Array.isArray(options.playable_tidings) ? options.playable_tidings.map(String) : [],
        discardCount: Number(options?.discard_count) || 0,
    };
};

/** @param {any} game @param {Record<string, unknown>} input */
export const owedActionSignature = (game, input) => {
    const available = hearthmereActionAvailability(game);
    const type = String(input?.type || ''); const seat = game?.viewer_seat; const view = game?.view;
    if (type === 'discard' && available.actions.includes('discard')) {
        const owed = Array.isArray(view?.pending?.discards) ? view.pending.discards.find((item) => Number(item?.seat) === Number(seat)) : null;
        if (!owed || Number(owed.count) !== available.discardCount) return null;
        return JSON.stringify({ type, seat, count: available.discardCount, goods: input.goods });
    }
    if (type === 'respond_trade' && available.actions.includes('respond_trade')) {
        const trade = view?.pending?.trade; const response = Array.isArray(trade?.responses) ? trade.responses.find((item) => Number(item?.seat) === Number(seat)) : null;
        if (!trade || response?.status !== 'waiting') return null;
        return JSON.stringify({ type, seat, accept: input.accept === true, offerSeat: trade.seat, give: trade.give, want: trade.want });
    }
    return null;
};

export class HearthmereGameController {
    /** @param {HTMLElement} root @param {HearthmereApi} [api] */
    constructor(root, api = new HearthmereApi()) {
        this.root = root; this.api = api; this.gameId = ''; this.game = null; this.stateVersion = -1; this.loading = false; this.submitting = false; this.destroyed = false; this.pollTimer = 0; this.needsFullView = false; this.errorSource = '';
        this.selection = { mode: '', card: '', kind: '', id: null, vertex: null, edge: null, hex: null, victim: null, edges: [] };
        this.elements = this.resolveElements();
        this.board = new HearthmereBoardView(this.elements.board, { onSelect: (kind, id) => this.selectBoardTarget(kind, id) });
        this.hand = new HearthmereHandView(this.elements.hand, { onAction: (input, message) => this.runAction(input, message), onMode: (mode, card) => this.beginMode(mode, card), onMessage: (message, tone) => this.message(this.elements.actionMessage, message, tone) });
        this.visibilityHandler = () => { if (!document.hidden) this.refresh({ quiet: true }); };
        this.teardownHandler = () => this.teardown();
    }

    /** @returns {Record<string, any>} */
    resolveElements() {
        /** @param {string} id @returns {any} */
        const required = (id) => { const element = document.getElementById(id); if (!element) throw new Error(`Hearthmere game initialization failed: missing #${id}.`); return element; };
        return {
            summary: required('hearthmere-game-summary'), error: required('hearthmere-game-error'), turnStatus: required('hearthmere-turn-status'), viewerStatus: required('hearthmere-viewer-status'), dice: required('hearthmere-dice'), board: required('hearthmere-board'),
            actionPanel: required('hearthmere-action-panel'), guidance: required('hearthmere-action-guidance'), actionMessage: required('hearthmere-action-message'), startButton: required('hearthmere-start-button'), rollButton: required('hearthmere-roll-button'), buildTrail: required('hearthmere-build-trail-button'), buildCottage: required('hearthmere-build-cottage-button'), buildHall: required('hearthmere-build-hall-button'), buyTiding: required('hearthmere-buy-tiding-button'), endTurn: required('hearthmere-end-turn-button'), leaveButton: required('hearthmere-leave-button'),
            targetForm: required('hearthmere-target-form'), targetInstructions: required('hearthmere-target-instructions'), targetSelect: required('hearthmere-target-select'), secondaryField: required('hearthmere-secondary-field'), secondaryLabel: required('hearthmere-secondary-label'), secondarySelect: required('hearthmere-secondary-select'), confirmTarget: required('hearthmere-confirm-target'), cancelTarget: required('hearthmere-cancel-target'),
            seats: required('hearthmere-seat-list'), linksSection: required('hearthmere-links-section'), invite: required('hearthmere-game-invite'), createInvite: required('hearthmere-create-invite'), copyInvite: required('hearthmere-copy-invite'), spectate: required('hearthmere-game-spectate'), copySpectate: required('hearthmere-copy-spectate'), recovery: required('hearthmere-game-recovery'), copyRecovery: required('hearthmere-copy-recovery'), linksMessage: required('hearthmere-links-message'),
            handSection: required('hearthmere-hand-section'), hand: required('hearthmere-hand'), log: required('hearthmere-log'), resultSection: required('hearthmere-result-section'), result: required('hearthmere-result'), announcer: required('hearthmere-announcer'),
        };
    }

    message(element, text, tone = '') { element.textContent = text; element.dataset.tone = tone; }
    announce(text) { if (text) this.elements.announcer.textContent = text; }
    showError(text, source = 'load') { this.elements.error.hidden = text === ''; this.message(this.elements.error, text, text ? 'error' : ''); this.errorSource = text ? source : ''; if (text) this.announce(text); }
    availability() { return hearthmereActionAvailability(this.game, { submitting: this.submitting }); }
    actions() { return new Set(this.availability().actions); }
    readGameId() { const value = new URLSearchParams(window.location.search).get('game') || ''; return GAME_ID_PATTERN.test(value) ? value : ''; }
    readToken(name) { return new URLSearchParams(window.location.search).get(name) || ''; }
    cleanSecrets() { const url = new URL(window.location.href); url.searchParams.delete('invite'); url.searchParams.delete('rejoin'); window.history.replaceState({}, '', `${url.pathname}${url.search}${url.hash}`); }
    absoluteUrl(value) { try { return value ? new URL(String(value), window.location.origin).toString() : ''; } catch { return ''; } }
    playerName(seat) { return String(this.game?.seats?.find?.((item) => Number(item?.seat) === Number(seat))?.display_name || `Seat ${seat}`); }

    errorMessage(error, fallback) {
        const messages = { state_conflict: 'The settlement changed before your action arrived.', seat_required: 'Only a seated settler can do that.', game_not_active: 'This settlement is not active.', not_your_turn: 'It is not your turn.', illegal_action: 'That action is no longer offered.', link_not_found: 'That invitation is invalid or expired.', rejoin_not_found: 'That recovery link is invalid or has already been replaced.', game_not_found: 'That Hearthmere game was not found.', host_required: 'Only the host can do that.', game_full: 'That settlement has no open seat.' };
        const code = error instanceof HearthmereApiError ? error.code : ''; return messages[code] || (error instanceof Error && error.message.trim() ? error.message : fallback);
    }

    applyGame(incoming, { announce = true } = {}) {
        const previous = this.game; const merged = mergeHearthmereGame(previous, incoming); if (!merged.accepted) return false;
        this.game = merged.game; this.stateVersion = Number(this.game.version); this.needsFullView = merged.viewerChanged && incoming.view === undefined;
        if (incoming.view !== undefined) this.needsFullView = false;
        if (merged.changed) this.render(); if (announce && previous && merged.changed) this.announceChanges(previous); return merged.changed;
    }

    announceChanges(previous) {
        const messages = []; const view = this.game?.view; const seat = this.game?.viewer_seat;
        if (previous.status === 'waiting' && this.game?.status === 'active') messages.push('The Hearthmere game has started.');
        if (Number.isInteger(seat) && previous.view?.turn_seat !== view?.turn_seat && view?.turn_seat === seat) messages.push('It is your turn.');
        if (Number.isInteger(seat) && !owedActionSignature(previous, { type: 'discard', goods: {} }) && this.actions().has('discard')) messages.push(`You must discard ${view.options.discard_count} goods.`);
        if (Number.isInteger(seat) && !owedActionSignature(previous, { type: 'respond_trade', accept: false }) && this.actions().has('respond_trade')) messages.push('A player trade needs your answer.');
        if (previous.status !== 'finished' && this.game?.status === 'finished') messages.push(this.resultText());
        this.announce(messages.join(' '));
    }

    render() { this.renderStatus(); this.renderSeats(); this.renderActions(); this.renderBoard(); this.renderHand(); this.renderLinks(); this.renderLog(); this.renderResult(); }

    renderStatus() {
        const status = this.game?.status || 'loading'; const view = this.game?.view; this.root.dataset.phase = view?.phase || status;
        this.elements.viewerStatus.textContent = Number.isInteger(this.game?.viewer_seat) ? `Playing seat ${this.game.viewer_seat}` : 'Spectating';
        if (status === 'waiting') { this.elements.summary.textContent = `${this.game?.seats?.length || 0} of ${this.game?.max_players || '?'} settlers seated. The host can start with at least two.`; this.elements.turnStatus.textContent = 'Waiting room'; }
        else if (status === 'active' && view) { this.elements.summary.textContent = `${this.playerName(view.turn_seat)} is tending the settlement.`; this.elements.turnStatus.textContent = `${titleCase(view.phase)} · turn ${view.turn}`; }
        else if (status === 'finished') { this.elements.summary.textContent = this.resultText(); this.elements.turnStatus.textContent = 'Finished'; }
        else if (status === 'abandoned') { this.elements.summary.textContent = 'The settlement has been abandoned.'; this.elements.turnStatus.textContent = 'Abandoned'; }
        else { this.elements.summary.textContent = 'Loading the settlement...'; this.elements.turnStatus.textContent = 'Loading'; }
        const dice = Array.isArray(view?.dice) ? view.dice : null; const previous = this.elements.dice.textContent; this.elements.dice.textContent = dice ? `${dice[0]} + ${dice[1]}` : '—'; this.elements.dice.setAttribute('aria-label', dice ? `Dice show ${dice[0]} and ${dice[1]}` : 'Dice have not been rolled');
        if (dice && previous !== this.elements.dice.textContent) { this.root.dataset.diceMoving = 'true'; window.setTimeout(() => { delete this.root.dataset.diceMoving; }, 1000); }
    }

    renderSeats() {
        const viewPlayers = new Map((Array.isArray(this.game?.view?.players) ? this.game.view.players : []).map((player) => [Number(player.seat), player])); const fragment = document.createDocumentFragment();
        for (let seat = 0; seat < Number(this.game?.max_players || 0); seat += 1) {
            const identity = this.game?.seats?.find?.((item) => Number(item.seat) === seat); const player = viewPlayers.get(seat); const item = document.createElement('li'); item.dataset.seat = String(seat);
            const heading = document.createElement('span'); heading.className = 'hearthmere-seat-heading'; const marker = document.createElement('span'); marker.className = 'hearthmere-seat-marker'; marker.dataset.seat = String(seat); marker.dataset.shape = SEAT_SHAPES[seat] || 'circle'; marker.setAttribute('aria-hidden', 'true'); heading.append(marker, document.createTextNode(identity ? `Seat ${seat}: ${identity.display_name}` : `Seat ${seat}: open`)); item.append(heading);
            if (identity) { const tags = [this.game.host_seat === seat ? 'host' : '', this.game.viewer_seat === seat ? 'you' : '', player?.left ? 'left' : ''].filter(Boolean); const meta = document.createElement('span'); meta.className = 'hearthmere-seat-meta'; meta.textContent = player ? `${player.renown} renown · ${player.goods_count} goods · ${player.tidings_count} tidings · trail ${player.trail_length}${player.longest_trail ? ' · longest trail' : ''}${player.lantern_keeper ? ' · lantern keeper' : ''}${tags.length ? ` · ${tags.join(', ')}` : ''}` : tags.join(', '); item.append(meta); }
            fragment.append(item);
        }
        this.elements.seats.replaceChildren(fragment);
    }

    currentTargetConfig() {
        const available = this.availability(); const actions = new Set(available.actions); const mode = this.selection.mode;
        if (mode === 'setup_place' && actions.has('setup_place')) {
            if (Number.isInteger(this.selection.vertex)) { const match = available.setup.find((item) => Number(item.vertex) === this.selection.vertex); return { kind: 'edge', ids: (match?.edges || []).map(Number), label: 'Choose the neighboring setup trail', confirm: 'Place cottage and trail' }; }
            return { kind: 'vertex', ids: available.setup.map((item) => Number(item.vertex)), label: 'Choose a setup cottage vertex', confirm: 'Continue to trail' };
        }
        if (mode === 'move_fog' && actions.has('move_fog')) return { kind: 'hex', ids: available.fogTargets.map((item) => Number(item.hex)), label: 'Choose the fog destination', confirm: 'Move fog' };
        if (mode === 'lantern_watch' && actions.has('play_tiding') && available.playableTidings.includes('lantern_watch')) return { kind: 'hex', ids: available.fogTargets.map((item) => Number(item.hex)), label: 'Choose the Lantern Watch fog destination', confirm: 'Play Lantern Watch' };
        if (mode === 'build_trail' && actions.has('build_trail')) return { kind: 'edge', ids: available.trailEdges, label: 'Choose a trail edge', confirm: 'Build trail' };
        if (mode === 'build_cottage' && actions.has('build_cottage')) return { kind: 'vertex', ids: available.cottageVertices, label: 'Choose a cottage vertex', confirm: 'Build cottage' };
        if (mode === 'build_hall' && actions.has('build_hall')) return { kind: 'vertex', ids: available.hallVertices, label: 'Choose a cottage to upgrade', confirm: 'Build hall' };
        if (mode === 'trailblazers' && actions.has('play_tiding') && available.playableTidings.includes('trailblazers')) return { kind: 'edge', ids: available.trailEdges, label: 'Choose one or two free trail edges', confirm: 'Play Trailblazers', multiple: true };
        return null;
    }

    renderBoard() {
        const config = this.currentTargetConfig(); const targets = { hexes: [], vertices: [], edges: [] };
        if (config?.kind === 'hex') targets.hexes = config.ids;
        else if (config?.kind === 'vertex') targets.vertices = config.ids;
        else if (config?.kind === 'edge') targets.edges = config.ids;
        const selectedIds = config?.multiple ? this.selection.edges : [];
        this.board.setState({ view: this.game?.view, targets, selection: { kind: config?.kind, id: this.selection.id, ids: selectedIds }, busy: this.submitting });
    }

    guidanceText() {
        const available = this.availability(); if (!this.game) return 'Loading the shore...';
        if (available.waiting) { if (!available.seated) return 'You are watching the waiting room.'; if (available.canStart) return 'Enough settlers are seated. You may start the game.'; return this.game.viewer_seat === this.game.host_seat ? 'Invite another settler, then start when ready.' : 'Waiting for the host to start.'; }
        if (!available.seated) return 'You are spectating the public island, seats, chronicle, and result.';
        if (!this.game.view?.options) return 'Waiting for the latest private options.';
        if (available.actions.length === 0) return 'Waiting for another settler.';
        return `The server offers: ${available.actions.map((action) => ACTION_LABELS[action] || titleCase(action)).join(', ')}.`;
    }

    renderActions() {
        const available = this.availability(); const actions = new Set(available.actions);
        if (!this.submitting && this.selection.mode && !this.currentTargetConfig()) this.selection = { mode: '', card: '', kind: '', id: null, vertex: null, edge: null, hex: null, victim: null, edges: [] };
        this.elements.actionPanel.hidden = !available.seated; this.elements.guidance.textContent = this.guidanceText();
        this.elements.startButton.hidden = !available.canStart; this.elements.rollButton.hidden = !actions.has('roll'); this.elements.buildTrail.hidden = !actions.has('build_trail'); this.elements.buildCottage.hidden = !actions.has('build_cottage'); this.elements.buildHall.hidden = !actions.has('build_hall'); this.elements.buyTiding.hidden = !actions.has('buy_tiding'); this.elements.endTurn.hidden = !actions.has('end_turn'); this.elements.leaveButton.hidden = !available.canLeave;
        [this.elements.startButton, this.elements.rollButton, this.elements.buildTrail, this.elements.buildCottage, this.elements.buildHall, this.elements.buyTiding, this.elements.endTurn, this.elements.leaveButton].forEach((button) => { button.disabled = this.submitting; });
        if (!this.selection.mode && actions.has('setup_place')) this.beginMode('setup_place', '', { render: false });
        if (!this.selection.mode && actions.has('move_fog')) this.beginMode('move_fog', '', { render: false });
        this.renderTargetForm();
    }

    populateSelect(select, values, kind) {
        const current = select.value; const fragment = document.createDocumentFragment(); values.forEach((value) => { const item = document.createElement('option'); item.value = String(value); item.textContent = hearthmereTargetLabel(this.game?.view?.board, kind, value); fragment.append(item); }); select.replaceChildren(fragment); if (values.map(String).includes(current)) select.value = current;
    }

    renderTargetForm() {
        const config = this.currentTargetConfig(); this.elements.targetForm.hidden = !config; if (!config) return;
        this.elements.targetInstructions.textContent = config.label;
        let selected = this.selection[config.kind] ?? this.selection.id;
        if (config.multiple) {
            const fragment = document.createDocumentFragment(); const placeholder = document.createElement('option'); placeholder.value = ''; placeholder.textContent = this.selection.edges.length ? `${this.selection.edges.length} edge${this.selection.edges.length === 1 ? '' : 's'} selected — add or remove` : 'Choose an edge to add'; fragment.append(placeholder);
            config.ids.forEach((value) => { const item = document.createElement('option'); item.value = String(value); item.textContent = `${this.selection.edges.includes(value) ? 'Remove' : 'Add'} ${hearthmereTargetLabel(this.game?.view?.board, 'edge', value)}`; fragment.append(item); }); this.elements.targetSelect.replaceChildren(fragment); this.elements.targetSelect.value = '';
        } else {
            this.populateSelect(this.elements.targetSelect, config.ids, config.kind); if (!config.ids.includes(Number(selected))) selected = config.ids[0] ?? null; if (selected !== null) this.elements.targetSelect.value = String(selected);
        }
        this.elements.confirmTarget.textContent = config.confirm; this.elements.confirmTarget.disabled = this.submitting || config.ids.length === 0;
        const fog = ['move_fog', 'lantern_watch'].includes(this.selection.mode); this.elements.secondaryField.hidden = !fog;
        if (fog) { const target = this.availability().fogTargets.find((item) => Number(item.hex) === Number(this.selection.hex ?? selected)); const victims = Array.isArray(target?.victims) ? target.victims.map(Number) : []; this.elements.secondaryLabel.textContent = 'Settler to take from'; const fragment = document.createDocumentFragment(); const none = document.createElement('option'); none.value = ''; none.textContent = victims.length ? 'Choose a neighboring settler' : 'No eligible settler'; fragment.append(none); victims.forEach((seat) => { const item = document.createElement('option'); item.value = String(seat); item.textContent = `${this.playerName(seat)} (seat ${seat})`; fragment.append(item); }); this.elements.secondarySelect.replaceChildren(fragment); if (Number.isInteger(this.selection.victim) && victims.includes(this.selection.victim)) this.elements.secondarySelect.value = String(this.selection.victim); else if (victims.length === 1) { this.selection.victim = victims[0]; this.elements.secondarySelect.value = String(victims[0]); } }
    }

    targetSelectionReady(config) {
        if (config.multiple) return this.selection.edges.length >= 1 && this.selection.edges.length <= 2 && this.selection.edges.every((id) => config.ids.includes(id));
        if (this.selection.mode === 'setup_place') return Number.isInteger(this.selection.vertex) && Number.isInteger(this.selection.edge);
        const value = this.selection[config.kind] ?? this.selection.id; if (!config.ids.includes(Number(value))) return false;
        if (['move_fog', 'lantern_watch'].includes(this.selection.mode)) { const target = this.availability().fogTargets.find((item) => Number(item.hex) === Number(value)); const victims = Array.isArray(target?.victims) ? target.victims.map(Number) : []; return victims.length === 0 || victims.includes(Number(this.selection.victim)); }
        return true;
    }

    beginMode(mode, card = '', { render = true } = {}) { this.selection = { mode, card, kind: '', id: null, vertex: null, edge: null, hex: null, victim: null, edges: [] }; if (render) { this.renderActions(); this.renderBoard(); this.message(this.elements.actionMessage, 'Choose an offered target on the board or in the labelled control.', 'neutral'); } }
    cancelMode() { this.selection = { mode: '', card: '', kind: '', id: null, vertex: null, edge: null, hex: null, victim: null, edges: [] }; this.renderActions(); this.renderBoard(); }

    selectBoardTarget(kind, id) {
        const config = this.currentTargetConfig(); if (!config || config.kind !== kind || !config.ids.includes(id)) return;
        if (config.multiple) { this.selection.edges = this.selection.edges.includes(id) ? this.selection.edges.filter((edge) => edge !== id) : [...this.selection.edges, id].slice(-2); }
        else if (this.selection.mode === 'setup_place' && kind === 'vertex') { this.selection.vertex = id; this.selection.id = null; }
        else { this.selection[kind] = id; this.selection.id = id; if (kind === 'hex') this.selection.victim = null; }
        this.renderBoard(); this.renderTargetForm();
    }

    syncTargetSelect() {
        const config = this.currentTargetConfig(); if (!config) return; const id = Number(this.elements.targetSelect.value); if (!config.ids.includes(id)) return;
        if (config.multiple) { this.selection.edges = this.selection.edges.includes(id) ? this.selection.edges.filter((edge) => edge !== id) : [...this.selection.edges, id].slice(-2); }
        else if (this.selection.mode === 'setup_place' && config.kind === 'vertex') this.selection.vertex = id;
        else { this.selection[config.kind] = id; this.selection.id = id; }
        this.renderBoard(); this.renderTargetForm();
    }

    confirmTarget() {
        const config = this.currentTargetConfig(); if (!config) return;
        if (this.selection.mode === 'setup_place' && !Number.isInteger(this.selection.vertex)) { this.selection.vertex = Number(this.elements.targetSelect.value); this.renderBoard(); this.renderTargetForm(); return; }
        if (!config.multiple && !Number.isInteger(this.selection[config.kind])) { const id = Number(this.elements.targetSelect.value); this.selection[config.kind] = id; this.selection.id = id; }
        if (['move_fog', 'lantern_watch'].includes(this.selection.mode)) this.selection.victim = this.elements.secondarySelect.value === '' ? null : Number(this.elements.secondarySelect.value);
        if (!this.targetSelectionReady(this.currentTargetConfig())) { this.message(this.elements.actionMessage, 'Complete the offered target choices before confirming.', 'error'); return; }
        const mode = this.selection.mode; let input;
        if (mode === 'setup_place') input = { type: 'setup_place', vertex: this.selection.vertex, edge: this.selection.edge };
        else if (mode === 'move_fog') input = { type: 'move_fog', hex: this.selection.hex, victim_seat: this.selection.victim };
        else if (mode === 'build_trail') input = { type: 'build_trail', edge: this.selection.edge };
        else if (mode === 'build_cottage') input = { type: 'build_cottage', vertex: this.selection.vertex };
        else if (mode === 'build_hall') input = { type: 'build_hall', vertex: this.selection.vertex };
        else if (mode === 'lantern_watch') input = { type: 'play_tiding', card: 'lantern_watch', hex: this.selection.hex, victim_seat: this.selection.victim };
        else if (mode === 'trailblazers') input = { type: 'play_tiding', card: 'trailblazers', edges: [...this.selection.edges] };
        if (input) this.runAction(input, `Confirming ${ACTION_LABELS[input.type] || 'action'}...`, { clearSelection: true });
    }

    renderHand() { const spectator = !Number.isInteger(this.game?.viewer_seat) || !this.game?.view?.self; this.elements.handSection.hidden = spectator; this.hand.setState(spectator ? null : this.game.view, { busy: this.submitting }); }

    renderLinks() {
        const seated = Number.isInteger(this.game?.viewer_seat); this.elements.linksSection.hidden = !seated || !this.game; if (!seated || !this.game) return;
        const available = this.availability(); const saved = loadLinks(this.gameId); this.elements.invite.value = this.absoluteUrl(saved.play_url); this.elements.spectate.value = this.absoluteUrl(`/hearthmere/game.php?game=${encodeURIComponent(this.gameId)}`); this.elements.recovery.value = saved.rejoin_token ? this.absoluteUrl(rejoinUrl(this.gameId, saved.rejoin_token)) : '';
        this.elements.createInvite.hidden = !available.canInvite; this.elements.copyInvite.disabled = this.elements.invite.value === ''; this.elements.copyRecovery.disabled = this.elements.recovery.value === '';
    }

    renderLog() { const entries = Array.isArray(this.game?.view?.log) ? this.game.view.log : []; const fragment = document.createDocumentFragment(); if (!entries.length) { const item = document.createElement('li'); item.textContent = 'No actions yet.'; fragment.append(item); } else entries.slice(-40).forEach((entry) => { const item = document.createElement('li'); item.textContent = entry.seat === null ? String(entry.text) : `${this.playerName(entry.seat)}: ${entry.text}`; fragment.append(item); }); this.elements.log.replaceChildren(fragment); }
    resultText() { const view = this.game?.view; if (!view || view.winner_seat === null || view.winner_seat === undefined) return this.game?.status === 'abandoned' ? 'The settlement was abandoned.' : 'The game has ended without a winner.'; const reason = view.termination === 'last_player' ? 'as the last settler remaining' : 'by reaching ten renown'; return `${this.playerName(view.winner_seat)} won ${reason}.`; }
    renderResult() { const finished = ['finished', 'abandoned'].includes(this.game?.status); this.elements.resultSection.hidden = !finished; if (finished) this.elements.result.textContent = this.resultText(); }

    async refresh({ force = false, quiet = false } = {}) {
        if (this.destroyed || this.loading || this.submitting || !this.gameId) return false; this.loading = true; if (!quiet) this.message(this.elements.actionMessage, 'Loading the latest settlement...', 'neutral');
        try { const since = force || this.stateVersion < 0 || this.needsFullView ? null : this.stateVersion; this.applyGame(await this.api.game(this.gameId, since)); if (this.needsFullView) this.applyGame(await this.api.game(this.gameId), { announce: false }); if (this.errorSource === 'load') this.showError(''); if (!quiet) this.message(this.elements.actionMessage, 'Settlement loaded.', 'success'); return true; }
        catch (error) { const message = this.errorMessage(error, 'The Hearthmere game could not be loaded.'); this.showError(message, 'load'); if (!quiet) this.message(this.elements.actionMessage, message, 'error'); return false; }
        finally { this.loading = false; }
    }

    async refetchAfterConflict() { try { this.applyGame(await this.api.game(this.gameId), { announce: false }); return true; } catch { return false; } }

    async runAction(input, pendingMessage = 'Sending action...', { clearSelection = false } = {}) {
        if (this.submitting || !this.game) return false; const retrySignature = owedActionSignature(this.game, input); this.submitting = true; this.renderActions(); this.renderHand(); this.message(this.elements.actionMessage, pendingMessage, 'neutral');
        try { const result = await this.api.action(this.gameId, { ...input, expected_version: this.stateVersion }); this.applyGame(result); if (clearSelection) this.cancelMode(); this.showError(''); this.message(this.elements.actionMessage, 'Action completed.', 'success'); return true; }
        catch (error) {
            if (error instanceof HearthmereApiError && error.status === 409 && error.code === 'state_conflict') {
                await this.refetchAfterConflict(); const stillOwed = retrySignature !== null && owedActionSignature(this.game, input) === retrySignature;
                if (stillOwed) {
                    try { const retried = await this.api.action(this.gameId, { ...input, expected_version: this.stateVersion }); this.applyGame(retried); this.showError(''); this.message(this.elements.actionMessage, 'The required response was resent after the board changed.', 'success'); return true; }
                    catch (retryError) { error = retryError; }
                } else {
                    const message = retrySignature === null ? 'The settlement changed. Your selection is still here; review it and confirm again.' : 'The settlement changed and that response is no longer owed.'; this.showError(message, 'action'); this.message(this.elements.actionMessage, message, 'error'); return false;
                }
            }
            const message = this.errorMessage(error, 'That Hearthmere action failed.'); this.showError(message, 'action'); this.message(this.elements.actionMessage, message, 'error'); return false;
        } finally { this.submitting = false; if (this.game) this.render(); }
    }

    async createInvite() { if (!this.availability().canInvite) return; try { const links = await this.api.createLink(this.gameId); saveLinks(this.gameId, links); this.renderLinks(); this.message(this.elements.linksMessage, 'Invitation created.', 'success'); } catch (error) { this.message(this.elements.linksMessage, this.errorMessage(error, 'The invitation could not be created.'), 'error'); } }
    async copyValue(input, label) { if (!input.value) return; try { await navigator.clipboard.writeText(input.value); this.message(this.elements.linksMessage, `${label} copied.`, 'success'); } catch { input.select(); this.message(this.elements.linksMessage, `Copy the selected ${label.toLowerCase()}.`, 'neutral'); } }

    bindEvents() {
        this.elements.startButton.addEventListener('click', () => { if (this.availability().canStart) this.runAction({ type: 'start' }, 'Lighting the first hearth...'); });
        this.elements.rollButton.addEventListener('click', () => { if (this.actions().has('roll')) this.runAction({ type: 'roll' }, 'Rolling the dice...'); });
        this.elements.buildTrail.addEventListener('click', () => { if (this.actions().has('build_trail')) this.beginMode('build_trail'); });
        this.elements.buildCottage.addEventListener('click', () => { if (this.actions().has('build_cottage')) this.beginMode('build_cottage'); });
        this.elements.buildHall.addEventListener('click', () => { if (this.actions().has('build_hall')) this.beginMode('build_hall'); });
        this.elements.buyTiding.addEventListener('click', () => { if (this.actions().has('buy_tiding')) this.runAction({ type: 'buy_tiding' }, 'Buying a tiding...'); });
        this.elements.endTurn.addEventListener('click', () => { if (this.actions().has('end_turn')) this.runAction({ type: 'end_turn' }, 'Ending the turn...'); });
        this.elements.leaveButton.addEventListener('click', () => { if (this.availability().canLeave && window.confirm('Leave this Hearthmere game? Your seat and pieces will be marked as left.')) this.runAction({ type: 'leave' }, 'Leaving the settlement...'); });
        this.elements.targetSelect.addEventListener('change', () => this.syncTargetSelect()); this.elements.secondarySelect.addEventListener('change', () => { this.selection.victim = this.elements.secondarySelect.value === '' ? null : Number(this.elements.secondarySelect.value); this.renderTargetForm(); });
        this.elements.targetForm.addEventListener('submit', (event) => { event.preventDefault(); this.confirmTarget(); }); this.elements.cancelTarget.addEventListener('click', () => this.cancelMode());
        this.elements.createInvite.addEventListener('click', () => this.createInvite()); this.elements.copyInvite.addEventListener('click', () => this.copyValue(this.elements.invite, 'Invitation')); this.elements.copySpectate.addEventListener('click', () => this.copyValue(this.elements.spectate, 'Spectator link')); this.elements.copyRecovery.addEventListener('click', () => this.copyValue(this.elements.recovery, 'Recovery link'));
        document.addEventListener('visibilitychange', this.visibilityHandler); window.addEventListener('pagehide', this.teardownHandler, { once: true });
    }

    async restoreSecretLink() {
        const invite = this.readToken('invite'); const rejoin = this.readToken('rejoin'); if (!invite && !rejoin) return false;
        try { const bundle = invite ? await this.api.claimLink(invite) : await this.api.rejoin(rejoin); const game = bundle?.game; if (!game?.id) throw new Error('The Hearthmere service did not return a game.'); this.gameId = game.id; saveLinks(this.gameId, bundle); this.applyGame(game, { announce: false }); this.message(this.elements.actionMessage, invite ? 'Invitation claimed. Save your private recovery link.' : 'Seat recovered. Your recovery link was rotated.', 'success'); return true; }
        finally { this.cleanSecrets(); }
    }

    async start() {
        this.bindEvents(); this.gameId = this.readGameId();
        try { await this.restoreSecretLink(); } catch (error) { this.showError(this.errorMessage(error, 'That private link could not be used.'), 'link'); }
        if (!this.gameId) { this.showError('Open a Hearthmere game from the lobby or a valid invitation.', 'load'); this.render(); return; }
        if (!this.game) await this.refresh(); else this.render(); this.pollTimer = window.setInterval(() => this.refresh({ quiet: true }), POLL_MS);
    }

    teardown() { this.destroyed = true; if (this.pollTimer) window.clearInterval(this.pollTimer); document.removeEventListener('visibilitychange', this.visibilityHandler); }
}

export { POLL_MS as HEARTHMERE_POLL_MS };

if (typeof document !== 'undefined') {
    const root = document.querySelector('[data-hearthmere-game]');
    if (root instanceof HTMLElement) new HearthmereGameController(root).start();
}
