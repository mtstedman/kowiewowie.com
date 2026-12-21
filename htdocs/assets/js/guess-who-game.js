import { GuessWhoApi, GuessWhoApiError } from './guess-who-api.js';
import { GuessWhoBoardView } from './guess-who-board.js';
import { CharacterPortrait } from './guess-who-portraits.js';

const POLL_MS = 5000;
const NOTIFICATION_KEY = 'wowie.guess-who.turnNotificationsEnabled';
const INVITE_PREFIX = 'wowie.guess-who.invite.';
const REJOIN_PREFIX = 'wowie.guess-who.rejoin.';
const GAME_ID_PATTERN = /^[A-Za-z0-9_-]{1,128}$/;
const DETAIL_KEYS = Object.freeze(['characters', 'questions', 'turns', 'remaining', 'secrets']);

const titleCase = (value) => {
    const text = String(value || '').replaceAll('_', ' ').trim();
    return text === '' ? 'Unknown' : text.replace(/\b\w/g, (letter) => letter.toUpperCase());
};

/** Preserve detail fields omitted by an unchanged-version poll response. */
export const mergeGuessWhoGame = (current, incoming) => {
    const merged = { ...(current || {}), ...(incoming || {}) };
    DETAIL_KEYS.forEach((key) => {
        if (incoming?.[key] === undefined && current?.[key] !== undefined) merged[key] = current[key];
    });
    return merged;
};

/** Pure action gate shared by the renderer and regression tests. */
export const guessWhoActionAvailability = (game, { submitting = false, loading = false } = {}) => {
    const ownsSeat = game?.viewer?.owns_seat === true;
    const active = game?.status === 'active';
    const controlsTurn = game?.viewer?.controls_current_turn === true;
    const busy = submitting || (loading && !game);
    return {
        ownsSeat,
        canAct: ownsSeat && active && controlsTurn && !busy,
        canResign: ownsSeat && active && !busy,
    };
};

export class GuessWhoGameController {
    /** @param {Element} root @param {GuessWhoApi} [api] */
    constructor(root, api = new GuessWhoApi()) {
        this.root = root;
        this.api = api;
        this.gameId = '';
        this.game = null;
        this.stateVersion = -1;
        this.loading = false;
        this.submitting = false;
        this.pollTimer = 0;
        this.notificationsEnabled = false;
        this.displayedSeat = 'red';
        this.selectedCharacter = null;
        this.elements = this.resolveElements();
        this.board = new GuessWhoBoardView(this.elements.board, {
            onSelect: (character) => this.handleSelection(character),
            onMessage: (message, tone) => this.message(this.elements.boardMessage, message, tone),
        });
    }

    resolveElements() {
        /** @param {string} id @returns {any} */
        const byId = (id) => document.getElementById(id);
        return {
            summary: byId('guess-who-game-summary'), error: byId('guess-who-game-error'),
            turnStatus: byId('guess-who-turn-status'), gameStatus: byId('guess-who-game-status'), seatStatus: byId('guess-who-seat-status'), resignButton: byId('guess-who-resign-button'),
            board: byId('guess-who-board'), boardMessage: byId('guess-who-board-message'), spectatorControls: byId('guess-who-spectator-board-controls'),
            viewRedButton: byId('guess-who-view-red-button'), viewBlueButton: byId('guess-who-view-blue-button'),
            guessControls: byId('guess-who-guess-controls'), guessButton: byId('guess-who-guess-button'), guessConfirm: byId('guess-who-guess-confirm'),
            guessConfirmText: byId('guess-who-guess-confirm-text'), confirmGuessButton: byId('guess-who-confirm-guess-button'), cancelGuessButton: byId('guess-who-cancel-guess-button'),
            resultSection: byId('guess-who-result-section'), resultText: byId('guess-who-result-text'), revealedSecrets: byId('guess-who-revealed-secrets'),
            secretSection: byId('guess-who-secret-section'), ownSecret: byId('guess-who-own-secret'),
            questionsSection: byId('guess-who-questions-section'), questionGroups: byId('guess-who-question-groups'),
            redPlayer: byId('guess-who-red-player'), bluePlayer: byId('guess-who-blue-player'), viewerPlayer: byId('guess-who-viewer-player'),
            inviteSection: byId('guess-who-invite-section'), inviteUrl: byId('guess-who-game-invite-url'), copyInviteButton: byId('guess-who-copy-invite-button'), newInviteButton: byId('guess-who-new-invite-button'), inviteMessage: byId('guess-who-invite-message'),
            linksSection: byId('guess-who-links-section'), spectatorUrl: byId('guess-who-spectator-url'), createSpectatorButton: byId('guess-who-create-spectator-button'), copySpectatorButton: byId('guess-who-copy-spectator-button'), rejoinUrl: byId('guess-who-game-rejoin-url'), copyRejoinButton: byId('guess-who-copy-rejoin-button'), linksMessage: byId('guess-who-links-message'),
            profileForm: byId('guess-who-game-profile-form'), displayName: byId('guess-who-game-display-name'), saveNameButton: byId('guess-who-save-name-button'), notificationToggle: byId('guess-who-turn-notifications'), profileMessage: byId('guess-who-profile-message'),
            history: byId('guess-who-turn-history'),
        };
    }

