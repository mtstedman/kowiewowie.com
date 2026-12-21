const parseSquare = (value) => {
    const match = /^r(\d+)c(\d+)$/.exec(String(value || ''));
    return match ? { row: Number(match[1]), column: Number(match[2]) } : null;
};

export class ClueBoardView {
    /** @param {HTMLElement} element @param {{onSelect?: (destination: string) => void, onMessage?: (message: string, tone: string) => void}} [callbacks] */
    constructor(element, { onSelect, onMessage } = {}) {
        this.element = element;
        this.onSelect = typeof onSelect === 'function' ? onSelect : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.definition = null;
        this.tokens = {};
        this.weapons = {};
        this.destinations = [];
        this.selected = '';
        this.busy = false;
        this.element.addEventListener('click', (event) => this.handleClick(event));
        this.element.addEventListener('keydown', (event) => this.handleKeydown(event));
    }

    /** @param {any} definition */
    setDefinition(definition) {
        this.definition = definition && typeof definition === 'object' ? definition : null;
        this.render();
    }

    /** @param {{tokens?: Record<string,string>, weapons?: Record<string,string>, destinations?: string[], busy?: boolean}} state */
    setState(state) {
        this.tokens = state.tokens && typeof state.tokens === 'object' ? state.tokens : {};
        this.weapons = state.weapons && typeof state.weapons === 'object' ? state.weapons : {};
        this.destinations = Array.isArray(state.destinations) ? state.destinations.map(String) : [];
        this.busy = state.busy === true;
        if (!this.destinations.includes(this.selected)) this.selected = '';
        this.render();
    }

    room(id) { return (Array.isArray(this.definition?.rooms) ? this.definition.rooms : []).find((room) => room?.id === id) || null; }
    suspect(id) { return (Array.isArray(this.definition?.suspects) ? this.definition.suspects : []).find((suspect) => suspect?.id === id) || null; }
    weapon(id) { return (Array.isArray(this.definition?.weapons) ? this.definition.weapons : []).find((weapon) => weapon?.id === id) || null; }
    labelLocation(id) { return this.room(id)?.label || String(id || '').replace(/^r(\d+)c(\d+)$/, 'row $1, column $2'); }

    occupants(location) {
        const occupants = [];
        Object.entries(this.tokens).forEach(([suspect, current]) => {
            if (current === location) occupants.push(this.suspect(suspect)?.label || suspect);
        });
        Object.entries(this.weapons).forEach(([weapon, current]) => {
            if (current === location) occupants.push(this.weapon(weapon)?.label || weapon);
        });
        return occupants;
    }

    roomCell(number) {
        const result = new Map();
        const counts = new Map();
        const grid = Array.isArray(this.definition?.grid) ? this.definition.grid : [];
        const rooms = Array.isArray(this.definition?.rooms) ? this.definition.rooms : [];
        const byCode = new Map(rooms.map((room) => [room.code, room.id]));
        grid.forEach((row, rowIndex) => [...String(row)].forEach((code, column) => {
            const room = byCode.get(code);
            if (!room) return;
            const count = (counts.get(room) || 0) + 1;
            counts.set(room, count);
            if (count === number) result.set(room, `r${rowIndex}c${column}`);
        }));
        return result;
    }

    firstRoomCells() { return this.roomCell(1); }
    roomPieceCells() { return this.roomCell(2); }

