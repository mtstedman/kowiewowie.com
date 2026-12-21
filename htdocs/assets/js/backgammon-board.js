const POINTS_PER_ROW = 12;
const CHECKERS_SHOWN = 5;

const locationKey = (value) => String(value);
const sameLocation = (left, right) => locationKey(left) === locationKey(right);
const titleCase = (value) => String(value || '').replace(/\b\w/g, (letter) => letter.toUpperCase());

/** Return a point number in the moving player's notation. */
export const displayPoint = (point, color) => color === 'black' ? 25 - Number(point) : Number(point);

export const pointRows = (color) => color === 'black'
    ? { top: Array.from({ length: 12 }, (_, index) => 12 - index), bottom: Array.from({ length: 12 }, (_, index) => 13 + index) }
    : { top: Array.from({ length: 12 }, (_, index) => 13 + index), bottom: Array.from({ length: 12 }, (_, index) => 12 - index) };

const rowLayout = (points, row, color) => {
    const owner = row === 'top'
        ? (color === 'black' ? 'white' : 'black')
        : (color === 'black' ? 'black' : 'white');
    const point = (value) => ({ key: `point-${value}`, kind: 'point', location: value, point: value, row, color: null });
    return [
        ...points.slice(0, 6).map(point),
        { key: `bar-${owner}`, kind: 'bar', location: 'bar', point: null, row, color: owner },
        ...points.slice(6).map(point),
        { key: `off-${owner}`, kind: 'off', location: 'off', point: null, row, color: owner },
    ];
};

/** Visual and keyboard layout. Spectators use White's orientation. */
export const boardLayout = (color = '') => {
    const orientation = color === 'black' ? 'black' : 'white';
    const rows = pointRows(orientation);
    return [rowLayout(rows.top, 'top', orientation), rowLayout(rows.bottom, 'bottom', orientation)];
};

/** Pure keyboard navigation shared by the rendered board and tests. */
export const nextBoardFocus = (layout, currentKey, key) => {
    const rows = Array.isArray(layout) ? layout : [];
    let row = rows.findIndex((items) => items.some((item) => item.key === currentKey));
    if (row < 0) row = 0;
    let column = Math.max(0, (rows[row] || []).findIndex((item) => item.key === currentKey));
    const last = Math.max(0, (rows[row] || []).length - 1);
    if (key === 'Home') column = 0;
    else if (key === 'End') column = last;
    else if (key === 'ArrowLeft') column = Math.max(0, column - 1);
    else if (key === 'ArrowRight') column = Math.min(last, column + 1);
    else if (key === 'ArrowUp') row = Math.max(0, row - 1);
    else if (key === 'ArrowDown') row = Math.min(rows.length - 1, row + 1);
    else return currentKey;
    column = Math.min(column, Math.max(0, (rows[row] || []).length - 1));
    return rows[row]?.[column]?.key || currentKey;
};

const steps = (legalSteps) => (Array.isArray(legalSteps) ? legalSteps : [])
    .filter((step) => step && ['number', 'string'].includes(typeof step.from) && ['number', 'string'].includes(typeof step.to) && Number.isInteger(Number(step.die)));

/** Select only server-declared legal steps. Duplicate from/to choices use the smaller die. */
export const advanceBackgammonSelection = (legalSteps, selectedFrom, location) => {
    const all = steps(legalSteps);
    const value = locationKey(location);
    const starts = all.filter((step) => sameLocation(step.from, value));
    if (selectedFrom === null || selectedFrom === undefined || selectedFrom === '') {
        return starts.length === 0
            ? { status: 'invalid', from: null, targets: [], step: null }
            : { status: 'selecting', from: starts[0].from, targets: [...new Set(starts.map((step) => locationKey(step.to)))], step: null };
    }

    if (sameLocation(selectedFrom, value)) return { status: 'cancelled', from: null, targets: [], step: null };
    const matching = all
        .filter((step) => sameLocation(step.from, selectedFrom) && sameLocation(step.to, value))
        .sort((left, right) => Number(left.die) - Number(right.die));
    if (matching.length > 0) return { status: 'complete', from: null, targets: [], step: matching[0] };
    if (starts.length > 0) {
        return { status: 'selecting', from: starts[0].from, targets: [...new Set(starts.map((step) => locationKey(step.to)))], step: null };
    }
    return {
        status: 'invalid',
        from: selectedFrom,
        targets: [...new Set(all.filter((step) => sameLocation(step.from, selectedFrom)).map((step) => locationKey(step.to)))],
        step: null,
    };
};