    /** @param {HTMLElement} element @param {string} [text] @param {string} [tone] */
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

    /** @param {any} error @param {string} fallback */
    errorMessage(error, fallback) {
        const messages = {
            seat_required: 'Only a seated player can do that.',
            game_not_found: 'That Guess Who game was not found.',
            game_not_active: 'This game is not active.',
            not_your_turn: 'It is not your turn.',
            state_conflict: 'The board changed before your action arrived. The latest board is now shown.',
            character_eliminated: 'That character is already flipped down.',
            question_already_asked: 'You already asked that question.',
            seat_unavailable: 'The invited seat is no longer available.',
            rejoin_game_mismatch: 'That rejoin link belongs to another game.',
        };
        const rule = typeof error?.details?.rule === 'string' ? error.details.rule : '';
        const code = error instanceof GuessWhoApiError ? error.code : '';
        if (code === 'illegal_move' && rule !== '') return messages[rule] || `That action is not legal (${rule}).`;
        return messages[code] || (typeof error?.message === 'string' && error.message.trim() !== '' ? error.message : fallback);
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

    player(color) {
        return (Array.isArray(this.game?.players) ? this.game.players : []).find((player) => player?.color === color) || null;
    }

    playerName(color) {
        const name = String(this.player(color)?.display_name || '').trim();
        return name || titleCase(color);
    }

    viewerColor() {
        return ['red', 'blue'].includes(this.game?.viewer?.seat_color) ? this.game.viewer.seat_color : '';
    }

    ownsSeat() {
        return this.game?.viewer?.owns_seat === true;
    }

    availability() {
        return guessWhoActionAvailability(this.game, { submitting: this.submitting, loading: this.loading });
    }

    character(id) {
        return (Array.isArray(this.game?.characters) ? this.game.characters : []).find((character) => character?.id === id) || null;
    }

    question(id) {
        return (Array.isArray(this.game?.questions) ? this.game.questions : []).find((question) => question?.id === id) || null;
    }

    mergeGame(incoming) {
        return mergeGuessWhoGame(this.game, incoming);
    }

    applyGame(incoming, { announce = true } = {}) {
        if (!incoming || typeof incoming !== 'object') return false;
        const version = Number(incoming.state_version);
        if (!Number.isInteger(version) || version < this.stateVersion) return false;
        const previous = this.game;
        const changed = previous === null || version > this.stateVersion;
        this.game = this.mergeGame(incoming);
        this.stateVersion = version;
        if (this.game?.invite_link?.url) this.storageSet(`${INVITE_PREFIX}${this.gameId}`, this.absoluteUrl(this.game.invite_link.url));
        if (this.game?.rejoin_link) this.persistRejoin(this.game.rejoin_link);
        if (!changed) {
            this.renderStatusAndPlayers();
            return false;
        }
        this.renderGame();
        if (announce && previous) this.announceChange(previous);
        return true;
    }

    announceChange(previous) {
        const announcements = [];
        const oldPly = Number(previous?.current_ply) || 0;
        const newPly = Number(this.game?.current_ply) || 0;
        if (newPly > oldPly) {
            const last = Array.isArray(this.game?.turns) ? this.game.turns.at(-1) : null;
            if (last?.type === 'question') {
                announcements.push(`${titleCase(last.color)} asked “${this.question(last.question_id)?.label || 'a question'}” The answer was ${last.answer ? 'yes' : 'no'}.`);
            } else if (last?.type === 'guess') {
                announcements.push(`${titleCase(last.color)} guessed ${this.character(last.character_id)?.name || 'a character'} and was ${last.answer ? 'correct' : 'wrong'}.`);
            }
        }
        const gainedTurn = previous?.viewer?.controls_current_turn !== true
            && this.game?.status === 'active'
            && this.game?.viewer?.owns_seat === true
            && this.game?.viewer?.controls_current_turn === true;
        if (gainedTurn) {
            announcements.push('It is your turn.');
            this.notifyTurn();
        }
        if (previous?.status !== 'finished' && this.game?.status === 'finished') announcements.push(this.resultText());
        if (announcements.length > 0) this.message(this.elements.boardMessage, announcements.join(' '), 'success');
    }

    renderStatusAndPlayers() {
        const status = this.game?.status || 'waiting';
        const side = this.game?.side_to_move || 'red';
        this.root.setAttribute('data-phase', status);
        this.elements.summary.textContent = status === 'waiting'
            ? 'Waiting for the second player to claim the invite.'
            : status === 'finished' ? this.resultText() : `${this.playerName(side)} is choosing a question or guess.`;
        this.elements.turnStatus.textContent = status === 'active' ? `${titleCase(side)} turn` : titleCase(status);
        this.elements.turnStatus.dataset.tone = this.availability().canAct ? 'success' : 'neutral';
        this.elements.gameStatus.textContent = titleCase(status);
        this.elements.seatStatus.textContent = this.ownsSeat() ? `Playing ${titleCase(this.viewerColor())}` : 'Spectating';
        this.elements.redPlayer.textContent = this.player('red')?.claimed ? this.playerName('red') : 'Open seat';
        this.elements.bluePlayer.textContent = this.player('blue')?.claimed ? this.playerName('blue') : 'Open seat';
        this.elements.viewerPlayer.textContent = this.ownsSeat() ? this.playerName(this.viewerColor()) : 'Spectator';
    }

    renderGame() {
        this.renderStatusAndPlayers();
        this.renderBoard();
        this.renderQuestions();
        this.renderHistory();
        this.renderSecrets();
        this.renderLinks();
        this.renderActions();
        this.renderResult();
    }

    renderBoard() {
        const viewer = this.viewerColor();
        if (viewer !== '') this.displayedSeat = viewer;
        const spectator = !this.ownsSeat();
        this.elements.spectatorControls.hidden = !spectator;
        this.elements.viewRedButton.setAttribute('aria-pressed', this.displayedSeat === 'red' ? 'true' : 'false');
        this.elements.viewBlueButton.setAttribute('aria-pressed', this.displayedSeat === 'blue' ? 'true' : 'false');
        const remaining = this.game?.remaining?.[this.displayedSeat];
        this.board.setState({
            characters: this.game?.characters,
            remaining: Array.isArray(remaining) ? remaining : [],
            displayedSeat: this.displayedSeat,
            canSelect: this.ownsSeat() && this.availability().canAct,
            busy: this.submitting || (this.loading && !this.game),
        });
    }

    handleSelection(character) {
        this.selectedCharacter = character;
        this.elements.guessConfirm.hidden = true;
        this.renderActions();
    }

    renderActions() {
        const available = this.availability();
        const owns = available.ownsSeat;
        this.elements.guessControls.hidden = !owns;
        this.elements.guessButton.disabled = !available.canAct || !this.selectedCharacter;
        this.elements.confirmGuessButton.disabled = !available.canAct || !this.selectedCharacter;
        this.elements.cancelGuessButton.disabled = this.submitting;
        this.elements.resignButton.hidden = !owns || this.game?.status !== 'active';
        this.elements.resignButton.disabled = !available.canResign;
        this.elements.questionGroups.querySelectorAll('button[data-question-id]').forEach((button) => {
            const asked = button.dataset.asked === 'true';
            button.disabled = !available.canAct || asked;
        });
    }

    renderQuestions() {
        const questions = Array.isArray(this.game?.questions) ? this.game.questions : [];
        const owns = this.ownsSeat();
        this.elements.questionsSection.hidden = !owns || questions.length === 0;
        const asked = new Set((Array.isArray(this.game?.turns) ? this.game.turns : [])
            .filter((turn) => turn?.color === this.viewerColor() && turn?.type === 'question')
            .map((turn) => turn.question_id));
        const categories = new Map();
        questions.forEach((question) => {
            const category = String(question?.category || 'other');
            if (!categories.has(category)) categories.set(category, []);
            categories.get(category).push(question);
        });
        const activeElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const activeQuestionId = activeElement && this.elements.questionGroups.contains(activeElement) ? activeElement.dataset.questionId || '' : '';
        const fragment = document.createDocumentFragment();
        categories.forEach((items, category) => {
            const section = document.createElement('section');
            section.className = 'guess-who-question-group';
            const heading = document.createElement('h3');
            heading.textContent = titleCase(category);
            const list = document.createElement('div');
            list.className = 'guess-who-question-list';
            items.forEach((question) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'guess-who-button guess-who-button-small guess-who-question-button';
                button.dataset.questionId = String(question.id || '');
                button.dataset.asked = asked.has(question.id) ? 'true' : 'false';
                button.textContent = String(question.label || 'Ask question');
                button.addEventListener('click', () => this.askQuestion(String(question.id || '')));
                list.append(button);
            });
            section.append(heading, list);
            fragment.append(section);
        });
        this.elements.questionGroups.replaceChildren(fragment);
        if (activeQuestionId !== '') {
            const buttons = /** @type {HTMLButtonElement[]} */ ([...this.elements.questionGroups.querySelectorAll('button[data-question-id]')]);
            const restored = buttons.find((button) => button.dataset.questionId === activeQuestionId);
            restored?.focus({ preventScroll: true });
        }
    }

