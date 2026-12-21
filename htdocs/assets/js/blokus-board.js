const SIZE = 20;
const FILES = 'ABCDEFGHIJKLMNOPQRST';
const KEY_MOVES = Object.freeze({ ArrowUp: [0, -1], ArrowDown: [0, 1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] });

const normalizedRotation = (rotation) => ((Number(rotation) % 4) + 4) % 4;

/** Reflect x first, rotate clockwise, then normalize to the origin. */
export const transformPieceCells = (cells, rotation = 0, reflected = false) => {
    let transformed = (Array.isArray(cells) ? cells : []).map(([x, y]) => [Number(x), Number(y)]);
    if (transformed.length === 0) return [];
    if (reflected) transformed = transformed.map(([x, y]) => [-x, y]);
    for (let turn = 0; turn < normalizedRotation(rotation); turn += 1) {
        transformed = transformed.map(([x, y]) => [-y, x]);
    }
    const minX = Math.min(...transformed.map(([x]) => x));
    const minY = Math.min(...transformed.map(([, y]) => y));
    return transformed.map(([x, y]) => [x - minX, y - minY]).sort(([ax, ay], [bx, by]) => ay - by || ax - bx);
};

export const buildPlacementPayload = (selection, expectedVersion) => ({
    piece_id: String(selection.pieceId),
    rotation: normalizedRotation(selection.rotation),
    reflected: selection.reflected === true,
    x: Number(selection.x),
    y: Number(selection.y),
    expected_version: Number(expectedVersion),
});

export const placementControlsEnabled = (game, submitting = false) => {
    const color = game?.viewer?.color;
    return !submitting && game?.status === 'active' && game?.viewer?.spectator !== true
        && typeof color === 'string' && game?.state?.current_color === color;
};

export class BlokusBoardView {
    /**
     * @param {HTMLElement} boardElement
     * @param {HTMLElement} pieceElement
     * @param {{onSelectionChange?: (selection: any, fits: boolean) => void, onMessage?: (text: string, tone: string) => void}} [options]
     */
    constructor(boardElement, pieceElement, { onSelectionChange, onMessage } = {}) {
        this.element = boardElement;
        this.pieceElement = pieceElement;
        this.onSelectionChange = typeof onSelectionChange === 'function' ? onSelectionChange : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.game = null;
        this.selection = null;
        this.focus = { x: 0, y: 0 };
        this.interactive = false;
        this.busy = false;
        this.pieceRenderKey = '';
        this.element.addEventListener('click', (event) => this.handleBoardClick(event));
        this.element.addEventListener('keydown', (event) => this.handleBoardKeydown(event));
        this.pieceElement.addEventListener('click', (event) => this.handlePieceClick(event));
    }

    catalog() { return Array.isArray(this.game?.piece_catalog) ? this.game.piece_catalog : []; }
    viewerColor() { return typeof this.game?.viewer?.color === 'string' ? this.game.viewer.color : ''; }
    remaining() { const color = this.viewerColor(); return color && Array.isArray(this.game?.state?.remaining?.[color]) ? this.game.state.remaining[color] : []; }
    piece(pieceId) { return this.catalog().find((piece) => piece?.id === pieceId) || null; }

    setGame(game) {
        this.game = game;
        if (this.selection && !this.remaining().includes(this.selection.pieceId)) this.selection = null;
        this.render();
    }

    setInteractive(interactive) {
        const next = interactive === true;
        if (next === this.interactive) return;
        this.interactive = next;
        this.renderPieces();
    }
    setBusy(busy) {
        const next = busy === true;
        if (next === this.busy) return;
        this.busy = next;
        this.element.setAttribute('aria-busy', this.busy ? 'true' : 'false');
        this.renderPieces();
    }
    setScale(pixels) { this.element.style.setProperty('--blokus-cell-size', `${Math.max(24, Math.min(44, Number(pixels) || 28))}px`); }

    selectPiece(pieceId) {
        if (!this.interactive || this.busy || !this.remaining().includes(pieceId)) return;
        const previous = this.selection;
        this.selection = { pieceId, rotation: previous?.pieceId === pieceId ? previous.rotation : 0, reflected: previous?.pieceId === pieceId ? previous.reflected : false, x: this.focus.x, y: this.focus.y };
        this.render();
        this.announceSelection();
    }

