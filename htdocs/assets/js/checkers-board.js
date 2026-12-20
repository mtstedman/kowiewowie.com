import { createCheckersPiece } from './checkers-pieces.js';

const FILES = 'abcdefgh';
const SIZE = 8;
const KEY_MOVES = Object.freeze({
    ArrowUp: [-1, 0],
    ArrowDown: [1, 0],
    ArrowLeft: [0, -1],
    ArrowRight: [0, 1],
});

export const coordsToSquare = (file, rank) => `${FILES[file]}${rank + 1}`;

export const squareToCoords = (square) => {
    const match = /^([a-h])([1-8])$/.exec(String(square || ''));
    return match ? { file: FILES.indexOf(match[1]), rank: Number(match[2]) - 1 } : null;
};

const paths = (legalMoves) => (Array.isArray(legalMoves) ? legalMoves : [])
    .map((move) => ({ move, path: Array.isArray(move?.path) ? move.path.map(String) : [] }))
    .filter(({ path }) => path.length >= 2);

const hasPrefix = (candidate, prefix) => prefix.every((square, index) => candidate[index] === square);

/** Pure selection state used by click, keyboard, and the static multi-jump regression. */
export const advanceCheckersPath = (legalMoves, currentPath, square) => {
    const all = paths(legalMoves);
    const selected = Array.isArray(currentPath) ? currentPath.map(String) : [];
    const value = String(square || '');
    const starts = all.filter(({ path }) => path[0] === value);

    if (selected.length === 0) {
        if (starts.length === 0) {
            return { status: 'invalid', path: [], targets: [], move: null };
        }
        return {
            status: 'selecting',
            path: [value],
            targets: [...new Set(starts.map(({ path }) => path[1]))],
            move: null,
        };
    }

    const continued = all.filter(({ path }) => hasPrefix(path, selected) && path[selected.length] === value);
    if (continued.length === 0) {
        if (value === selected[0]) {
            return { status: 'cancelled', path: [], targets: [], move: null };
        }
        if (starts.length > 0) {
            return {
                status: 'selecting',
                path: [value],
                targets: [...new Set(starts.map(({ path }) => path[1]))],
                move: null,
            };
        }
        return {
            status: 'invalid',
            path: selected,
            targets: [...new Set(all.filter(({ path }) => hasPrefix(path, selected)).map(({ path }) => path[selected.length]).filter(Boolean))],
            move: null,
        };
    }

    const nextPath = [...selected, value];
    const exact = continued.find(({ path }) => path.length === nextPath.length);
    const longer = continued.some(({ path }) => path.length > nextPath.length);
    if (exact && !longer) {
        return { status: 'complete', path: nextPath, targets: [], move: exact.move };
    }

    return {
        status: 'selecting',
        path: nextPath,
        targets: [...new Set(continued.map(({ path }) => path[nextPath.length]).filter(Boolean))],
        move: null,
    };
};

export class CheckersBoardView {
    /**
     * @param {HTMLElement} element
     * @param {{onMove?: (path: string[], move: any) => void, onMessage?: (message: string, tone: string) => void}} [options]
     */
    constructor(element, { onMove, onMessage } = {}) {
        this.element = element;
        this.onMove = typeof onMove === 'function' ? onMove : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.game = null;
        this.selection = [];
        this.focusSquare = '';
        this.busy = false;
        this.element.addEventListener('click', (event) => this.handleClick(event));
        this.element.addEventListener('keydown', (event) => this.handleKeydown(event));
    }

    get orientation() {
        return this.game?.viewer?.seat_color === 'red' ? 'red' : 'black';
    }

    get legalMoves() {
        return this.game?.viewer?.controls_current_turn === true && Array.isArray(this.game?.legal_moves)
            ? this.game.legal_moves
            : [];
    }

    get movableSquares() {
        return new Set(paths(this.legalMoves).map(({ path }) => path[0]));
    }

    get targets() {
        if (this.selection.length === 0) {
            return new Set();
        }
        return new Set(paths(this.legalMoves)
            .filter(({ path }) => hasPrefix(path, this.selection))
            .map(({ path }) => path[this.selection.length])
            .filter(Boolean));
    }

    setBusy(busy) {
        this.busy = busy === true;
        this.element.setAttribute('aria-busy', this.busy ? 'true' : 'false');
    }

    clearSelection({ render = true } = {}) {
        this.selection = [];
        if (render && this.game) {
            this.render();
        }
    }

    setGame(game) {
        this.game = game;
        const selectionValid = this.selection.length > 0
            && paths(this.legalMoves).some(({ path }) => hasPrefix(path, this.selection));
        if (!selectionValid) {
            this.selection = [];
        }
        this.render();
    }

    displaySquares() {
        const result = [];
        const red = this.orientation === 'red';
        for (let row = 0; row < SIZE; row += 1) {
            for (let col = 0; col < SIZE; col += 1) {
                const rank = red ? row : SIZE - 1 - row;
                const file = red ? SIZE - 1 - col : col;
                result.push(coordsToSquare(file, rank));
            }
        }
        return result;
    }

    describeSquare(square, piece, flags) {
        const parts = [square, piece ? `${piece.color} ${piece.king ? 'king' : 'man'}` : 'empty'];
        if (flags.movable) parts.push(flags.capture ? 'mandatory capture available' : 'movable');
        if (flags.selected) parts.push('selected');
        if (flags.target) parts.push('available landing square');
        if (flags.last) parts.push('part of the last move');
        return parts.join(', ');
    }