    renderHistory() {
        const turns = Array.isArray(this.game?.turns) ? this.game.turns : [];
        if (turns.length === 0) {
            const item = document.createElement('li');
            item.textContent = 'No turns yet.';
            this.elements.history.replaceChildren(item);
            return;
        }
        const fragment = document.createDocumentFragment();
        turns.forEach((turn) => {
            const item = document.createElement('li');
            const actor = document.createElement('strong');
            actor.textContent = `${titleCase(turn.color)}: `;
            const detail = document.createTextNode(turn.type === 'question'
                ? `${this.question(turn.question_id)?.label || 'Question'} — ${turn.answer ? 'Yes' : 'No'}`
                : `Guessed ${this.character(turn.character_id)?.name || 'a character'} — ${turn.answer ? 'Correct' : 'Wrong'}`);
            item.append(actor, detail);
            fragment.append(item);
        });
        this.elements.history.replaceChildren(fragment);
        this.elements.history.scrollTop = this.elements.history.scrollHeight;
    }

    secretCard(color, id) {
        const character = this.character(id);
        if (!character) return null;
        const figure = document.createElement('figure');
        figure.className = 'guess-who-secret-card';
        figure.append(new CharacterPortrait(character).createElement(document));
        const caption = document.createElement('figcaption');
        caption.textContent = `${titleCase(color)} secret: ${character.name}`;
        figure.append(caption);
        return figure;
    }