export class BackgammonBoardView {
    /**
     * @param {HTMLElement} element
     * @param {{diceElement?: HTMLElement|null, rollTextElement?: HTMLElement|null, onMove?: (step: any) => void, onMessage?: (message: string, tone: string) => void}} [options]
     */
    constructor(element, { diceElement = null, rollTextElement = null, onMove, onMessage } = {}) {
        this.element = element;
        this.diceElement = diceElement;
        this.rollTextElement = rollTextElement;
        this.onMove = typeof onMove === 'function' ? onMove : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.game = null;
        this.selectedFrom = null;
        this.focusKey = '';
        this.busy = false;
        this.rolling = false;
        this.element.addEventListener('click', (event) => this.handleClick(event));
        this.element.addEventListener('keydown', (event) => this.handleKeydown(event));
    }

    get orientation() {
        return this.game?.viewer?.seat_color === 'black' ? 'black' : 'white';
    }

    get legalSteps() {
        return this.game?.viewer?.controls_current_turn === true && Array.isArray(this.game?.legal_steps)
            ? this.game.legal_steps
            : [];
    }

    get layout() { return boardLayout(this.orientation); }

    setBusy(busy) {
        this.busy = busy === true;
        this.element.setAttribute('aria-busy', this.busy ? 'true' : 'false');
    }

    setRolling(rolling) {
        this.rolling = rolling === true;
        this.renderDice();
    }

    clearSelection({ render = true } = {}) {
        this.selectedFrom = null;
        if (render && this.game) this.render();
    }

    setGame(game) {
        this.game = game;
        const stillLegal = this.selectedFrom !== null && this.legalSteps.some((step) => sameLocation(step.from, this.selectedFrom));
        if (!stillLegal) this.selectedFrom = null;
        this.render();
    }

    boardCounts() {
        const entries = Array.isArray(this.game?.board?.points) ? this.game.board.points : [];
        return new Map(entries.map((entry) => [Number(entry?.point), { color: entry?.color, count: Number(entry?.count) || 0 }]));
    }

    targetKeys() {
        if (this.selectedFrom === null) return new Set();
        return new Set(this.legalSteps.filter((step) => sameLocation(step.from, this.selectedFrom)).map((step) => locationKey(step.to)));
    }

    movableKeys() {
        return new Set(this.legalSteps.map((step) => locationKey(step.from)));
    }

    describe(model, stack, flags) {
        let label;
        if (model.kind === 'point') {
            label = `Point ${displayPoint(model.point, this.orientation)}, ${stack ? `${stack.color}, ${stack.count} checker${stack.count === 1 ? '' : 's'}` : 'empty'}`;
        } else {
            const count = Number(this.game?.board?.[model.kind]?.[model.color]) || 0;
            label = `${titleCase(model.color)} ${model.kind === 'bar' ? 'bar' : 'bear-off tray'}, ${count} checker${count === 1 ? '' : 's'}`;
        }
        if (flags.movable) label += ', selectable';
        if (flags.selected) label += ', selected';
        if (flags.target) label += ', legal destination';
        return label;
    }

    appendCheckers(control, color, count, row) {
        if (!color || count < 1) return;
        const stack = document.createElement('span');
        stack.className = 'backgammon-checker-stack';
        stack.dataset.row = row;
        for (let index = 0; index < Math.min(CHECKERS_SHOWN, count); index += 1) {
            const checker = document.createElement('span');
            checker.className = 'backgammon-checker';
            checker.dataset.color = color;
            checker.setAttribute('aria-hidden', 'true');
            stack.append(checker);
        }
        if (count > CHECKERS_SHOWN) {
            const badge = document.createElement('span');
            badge.className = 'backgammon-checker-count';
            badge.textContent = String(count);
            badge.setAttribute('aria-hidden', 'true');
            stack.append(badge);
        }
        control.append(stack);
    }