    rotate() { if (this.selection && this.interactive && !this.busy) { this.selection.rotation = normalizedRotation(this.selection.rotation + 1); this.render(); this.announceSelection(); } }
    reflect() { if (this.selection && this.interactive && !this.busy) { this.selection.reflected = !this.selection.reflected; this.render(); this.announceSelection(); } }
    clearSelection() { this.selection = null; this.render(); this.onMessage('Preview cleared.', 'neutral'); }
    getPlacement() { return this.selection ? { ...this.selection } : null; }

    transformedSelection() {
        const piece = this.selection ? this.piece(this.selection.pieceId) : null;
        if (!piece || !this.selection) return [];
        return transformPieceCells(piece.cells, this.selection.rotation, this.selection.reflected)
            .map(([x, y]) => [x + this.selection.x, y + this.selection.y]);
    }

    previewFits() { return this.transformedSelection().every(([x, y]) => x >= 0 && x < SIZE && y >= 0 && y < SIZE); }

    positionAt(x, y) {
        this.focus = { x, y };
        if (!this.selection || !this.interactive || this.busy) return;
        this.selection.x = x;
        this.selection.y = y;
        this.renderBoard();
        this.announceSelection();
    }

    moveSelection(dx, dy) {
        const x = Math.max(0, Math.min(SIZE - 1, this.focus.x + dx));
        const y = Math.max(0, Math.min(SIZE - 1, this.focus.y + dy));
        this.positionAt(x, y);
        this.focusCell(x, y, true);
    }

    announceSelection() {
        if (!this.selection) { this.onSelectionChange(null, false); return; }
        const fits = this.previewFits();
        this.onSelectionChange({ ...this.selection }, fits);
        this.onMessage(`${this.selection.pieceId} preview anchored at ${FILES[this.selection.x]}${this.selection.y + 1}, rotation ${this.selection.rotation * 90} degrees${this.selection.reflected ? ', reflected' : ''}.${fits ? ' Confirm to ask the server to place it.' : ' Move it fully onto the board.'}`, fits ? 'neutral' : 'error');
    }

    handlePieceClick(event) {
        const button = event.target instanceof Element ? event.target.closest('[data-piece-id]') : null;
        if (button instanceof HTMLElement) this.selectPiece(button.dataset.pieceId || '');
    }

    handleBoardClick(event) {
        const cell = event.target instanceof Element ? event.target.closest('[data-x][data-y]') : null;
        if (!(cell instanceof HTMLElement)) return;
        this.positionAt(Number(cell.dataset.x), Number(cell.dataset.y));
    }