    renderSecrets() {
        const ownColor = this.viewerColor();
        const ownId = ownColor ? this.game?.secrets?.[ownColor] : null;
        this.elements.secretSection.hidden = !ownId || this.game?.status === 'finished';
        this.elements.ownSecret.replaceChildren();
        if (ownId) {
            const card = this.secretCard(ownColor, ownId);
            if (card) this.elements.ownSecret.append(card);
        }
        this.elements.revealedSecrets.replaceChildren();
        if (this.game?.status === 'finished') {
            ['red', 'blue'].forEach((color) => {
                const card = this.secretCard(color, this.game?.secrets?.[color]);
                if (card) this.elements.revealedSecrets.append(card);
            });
        }
    }

    resultText() {
        const winner = this.game?.winner_color;
        const reasons = {
            correct_guess: 'the final guess was correct',
            wrong_guess: 'the opponent made a wrong guess',
            resignation: 'the opponent resigned',
        };
        const reason = reasons[this.game?.termination] || 'the game ended';
        return winner === 'red' || winner === 'blue'
            ? `${this.playerName(winner)} (${titleCase(winner)}) won because ${reason}.`
            : `The game finished because ${reason}.`;
    }

    renderResult() {
        const finished = this.game?.status === 'finished';
        this.elements.resultSection.hidden = !finished;
        this.elements.resultText.textContent = finished ? this.resultText() : '';
    }