    createControl(model, pointCounts, movable, targets, activeKey) {
        const stack = model.kind === 'point' ? pointCounts.get(model.point) || null : null;
        const specialCount = model.kind === 'point' ? 0 : Number(this.game?.board?.[model.kind]?.[model.color]) || 0;
        const side = this.game?.side_to_move;
        const eligibleSpecial = model.kind === 'point' || model.color === side;
        const flags = {
            movable: eligibleSpecial && movable.has(locationKey(model.location)),
            selected: eligibleSpecial && this.selectedFrom !== null && sameLocation(model.location, this.selectedFrom),
            target: eligibleSpecial && targets.has(locationKey(model.location)),
        };
        const control = document.createElement('button');
        control.type = 'button';
        control.className = `backgammon-board-target backgammon-${model.kind}`;
        control.dataset.focusKey = model.key;
        control.dataset.location = locationKey(model.location);
        control.dataset.kind = model.kind;
        control.dataset.row = model.row;
        if (model.color) control.dataset.color = model.color;
        if (model.kind === 'point') control.dataset.tone = String(model.point % 2);
        control.setAttribute('role', 'gridcell');
        control.setAttribute('aria-label', this.describe(model, stack, flags));
        control.tabIndex = model.key === activeKey ? 0 : -1;
        if (flags.movable) control.classList.add('is-movable');
        if (flags.selected) control.classList.add('is-selected');
        if (flags.target) control.classList.add('is-target');

        const label = document.createElement('span');
        label.className = 'backgammon-point-number';
        label.textContent = model.kind === 'point' ? String(displayPoint(model.point, this.orientation)) : (model.kind === 'bar' ? 'Bar' : 'Off');
        control.append(label);
        this.appendCheckers(control, stack?.color || model.color, stack?.count || specialCount, model.row);
        return control;
    }

    render() {
        if (!this.game) return;
        const activeElement = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const active = activeElement && this.element.contains(activeElement) ? activeElement.dataset.focusKey || '' : '';
        const pointCounts = this.boardCounts();
        const movable = this.movableKeys();
        const targets = this.targetKeys();
        const layout = this.layout;
        const allKeys = layout.flat().map((item) => item.key);
        const activeKey = active || (allKeys.includes(this.focusKey) ? this.focusKey : allKeys[0]);
        const fragment = document.createDocumentFragment();
        layout.forEach((models, index) => {
            const row = document.createElement('div');
            row.className = 'backgammon-board-row';
            row.dataset.row = index === 0 ? 'top' : 'bottom';
            row.setAttribute('role', 'row');
            models.forEach((model) => row.append(this.createControl(model, pointCounts, movable, targets, activeKey)));
            fragment.append(row);
        });
        this.element.replaceChildren(fragment);
        this.focusKey = activeKey;
        if (active) this.cell(activeKey)?.focus({ preventScroll: true });
        this.renderDice();
    }