    render() {
        const activeElement = typeof HTMLElement !== 'undefined' && document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const focusedDestination = activeElement && this.element.contains(activeElement) ? activeElement.dataset.destination || '' : '';
        if (!this.definition) {
            this.element.textContent = 'Loading mansion definition...';
            return;
        }
        const rows = Number(this.definition.rows) || 0;
        const columns = Number(this.definition.columns) || 0;
        const gridRows = Array.isArray(this.definition.grid) ? this.definition.grid : [];
        const rooms = Array.isArray(this.definition.rooms) ? this.definition.rooms : [];
        const roomByCode = new Map(rooms.map((room) => [String(room.code), room]));
        const doorBySquare = new Map((Array.isArray(this.definition.doors) ? this.definition.doors : []).map((door) => [String(door.square), door]));
        const firstCells = this.firstRoomCells();
        const pieceCells = this.roomPieceCells();
        const board = document.createElement('div');
        board.className = 'clue-board-grid';
        board.style.setProperty('--clue-columns', String(columns));
        board.setAttribute('aria-rowcount', String(rows));
        board.setAttribute('aria-colcount', String(columns));
        const fragment = document.createDocumentFragment();

        for (let row = 0; row < rows; row += 1) {
            const codes = [...String(gridRows[row] || '').padEnd(columns, '#')];
            for (let column = 0; column < columns; column += 1) {
                const square = `r${row}c${column}`;
                const room = roomByCode.get(codes[column]);
                const location = room?.id || square;
                const isRoomAnchor = !room || firstCells.get(room.id) === square;
                const legal = this.destinations.includes(location) && isRoomAnchor;
                const cell = document.createElement(legal ? 'button' : 'div');
                if (cell instanceof HTMLButtonElement) {
                    cell.type = 'button';
                    cell.disabled = this.busy;
                }
                cell.className = 'clue-board-cell';
                cell.dataset.square = square;
                cell.dataset.kind = room ? 'room' : codes[column] === '#' ? 'blocked' : 'hall';
                if (room) cell.dataset.room = String(room.id);
                if (legal) {
                    cell.dataset.destination = location;
                    cell.dataset.selected = this.selected === location ? 'true' : 'false';
                }
                const door = doorBySquare.get(square);
                if (door) cell.dataset.door = String(door.side || 'door');
                const occupants = this.occupants(location);
                const locationLabel = room?.label || `Hall ${row + 1}, ${column + 1}`;
                cell.setAttribute('aria-label', `${locationLabel}${door ? `, door to ${this.room(door.room)?.label || door.room}` : ''}${occupants.length ? `, containing ${occupants.join(', ')}` : ''}${legal ? ', legal destination' : ''}`);
                if (room && firstCells.get(room.id) === square) {
                    const label = document.createElement('span');
                    label.className = 'clue-room-label';
                    const code = document.createElement('span');
                    code.className = 'clue-room-code';
                    code.textContent = String(room.code || '?');
                    const name = document.createElement('span');
                    name.className = 'clue-room-name';
                    name.textContent = String(room.label || room.id);
                    label.append(code, name);
                    cell.append(label);
                }
                const isPieceAnchor = !room || pieceCells.get(room.id) === square || (!pieceCells.has(room.id) && isRoomAnchor);
                if (occupants.length > 0 && isPieceAnchor) {
                    const pieces = document.createElement('span');
                    pieces.className = 'clue-board-pieces';
                    pieces.textContent = occupants.map((name) => String(name).slice(0, 1)).join('');
                    pieces.setAttribute('aria-hidden', 'true');
                    cell.append(pieces);
                }
                fragment.append(cell);
            }
        }
        board.append(fragment);

        const key = document.createElement('div');
        key.className = 'clue-room-key';
        rooms.forEach((room) => {
            const item = document.createElement('div');
            item.className = 'clue-room-key-item';
            const name = document.createElement('strong');
            name.textContent = `${String(room.code || '?')} — ${String(room.label || room.id)}`;
            const contents = document.createElement('span');
            const occupants = this.occupants(String(room.id));
            const passage = room.passage ? ` Passage to ${this.room(room.passage)?.label || room.passage}.` : '';
            contents.textContent = `${occupants.length ? occupants.join(', ') : 'Empty.'}${passage}`;
            item.append(name, contents);
            key.append(item);
        });
        this.element.setAttribute('aria-busy', this.busy ? 'true' : 'false');
        this.element.replaceChildren(board, key);
        if (focusedDestination && typeof this.element.querySelectorAll === 'function') {
            const buttons = /** @type {HTMLButtonElement[]} */ ([...this.element.querySelectorAll('button[data-destination]')]);
            buttons.find((button) => button.dataset.destination === focusedDestination)?.focus({ preventScroll: true });
        }
    }

    /** @param {string} destination @param {{render?: boolean}} [options] */
    setSelected(destination, { render = true } = {}) {
        const next = this.destinations.includes(destination) ? destination : '';
        if (next === this.selected) return;
        this.selected = next;
        if (render) this.render();
    }

    /** @param {string} destination */
    select(destination) {
        if (this.busy || !this.destinations.includes(destination)) return;
        this.setSelected(destination, { render: false });
        this.onSelect(destination);
        this.onMessage(`${this.labelLocation(destination)} selected. Use the Move button to confirm.`, 'neutral');
        this.render();
    }

    /** @param {Event} event */
    handleClick(event) {
        const target = event.target instanceof Element ? event.target.closest('button[data-destination]') : null;
        if (!(target instanceof HTMLButtonElement) || !this.element.contains(target)) return;
        this.select(target.dataset.destination || '');
    }

    /** @param {KeyboardEvent} event */
    handleKeydown(event) {
        const target = event.target instanceof Element ? event.target.closest('button[data-destination]') : null;
        if (!(target instanceof HTMLButtonElement)) return;
        if (event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault();
        this.select(target.dataset.destination || '');
    }
}

export { parseSquare };