    renderLinks() {
        const owns = this.ownsSeat();
        const waiting = owns && this.game?.status === 'waiting';
        this.elements.inviteSection.hidden = !waiting;
        this.elements.linksSection.hidden = !owns;
        if (waiting) {
            this.elements.inviteUrl.value = this.storageGet(`${INVITE_PREFIX}${this.gameId}`);
            this.elements.copyInviteButton.disabled = this.elements.inviteUrl.value === '' || this.submitting;
            this.elements.newInviteButton.disabled = this.submitting;
        }
        if (owns) {
            this.elements.rejoinUrl.value = this.storageGet(`${REJOIN_PREFIX}${this.gameId}`);
            this.elements.copyRejoinButton.disabled = this.elements.rejoinUrl.value === '' || this.submitting;
            this.elements.createSpectatorButton.disabled = this.submitting;
            this.elements.copySpectatorButton.disabled = this.elements.spectatorUrl.value === '' || this.submitting;
        }
    }

    async restoreSeatFromUrl() {
        const token = this.readRejoinToken();
        if (token === '') return null;
        this.message(this.elements.boardMessage, 'Restoring your Guess Who seat...', 'neutral');
        try {
            const game = await this.api.rejoin(token, this.gameId);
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
            this.elements.displayName.value = typeof profile?.display_name === 'string' ? profile.display_name : '';
        } catch { /* Profile editing does not block play. */ }
    }

    async refresh({ force = false, quiet = false } = {}) {
        if (this.loading || this.submitting || this.gameId === '') return;
        this.loading = true;
        if (!quiet) this.message(this.elements.boardMessage, 'Loading the board...', 'neutral');
        try {
            const game = await this.api.getGame(this.gameId, force || this.stateVersion < 0 ? null : this.stateVersion);
            this.applyGame(game);
            this.showError('');
            if (!quiet) this.message(this.elements.boardMessage, this.availability().canAct ? 'Your turn. Ask a question or select a standing character.' : 'Board loaded. Waiting for the next turn.', 'success');
        } catch (error) {
            this.showError(this.errorMessage(error, 'The Guess Who game could not be loaded.'));
        } finally {
            this.loading = false;
            if (this.game) this.renderStatusAndPlayers();
        }
    }

    async runAction(operation, pendingMessage, successMessage = '') {
        if (this.submitting) return;
        this.submitting = true;
        this.renderGame();
        this.message(this.elements.boardMessage, pendingMessage, 'neutral');
        try {
            const game = await operation();
            this.applyGame(game);
            this.showError('');
            if (successMessage) this.message(this.elements.boardMessage, successMessage, 'success');
        } catch (error) {
            const message = this.errorMessage(error, 'That Guess Who action failed.');
            if (error?.code === 'state_conflict') {
                try {
                    const latest = await this.api.getGame(this.gameId);
                    this.applyGame(latest, { announce: false });
                } catch { /* Keep the conflict message visible. */ }
            }
            this.showError(message);
        } finally {
            this.submitting = false;
            if (this.game) this.renderGame();
        }
    }

    askQuestion(questionId) {
        if (!this.availability().canAct || questionId === '') return;
        return this.runAction(
            () => this.api.askQuestion(this.gameId, questionId, this.stateVersion),
            'Asking the question...',
        );
    }

    beginGuess() {
        if (!this.availability().canAct || !this.selectedCharacter) return;
        this.elements.guessConfirmText.textContent = `Guess ${this.selectedCharacter.name}? A wrong guess loses the game.`;
        this.elements.guessConfirm.hidden = false;
        this.elements.confirmGuessButton.focus();
    }

    cancelGuess() {
        this.elements.guessConfirm.hidden = true;
        this.elements.guessButton.focus();
    }

    confirmGuess() {
        if (!this.availability().canAct || !this.selectedCharacter) return;
        const character = this.selectedCharacter;
        this.elements.guessConfirm.hidden = true;
        return this.runAction(
            () => this.api.guessCharacter(this.gameId, character.id, this.stateVersion),
            `Guessing ${character.name}...`,
        ).then(() => {
            this.selectedCharacter = null;
            this.board.clearSelection({ render: false });
        });
    }

    resign() {
        if (!this.availability().canResign || !window.confirm('Resign this Guess Who game?')) return;
        return this.runAction(() => this.api.resign(this.gameId), 'Resigning...');
    }

    async createLink(type) {
        await this.runAction(async () => {
            const link = await this.api.createLink(this.gameId, type);
            const url = this.absoluteUrl(link?.url);
            if (url === '') throw new Error('The server did not return a link.');
            if (type === 'play') {
                this.storageSet(`${INVITE_PREFIX}${this.gameId}`, url);
                this.elements.inviteUrl.value = url;
            } else {
                this.elements.spectatorUrl.value = url;
            }
            return this.game;
        }, `Creating ${type === 'play' ? 'invite' : 'spectator'} link...`, 'Link ready.');
    }