    handleBoardKeydown(event) {
        if (event.ctrlKey || event.metaKey || event.altKey) return;
        if (Object.prototype.hasOwnProperty.call(KEY_MOVES, event.key)) {
            event.preventDefault();
            const [dx, dy] = KEY_MOVES[event.key];
            this.moveSelection(dx, dy);
            return;
        }
        if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            this.positionAt(event.key === 'Home' ? 0 : SIZE - 1, this.focus.y);
            this.focusCell(this.focus.x, this.focus.y, true);
            return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            const target = event.target instanceof HTMLElement ? event.target : null;
            if (target) this.positionAt(Number(target.dataset.x), Number(target.dataset.y));
        } else if (event.key.toLowerCase() === 'r') {
            event.preventDefault(); this.rotate();
        } else if (event.key.toLowerCase() === 'f') {
            event.preventDefault(); this.reflect();
        } else if (event.key === 'Escape') {
            event.preventDefault(); this.clearSelection();
        }
    }

    /** @param {number} x @param {number} y @returns {HTMLElement|null} */
    cell(x, y) { return /** @type {HTMLElement|null} */ (this.element.querySelector(`[data-x="${x}"][data-y="${y}"]`)); }

    focusCell(x, y, reveal = false) {
        const cell = this.cell(x, y);
        if (!cell) return;
        if (reveal) cell.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        cell.focus({ preventScroll: true });
    }

    render() { this.renderPieces(); this.renderBoard(); this.announceSelection(); }

    renderPieces() {
        const remaining = this.remaining();
        const renderKey = JSON.stringify([remaining, this.catalog(), this.selection?.pieceId || '', this.interactive, this.busy, Boolean(this.game?.state), this.viewerColor()]);
        if (renderKey === this.pieceRenderKey) return;
        this.pieceRenderKey = renderKey;
        const active = document.activeElement instanceof HTMLElement && this.pieceElement.contains(document.activeElement) ? document.activeElement.dataset.pieceId || '' : '';
        const fragment = document.createDocumentFragment();
        if (remaining.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'blokus-state';
            empty.textContent = !this.game?.state && this.viewerColor()
                ? 'Your pieces appear when all four seats are filled.'
                : (this.viewerColor() ? 'No pieces remain.' : 'Spectators do not have a piece supply.');
            fragment.append(empty);
        }
        remaining.forEach((pieceId) => {
            const piece = this.piece(pieceId);
            if (!piece) return;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'blokus-piece-choice';
            button.dataset.pieceId = pieceId;
            button.setAttribute('role', 'option');
            button.setAttribute('aria-selected', this.selection?.pieceId === pieceId ? 'true' : 'false');
            button.setAttribute('aria-label', `Select piece ${pieceId}, ${piece.cells.length} squares`);
            button.disabled = !this.interactive || this.busy;
            const shape = document.createElement('span');
            shape.className = 'blokus-piece-shape';
            const cells = transformPieceCells(piece.cells);
            const width = Math.max(...cells.map(([x]) => x), 0) + 1;
            const height = Math.max(...cells.map(([, y]) => y), 0) + 1;
            shape.style.setProperty('--piece-width', String(width));
            shape.style.setProperty('--piece-height', String(height));
            cells.forEach(([x, y]) => {
                const block = document.createElement('span');
                block.style.gridColumn = String(x + 1);
                block.style.gridRow = String(y + 1);
                shape.append(block);
            });
            const label = document.createElement('span');
            label.textContent = pieceId;
            button.append(shape, label);
            fragment.append(button);
        });
        this.pieceElement.replaceChildren(fragment);
        if (active) {
            const choices = [...this.pieceElement.querySelectorAll('[data-piece-id]')];
            const target = choices.find((choice) => choice instanceof HTMLElement && choice.dataset.pieceId === active)
                || choices.find((choice) => choice instanceof HTMLButtonElement && !choice.disabled);
            if (target instanceof HTMLElement) target.focus({ preventScroll: true });
        }
    }

    renderBoard() {
        const board = Array.isArray(this.game?.state?.board) ? this.game.state.board : [];
        const preview = new Set(this.transformedSelection().map(([x, y]) => `${x},${y}`));
        const previewFits = this.previewFits();
        const active = document.activeElement instanceof HTMLElement && this.element.contains(document.activeElement) ? document.activeElement : null;
        const fragment = document.createDocumentFragment();
        for (let y = 0; y < SIZE; y += 1) {
            const row = document.createElement('div');
            row.className = 'blokus-board-row';
            row.setAttribute('role', 'row');
            for (let x = 0; x < SIZE; x += 1) {
                const color = typeof board?.[y]?.[x] === 'string' ? board[y][x] : '';
                const cell = document.createElement('button');
                cell.type = 'button';
                cell.className = 'blokus-cell';
                cell.dataset.x = String(x); cell.dataset.y = String(y);
                cell.dataset.color = color;
                cell.setAttribute('role', 'gridcell');
                cell.setAttribute('aria-label', `${FILES[x]}${y + 1}, ${color || 'empty'}${preview.has(`${x},${y}`) ? ', placement preview' : ''}`);
                cell.tabIndex = x === this.focus.x && y === this.focus.y ? 0 : -1;
                if (preview.has(`${x},${y}`)) cell.classList.add(previewFits ? 'is-preview' : 'is-preview-invalid');
                if (y === 0) { const label = document.createElement('span'); label.className = 'blokus-column-label'; label.textContent = FILES[x]; cell.append(label); }
                if (x === 0) { const label = document.createElement('span'); label.className = 'blokus-row-label'; label.textContent = String(y + 1); cell.append(label); }
                row.append(cell);
            }
            fragment.append(row);
        }
        this.element.replaceChildren(fragment);
        if (active) this.cell(this.focus.x, this.focus.y)?.focus({ preventScroll: true });
    }
}
