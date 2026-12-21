import { CharacterPortrait } from './guess-who-portraits.js';

const KEY_DELTAS = Object.freeze({ ArrowLeft: -1, ArrowRight: 1 });

export class GuessWhoBoardView {
    /**
     * @param {HTMLElement} element
     * @param {{onSelect?: (character: any|null) => void, onMessage?: (message: string, tone: string) => void}} [callbacks]
     */
    constructor(element, { onSelect, onMessage } = {}) {
        this.element = element;
        this.onSelect = typeof onSelect === 'function' ? onSelect : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.characters = [];
        this.remaining = new Set();
        this.displayedSeat = 'red';
        this.selectedId = '';
        this.focusId = '';
        this.canSelect = false;
        this.busy = false;
        this.element.addEventListener('click', (event) => this.handleClick(event));
        this.element.addEventListener('keydown', (event) => this.handleKeydown(event));
    }

    /** @param {{characters?: any[], remaining?: string[], displayedSeat?: string, canSelect?: boolean, busy?: boolean}} state */
    setState(state) {
        this.characters = Array.isArray(state.characters) ? state.characters : [];
        this.remaining = new Set(Array.isArray(state.remaining) ? state.remaining.map(String) : []);
        this.displayedSeat = state.displayedSeat === 'blue' ? 'blue' : 'red';
        this.canSelect = state.canSelect === true;
        this.busy = state.busy === true;
        if (this.selectedId !== '' && (!this.remaining.has(this.selectedId) || !this.canSelect)) {
            this.selectedId = '';
            this.onSelect(null);
        }
        this.render();
    }

    selectedCharacter() {
        return this.characters.find((character) => character?.id === this.selectedId) || null;
    }

    clearSelection({ render = true } = {}) {
        this.selectedId = '';
        this.onSelect(null);
        if (render) this.render();
    }

    /** @param {any} character @param {boolean} standing */
    accessibleName(character, standing) {
        const state = standing ? 'standing and available' : 'flipped down and unavailable';
        return `${String(character?.name || 'Unknown character')}, ${state}, on the ${this.displayedSeat} board`;
    }

    render() {
        const activeElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const activeId = activeElement && this.element.contains(activeElement) ? activeElement.dataset.characterId || '' : '';
        const fragment = document.createDocumentFragment();

        this.characters.forEach((character, index) => {
            const id = String(character?.id || '');
            const standing = this.remaining.has(id);
            const selected = id !== '' && id === this.selectedId;
            const tile = document.createElement('button');
            tile.type = 'button';
            tile.className = 'guess-who-tile';
            tile.dataset.characterId = id;
            tile.dataset.standing = standing ? 'true' : 'false';
            tile.dataset.selected = selected ? 'true' : 'false';
            tile.setAttribute('aria-label', this.accessibleName(character, standing));
            tile.setAttribute('aria-pressed', selected ? 'true' : 'false');
            if (!standing || !this.canSelect || this.busy) tile.setAttribute('aria-disabled', 'true');
            const rovingId = activeId || this.focusId || String(this.characters[0]?.id || '');
            tile.tabIndex = id === rovingId || (rovingId === '' && index === 0) ? 0 : -1;

            const face = document.createElement('span');
            face.className = 'guess-who-tile-face';
            if (standing) {
                face.append(new CharacterPortrait(character).createElement(document));
            } else {
                const back = document.createElement('span');
                back.className = 'guess-who-tile-back';
                back.setAttribute('aria-hidden', 'true');
                back.textContent = '×';
                face.append(back);
            }
            const name = document.createElement('span');
            name.className = 'guess-who-tile-name';
            name.textContent = String(character?.name || 'Unknown');
            const state = document.createElement('span');
            state.className = 'guess-who-tile-state';
            state.textContent = standing ? 'Standing' : 'Flipped down';
            tile.append(face, name, state);
            fragment.append(tile);
        });

        this.element.dataset.seat = this.displayedSeat;
        this.element.setAttribute('aria-busy', this.busy ? 'true' : 'false');
        this.element.replaceChildren(fragment);
        if (activeId !== '') {
            const restored = this.tile(activeId);
            if (restored) restored.focus({ preventScroll: true });
        }
    }

    /** @param {string} id */
    tile(id) {
        const tiles = /** @type {NodeListOf<HTMLButtonElement>} */ (this.element.querySelectorAll('button[data-character-id]'));
        return [...tiles].find((tile) => tile.dataset.characterId === id) || null;
    }

    /** @param {string} id */
    activate(id) {
        const character = this.characters.find((candidate) => candidate?.id === id) || null;
        if (!character || !this.remaining.has(id)) {
            this.onMessage('That character is flipped down and cannot be guessed.', 'error');
            return;
        }
        if (!this.canSelect || this.busy) {
            this.onMessage('You can select a character only on your turn.', 'error');
            return;
        }
        this.selectedId = this.selectedId === id ? '' : id;
        this.onSelect(this.selectedCharacter());
        this.onMessage(this.selectedId === '' ? 'Character selection cleared.' : `${character.name} selected. Press Guess to continue.`, 'neutral');
        this.render();
    }

    /** @param {MouseEvent} event */
    handleClick(event) {
        const target = event.target instanceof Element ? event.target.closest('button[data-character-id]') : null;
        if (!(target instanceof HTMLButtonElement) || !this.element.contains(target)) return;
        this.focusId = target.dataset.characterId || '';
        this.activate(this.focusId);
    }

    columns() {
        const template = getComputedStyle(this.element).gridTemplateColumns;
        const count = template === 'none' ? 0 : template.split(' ').filter(Boolean).length;
        return Math.max(1, count || 6);
    }

    /** @param {KeyboardEvent} event */
    handleKeydown(event) {
        const target = event.target instanceof Element ? event.target.closest('button[data-character-id]') : null;
        if (!(target instanceof HTMLButtonElement)) return;
        const tiles = /** @type {HTMLButtonElement[]} */ ([...this.element.querySelectorAll('button[data-character-id]')]);
        let index = tiles.indexOf(target);
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.activate(target.dataset.characterId || '');
            return;
        }
        const columns = this.columns();
        if (event.key === 'Home') index = 0;
        else if (event.key === 'End') index = tiles.length - 1;
        else if (event.key === 'ArrowUp') index -= columns;
        else if (event.key === 'ArrowDown') index += columns;
        else if (KEY_DELTAS[event.key] !== undefined) {
            const delta = KEY_DELTAS[event.key];
            if ((delta < 0 && index % columns === 0) || (delta > 0 && index % columns === columns - 1)) return;
            index += delta;
        } else return;
        if (index < 0 || index >= tiles.length) return;
        event.preventDefault();
        const next = /** @type {HTMLButtonElement} */ (tiles[index]);
        this.focusId = next.dataset.characterId || '';
        tiles.forEach((tile) => { tile.tabIndex = tile === next ? 0 : -1; });
        next.focus({ preventScroll: true });
    }
}