    renderDice() {
        if (!this.diceElement || !this.rollTextElement || !this.game) return;
        const current = Array.isArray(this.game?.turn?.dice) ? this.game.turn.dice.map(Number) : null;
        const previous = Array.isArray(this.game?.last_turn?.dice) ? this.game.last_turn.dice.map(Number) : null;
        const opening = this.game?.opening_roll && typeof this.game.opening_roll === 'object'
            ? [Number(this.game.opening_roll.white), Number(this.game.opening_roll.black)] : null;
        const values = current || previous || opening || [];
        const remaining = Array.isArray(this.game?.turn?.remaining) ? this.game.turn.remaining.map(Number) : [];
        const fragment = document.createDocumentFragment();
        values.slice(0, 2).forEach((value, index) => {
            const die = document.createElement('span');
            die.className = 'backgammon-die';
            die.dataset.value = String(value);
            const prior = values.slice(0, index).filter((candidate) => candidate === value).length;
            const available = current ? remaining.filter((candidate) => candidate === value).length > prior : false;
            if (current && !available) die.classList.add('is-used');
            if (this.rolling) die.classList.add('is-rolling');
            die.setAttribute('role', 'img');
            die.setAttribute('aria-label', `Die ${index + 1}: ${value}${current ? (available ? ', available' : ', used') : ''}`);
            for (let pip = 0; pip < 9; pip += 1) die.append(document.createElement('i'));
            fragment.append(die);
        });
        this.diceElement.replaceChildren(fragment);
        if (current) {
            const remainingText = remaining.length > 0 ? ` Remaining: ${remaining.join(', ')}.` : ' All dice used.';
            this.rollTextElement.textContent = `Roll: ${current[0]} and ${current[1]}.${remainingText}`;
        } else if (previous) {
            this.rollTextElement.textContent = `Last roll: ${previous[0]} and ${previous[1]}.`;
        } else if (opening) {
            this.rollTextElement.textContent = `Opening roll: White ${opening[0]}, Black ${opening[1]}.`;
        } else {
            this.rollTextElement.textContent = 'No roll yet.';
        }
    }

    /** @param {string} key @returns {HTMLButtonElement|null} */
    cell(key) {
        const cells = /** @type {NodeListOf<HTMLButtonElement>} */ (this.element.querySelectorAll('button[data-focus-key]'));
        return [...cells].find((cell) => cell.dataset.focusKey === key) || null;
    }

    model(key) { return this.layout.flat().find((item) => item.key === key) || null; }

    activate(model) {
        if (!model || this.busy || this.game?.viewer?.controls_current_turn !== true) {
            this.onMessage('Only the player whose turn it is can move checkers.', 'error');
            return;
        }
        if ((model.kind === 'bar' || model.kind === 'off') && model.color !== this.game?.side_to_move) {
            this.onMessage('Choose your own bar or bear-off tray.', 'error');
            return;
        }
        const next = advanceBackgammonSelection(this.legalSteps, this.selectedFrom, model.location);
        if (next.status === 'invalid') {
            this.onMessage(this.selectedFrom === null ? 'Choose a highlighted checker or your bar.' : 'Choose a highlighted destination, or press Escape to clear.', 'error');
            return;
        }
        this.selectedFrom = next.from;
        if (next.status === 'cancelled') {
            this.onMessage('Selection cleared.', 'neutral');
            this.render();
            return;
        }
        if (next.status === 'complete') {
            this.selectedFrom = null;
            this.render();
            this.onMove(next.step);
            return;
        }
        this.onMessage('Checker selected. Choose a highlighted destination.', 'neutral');
        this.render();
    }

    handleClick(event) {
        const target = event.target instanceof Element ? event.target.closest('button[data-focus-key]') : null;
        if (!(target instanceof HTMLButtonElement) || !this.element.contains(target)) return;
        this.focusKey = target.dataset.focusKey || '';
        this.activate(this.model(this.focusKey));
    }

    handleKeydown(event) {
        const target = event.target instanceof Element ? event.target.closest('button[data-focus-key]') : null;
        if (!(target instanceof HTMLButtonElement)) return;
        const key = target.dataset.focusKey || '';
        if (event.key === 'Escape') {
            event.preventDefault();
            this.clearSelection();
            this.onMessage('Selection cleared.', 'neutral');
            return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.activate(this.model(key));
            return;
        }
        const next = nextBoardFocus(this.layout, key, event.key);
        if (next === key && !['Home', 'End', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        this.focusKey = next;
        const cells = /** @type {NodeListOf<HTMLButtonElement>} */ (this.element.querySelectorAll('button[data-focus-key]'));
        cells.forEach((cell) => { cell.tabIndex = cell.dataset.focusKey === next ? 0 : -1; });
        this.cell(next)?.focus({ preventScroll: true });
    }
}