    async copy(value, element, successMessage) {
        if (!value) return this.message(element, 'No link is available yet.', 'error');
        try {
            await navigator.clipboard.writeText(value);
            this.message(element, successMessage, 'success');
        } catch {
            const input = [this.elements.inviteUrl, this.elements.spectatorUrl, this.elements.rejoinUrl].find((candidate) => candidate.value === value);
            input?.focus();
            input?.select();
            this.message(element, 'Copy failed. The link is selected for manual copying.', 'error');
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
            return this.message(this.elements.profileMessage, 'Turn notifications disabled.', 'neutral');
        }
        if (!('Notification' in window)) {
            this.elements.notificationToggle.checked = false;
            return this.message(this.elements.profileMessage, 'This browser does not support notifications.', 'error');
        }
        const permission = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
        this.notificationsEnabled = permission === 'granted';
        this.elements.notificationToggle.checked = this.notificationsEnabled;
        this.storageSet(NOTIFICATION_KEY, this.notificationsEnabled ? 'true' : 'false');
        this.message(this.elements.profileMessage, this.notificationsEnabled ? 'Turn notifications enabled.' : 'Notification permission was not granted.', this.notificationsEnabled ? 'success' : 'error');
    }

    notifyTurn() {
        if (!this.notificationsEnabled || !('Notification' in window) || Notification.permission !== 'granted') return;
        if (document.hidden) new Notification('Your Guess Who turn', { body: `It is your turn as ${titleCase(this.viewerColor())}.` });
    }

    selectDisplayedSeat(color) {
        if (this.ownsSeat() || !['red', 'blue'].includes(color)) return;
        this.displayedSeat = color;
        this.renderBoard();
    }

    startPolling() {
        window.clearInterval(this.pollTimer);
        this.pollTimer = window.setInterval(() => this.refresh({ quiet: true }), POLL_MS);
    }

    bind() {
        this.elements.viewRedButton.addEventListener('click', () => this.selectDisplayedSeat('red'));
        this.elements.viewBlueButton.addEventListener('click', () => this.selectDisplayedSeat('blue'));
        this.elements.guessButton.addEventListener('click', () => this.beginGuess());
        this.elements.confirmGuessButton.addEventListener('click', () => this.confirmGuess());
        this.elements.cancelGuessButton.addEventListener('click', () => this.cancelGuess());
        this.elements.resignButton.addEventListener('click', () => this.resign());
        this.elements.newInviteButton.addEventListener('click', () => this.createLink('play'));
        this.elements.copyInviteButton.addEventListener('click', () => this.copy(this.elements.inviteUrl.value, this.elements.inviteMessage, 'Invite copied.'));
        this.elements.createSpectatorButton.addEventListener('click', () => this.createLink('spectate'));
        this.elements.copySpectatorButton.addEventListener('click', () => this.copy(this.elements.spectatorUrl.value, this.elements.linksMessage, 'Spectator link copied.'));
        this.elements.copyRejoinButton.addEventListener('click', () => this.copy(this.elements.rejoinUrl.value, this.elements.linksMessage, 'Rejoin link copied.'));
        this.elements.profileForm.addEventListener('submit', (event) => this.saveProfile(event));
        this.elements.notificationToggle.addEventListener('change', () => this.toggleNotifications());
        document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refresh({ quiet: true }); });
        window.addEventListener('beforeunload', () => window.clearInterval(this.pollTimer));
    }

    async init() {
        this.bind();
        this.restoreNotifications();
        this.gameId = this.readGameId();
        if (this.gameId === '') {
            this.showError('Open a Guess Who game with a valid game id.');
            return;
        }
        const [rejoinResult] = await Promise.all([this.restoreSeatFromUrl(), this.loadProfile()]);
        await this.refresh({ force: true, quiet: rejoinResult !== null });
        if (rejoinResult?.error) this.showError(rejoinResult.text);
        else if (rejoinResult) this.message(this.elements.boardMessage, rejoinResult.text, rejoinResult.tone);
        this.startPolling();
    }
}

const root = typeof document === 'undefined' ? null : document.querySelector('[data-guess-who-game]');
if (root) new GuessWhoGameController(root).init();
