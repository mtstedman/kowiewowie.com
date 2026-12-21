const STORAGE_PREFIX = 'wowie.clue.notebook.';
const VALID_MARKS = new Set(['', 'possible', 'excluded', 'confirmed']);

const safeStorage = () => {
    try { return typeof window !== 'undefined' ? window.localStorage : globalThis.localStorage; } catch { return null; }
};

export class ClueNotebook {
    /** @param {HTMLElement|null} element @param {{storage?: Storage|null}} [options] */
    constructor(element, { storage = safeStorage() } = {}) {
        this.element = element;
        this.storage = storage;
        this.gameId = '';
        this.viewerKey = 'spectator';
        this.definition = null;
        this.notes = {};
        if (this.element) this.element.addEventListener('change', (event) => this.handleChange(event));
        if (this.element) this.element.addEventListener('click', (event) => this.handleClick(event));
    }

    key() {
        return `${STORAGE_PREFIX}${encodeURIComponent(this.gameId)}.${encodeURIComponent(this.viewerKey)}`;
    }

    /** @param {string} gameId @param {number|string|null} viewer */
    setContext(gameId, viewer) {
        const nextGame = String(gameId || '');
        const nextViewer = viewer === null || viewer === '' ? 'spectator' : `seat-${String(viewer)}`;
        if (nextGame === this.gameId && nextViewer === this.viewerKey) return false;
        this.gameId = nextGame;
        this.viewerKey = nextViewer;
        this.notes = this.load();
        this.render();
        return true;
    }

    /** @param {any} definition */
    setDefinition(definition) {
        this.definition = definition && typeof definition === 'object' ? definition : null;
        this.render();
    }

    load() {
        if (!this.storage || this.gameId === '') return {};
        try {
            const value = JSON.parse(this.storage.getItem(this.key()) || '{}');
            if (!value || typeof value !== 'object' || Array.isArray(value)) return {};
            const result = {};
            Object.entries(value).forEach(([card, mark]) => {
                if (typeof mark === 'string' && VALID_MARKS.has(mark)) result[card] = mark;
            });
            return result;
        } catch { return {}; }
    }

    save() {
        if (!this.storage || this.gameId === '') return;
        try { this.storage.setItem(this.key(), JSON.stringify(this.notes)); } catch { /* Notebook storage is optional. */ }
    }

    /** @param {string} cardId @param {string} mark */
    update(cardId, mark) {
        if (cardId === '' || !VALID_MARKS.has(mark)) return;
        if (mark === '') delete this.notes[cardId];
        else this.notes[cardId] = mark;
        this.save();
    }

    snapshot() { return { ...this.notes }; }

    reset() {
        this.notes = {};
        if (this.storage && this.gameId !== '') {
            try { this.storage.removeItem(this.key()); } catch { /* Notebook storage is optional. */ }
        }
        this.render();
    }

    cards() {
        if (!this.definition) return [];
        return [
            ['Suspects', Array.isArray(this.definition.suspects) ? this.definition.suspects : []],
            ['Weapons', Array.isArray(this.definition.weapons) ? this.definition.weapons : []],
            ['Rooms', Array.isArray(this.definition.rooms) ? this.definition.rooms : []],
        ];
    }

    render() {
        if (!this.element) return;
        const fragment = document.createDocumentFragment();
        this.cards().forEach(([headingText, cards]) => {
            const section = document.createElement('section');
            section.className = 'clue-notebook-group';
            const heading = document.createElement('h3');
            heading.textContent = String(headingText);
            const list = document.createElement('div');
            list.className = 'clue-notebook-list';
            cards.forEach((card) => {
                const label = document.createElement('label');
                label.className = 'clue-notebook-row';
                const name = document.createElement('span');
                name.textContent = String(card?.label || card?.id || 'Card');
                const select = document.createElement('select');
                select.dataset.cardId = String(card?.id || '');
                select.setAttribute('aria-label', `Notebook mark for ${name.textContent}`);
                [['', 'Unknown'], ['possible', 'Possible'], ['excluded', 'Ruled out'], ['confirmed', 'Confirmed']].forEach(([value, text]) => {
                    const option = document.createElement('option');
                    option.value = value;
                    option.textContent = text;
                    select.append(option);
                });
                select.value = this.notes[select.dataset.cardId] || '';
                label.append(name, select);
                list.append(label);
            });
            section.append(heading, list);
            fragment.append(section);
        });
        const reset = document.createElement('button');
        reset.type = 'button';
        reset.className = 'clue-button';
        reset.dataset.notebookReset = 'true';
        reset.textContent = 'Reset notebook';
        fragment.append(reset);
        this.element.replaceChildren(fragment);
    }

    /** @param {Event} event */
    handleChange(event) {
        const target = event.target instanceof HTMLSelectElement ? event.target : null;
        if (!target || !this.element?.contains(target) || !target.dataset.cardId) return;
        this.update(target.dataset.cardId, target.value);
    }

    /** @param {Event} event */
    handleClick(event) {
        const target = event.target instanceof Element ? event.target.closest('[data-notebook-reset]') : null;
        if (!target || !this.element?.contains(target)) return;
        if (typeof window === 'undefined' || window.confirm('Reset every annotation in this local notebook?')) this.reset();
    }
}