    render() {
        const activeElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const active = activeElement && this.element.contains(activeElement) ? activeElement.dataset.square || '' : '';
        const pieces = new Map((Array.isArray(this.game?.board?.pieces) ? this.game.board.pieces : []).map((piece) => [piece.square, piece]));
        const movable = this.movableSquares;
        const targets = this.targets;
        const captureRequired = this.legalMoves.some((move) => Array.isArray(move?.captures) && move.captures.length > 0);
        const last = new Set([
            ...(Array.isArray(this.game?.last_move?.path) ? this.game.last_move.path : []),
            ...(Array.isArray(this.game?.last_move?.captures) ? this.game.last_move.captures : []),
        ]);
        const squares = this.displaySquares();
        const fragment = document.createDocumentFragment();

        /** @type {HTMLDivElement|null} */
        let rowElement = null;
        squares.forEach((square, index) => {
            if (index % SIZE === 0) {
                rowElement = document.createElement('div');
                rowElement.className = 'checkers-board-row';
                rowElement.setAttribute('role', 'row');
                fragment.append(rowElement);
            }
            const coords = squareToCoords(square);
            const piece = pieces.get(square) || null;
            const flags = {
                movable: movable.has(square),
                selected: this.selection.includes(square),
                target: targets.has(square),
                last: last.has(square),
                capture: captureRequired && movable.has(square),
            };
            const cell = document.createElement('button');
            cell.type = 'button';
            cell.className = 'checkers-square';
            cell.dataset.square = square;
            cell.dataset.dark = coords && (coords.file + coords.rank) % 2 === 0 ? 'true' : 'false';
            cell.setAttribute('role', 'gridcell');
            cell.setAttribute('aria-label', this.describeSquare(square, piece, flags));
            cell.tabIndex = square === (active || this.focusSquare || squares[0]) ? 0 : -1;
            if (flags.movable) cell.classList.add('is-movable');
            if (flags.capture) cell.classList.add('is-mandatory');
            if (flags.selected) cell.classList.add('is-selected');
            if (flags.target) cell.classList.add('is-target');
            if (flags.last) cell.classList.add('is-last-move');
            if (piece) cell.append(createCheckersPiece(piece).createElement(document));
            rowElement?.append(cell);
        });

        this.element.replaceChildren(fragment);
        const focus = active || this.focusSquare;
        if (focus) {
            const cell = this.cell(focus);
            if (cell && active) cell.focus({ preventScroll: true });
        }
    }

    /** @param {string} square @returns {HTMLButtonElement|null} */
    cell(square) {
        const cells = /** @type {NodeListOf<HTMLButtonElement>} */ (this.element.querySelectorAll('button[data-square]'));
        return [...cells].find((cell) => cell.dataset.square === square) || null;
    }

    activate(square) {
        if (this.busy || this.game?.viewer?.controls_current_turn !== true) {
            this.onMessage('Only the player whose turn it is can select a piece.', 'error');
            return;
        }
        const next = advanceCheckersPath(this.legalMoves, this.selection, square);
        if (next.status === 'invalid') {
            this.onMessage(this.selection.length ? 'Choose a highlighted landing square, or press Escape to cancel.' : 'Choose a highlighted movable piece.', 'error');
            return;
        }
        this.selection = next.path;
        if (next.status === 'cancelled') {
            this.onMessage('Selection cancelled.', 'neutral');
            this.render();
            return;
        }
        if (next.status === 'complete') {
            const completePath = [...next.path];
            this.selection = [];
            this.render();
            this.onMove(completePath, next.move);
            return;
        }
        this.onMessage(next.path.length === 1 ? 'Piece selected. Choose a highlighted landing square.' : 'Jump selected. Choose the next highlighted landing square.', 'neutral');
        this.render();
    }

    /** @param {MouseEvent} event */
    handleClick(event) {
        const target = event.target instanceof Element ? event.target : null;
        const cell = target?.closest('button[data-square]');
        if (cell instanceof HTMLButtonElement && this.element.contains(cell)) {
            this.focusSquare = cell.dataset.square || '';
            this.activate(this.focusSquare);
        }
    }

    /** @param {KeyboardEvent} event */
    handleKeydown(event) {
        const target = event.target instanceof Element ? event.target : null;
        const cell = target?.closest('button[data-square]');
        if (!(cell instanceof HTMLButtonElement)) return;
        const square = cell.dataset.square || '';
        if (event.key === 'Escape') {
            event.preventDefault();
            this.clearSelection();
            this.onMessage('Selection cancelled.', 'neutral');
            return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.activate(square);
            return;
        }
        const displayed = this.displaySquares();
        let index = displayed.indexOf(square);
        if (event.key === 'Home') index = Math.floor(index / SIZE) * SIZE;
        else if (event.key === 'End') index = Math.floor(index / SIZE) * SIZE + SIZE - 1;
        else if (KEY_MOVES[event.key]) {
            const [rowDelta, colDelta] = KEY_MOVES[event.key];
            const row = Math.floor(index / SIZE) + rowDelta;
            const col = (index % SIZE) + colDelta;
            if (row < 0 || row >= SIZE || col < 0 || col >= SIZE) return;
            index = row * SIZE + col;
        } else return;
        event.preventDefault();
        this.focusSquare = displayed[index];
        const cells = /** @type {NodeListOf<HTMLButtonElement>} */ (this.element.querySelectorAll('button[data-square]'));
        cells.forEach((item) => { item.tabIndex = item.dataset.square === this.focusSquare ? 0 : -1; });
        this.cell(this.focusSquare)?.focus({ preventScroll: true });
    }
}
