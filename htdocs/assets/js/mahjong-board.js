import { MahjongTileArt } from './mahjong-tiles.js';

const SEATS = Object.freeze(['east', 'south', 'west', 'north']);
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
const list = (value) => Array.isArray(value) ? value : [];
const sameIds = (left, right) => [...left].map(Number).sort((a, b) => a - b).join(',') === [...right].map(Number).sort((a, b) => a - b).join(',');

/** Pure roving-focus navigation for a horizontal hand. */
export const nextMahjongHandFocus = (length, current, key) => {
    if (length < 1) return -1;
    if (key === 'Home') return 0;
    if (key === 'End') return length - 1;
    if (key === 'ArrowLeft' || key === 'ArrowUp') return (current - 1 + length) % length;
    if (key === 'ArrowRight' || key === 'ArrowDown') return (current + 1) % length;
    return current;
};

export class MahjongBoardView {
    /** @param {HTMLElement} element @param {{onSelectionChange?: (tileIds:number[]) => void, onMessage?: (message:string, tone:string) => void}} [options] */
    constructor(element, { onSelectionChange, onMessage } = {}) {
        this.element = element;
        this.document = element.ownerDocument || document;
        this.art = new MahjongTileArt();
        this.onSelectionChange = typeof onSelectionChange === 'function' ? onSelectionChange : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.game = null; this.selected = new Set(); this.focusIndex = 0; this.busy = false;
        this.element.addEventListener('click', (event) => this.handleClick(event));
        this.element.addEventListener('keydown', (event) => this.handleKeydown(event));
    }

    setBusy(value) { this.busy = value === true; this.element.setAttribute('aria-busy', this.busy ? 'true' : 'false'); }
    selectedTileIds() { return [...this.selected]; }
    clearSelection({ render = true } = {}) { this.selected.clear(); this.onSelectionChange([]); if (render && this.game) this.render(); }
    setGame(game) {
        this.game = game;
        const handIds = new Set(list(game?.table?.hand).map((tile) => Number(tile?.id)));
        this.selected.forEach((id) => { if (!handIds.has(id)) this.selected.delete(id); });
        this.render();
    }

    tileButton(tile, index) {
        const button = this.document.createElement('button');
        const id = Number(tile?.id); const selected = this.selected.has(id);
        button.type = 'button'; button.className = 'mahjong-hand-tile'; button.dataset.tileId = String(id);
        button.dataset.handIndex = String(index); button.tabIndex = index === this.focusIndex ? 0 : -1;
        button.setAttribute('aria-pressed', selected ? 'true' : 'false');
        button.setAttribute('aria-label', `${tile?.code || 'Mahjong tile'}${selected ? ', selected' : ''}`);
        if (selected) button.classList.add('is-selected');
        button.append(this.art.createElement(this.document, tile));
        return button;
    }

    tileSpan(tile, { faceDown = false, label = '' } = {}) {
        const span = this.document.createElement('span'); span.className = 'mahjong-table-tile';
        if (faceDown) span.classList.add('is-face-down');
        span.append(this.art.createElement(this.document, tile, { faceDown, label })); return span;
    }

    renderMeld(meld, seat) {
        const group = this.document.createElement('div'); group.className = 'mahjong-meld';
        group.setAttribute('aria-label', `${titleCase(seat)} ${titleCase(meld?.type)}${meld?.concealed ? ', concealed' : ''}`);
        list(meld?.tiles).forEach((tile) => group.append(this.tileSpan(tile, { faceDown: tile === null, label: tile === null ? `Concealed ${titleCase(seat)} tile` : '' })));
        return group;
    }

    renderSeat(seatView) {
        const section = this.document.createElement('section'); section.className = 'mahjong-seat'; section.dataset.seat = seatView.seat;
        if (seatView.seat === this.game?.table?.current_seat) section.classList.add('is-current');
        if (seatView.awaiting_claim === true) section.classList.add('is-awaiting');
        const heading = this.document.createElement('h3');
        const player = list(this.game?.players).find((item) => item?.seat === seatView.seat);
        heading.textContent = `${titleCase(seatView.seat)} — ${player?.claimed ? player.display_name || titleCase(seatView.seat) : 'Open seat'}`;
        const count = this.document.createElement('p'); count.className = 'mahjong-hand-count'; count.textContent = `${Number(seatView.hand_count) || 0} concealed tiles${seatView.awaiting_claim ? ' · awaiting claim' : ''}`;
        const melds = this.document.createElement('div'); melds.className = 'mahjong-melds'; melds.setAttribute('aria-label', `${titleCase(seatView.seat)} melds`);
        list(seatView.melds).forEach((meld) => melds.append(this.renderMeld(meld, seatView.seat)));
        const discards = this.document.createElement('div'); discards.className = 'mahjong-discards'; discards.setAttribute('aria-label', `${titleCase(seatView.seat)} discards`);
        list(seatView.discards).forEach((tile) => {
            const item = this.tileSpan(tile);
            if (this.game?.table?.last_discard?.seat === seatView.seat && Number(this.game.table.last_discard.tile?.id) === Number(tile?.id)) item.classList.add('is-target');
            discards.append(item);
        });
        section.append(heading, count, melds, discards); return section;
    }

    render() {
        const table = this.game?.table;
        if (!table) { const empty = this.document.createElement('p'); empty.textContent = 'The table will appear when the game starts.'; this.element.replaceChildren(empty); return; }
        const active = this.document.activeElement instanceof HTMLElement ? this.document.activeElement : null;
        const focused = active?.dataset.handIndex;
        if (focused !== undefined) this.focusIndex = Number(focused) || 0;
        const layout = this.document.createElement('div'); layout.className = 'mahjong-table';
        SEATS.forEach((seat) => {
            const seatView = list(table.seats).find((item) => item?.seat === seat) || { seat, hand_count: 0, melds: [], discards: [], awaiting_claim: false };
            layout.append(this.renderSeat(seatView));
        });
        const center = this.document.createElement('div'); center.className = 'mahjong-table-center';
        const wall = this.document.createElement('strong'); wall.textContent = `${Number(table.wall_remaining) || 0} tiles in wall`;
        const turn = this.document.createElement('span'); turn.textContent = table.phase === 'claim' ? 'Claim window' : `${titleCase(table.current_seat)} to play`;
        center.append(wall, turn); layout.append(center);
        const hand = this.document.createElement('div'); hand.className = 'mahjong-hand'; hand.setAttribute('role', 'group'); hand.setAttribute('aria-label', 'Your concealed hand');
        const tiles = list(table.hand); this.focusIndex = Math.min(Math.max(0, this.focusIndex), Math.max(0, tiles.length - 1));
        tiles.forEach((tile, index) => hand.append(this.tileButton(tile, index)));
        const handSection = this.document.createElement('section'); handSection.className = 'mahjong-hand-section';
        const heading = this.document.createElement('h3'); heading.textContent = 'Your hand'; handSection.append(heading, hand);
        this.element.replaceChildren(layout, handSection);
        if (focused !== undefined) this.handButton(this.focusIndex)?.focus({ preventScroll: true });
    }

    /** @returns {HTMLButtonElement[]} */
    handButtons() { return /** @type {HTMLButtonElement[]} */ ([...this.element.querySelectorAll('button[data-hand-index]')]); }
    /** @returns {HTMLButtonElement|null} */
    handButton(index) { return this.handButtons()[index] || null; }
    /** @returns {HTMLButtonElement|null} */
    eventButton(event) {
        const origin = event.target instanceof Element ? event.target : null;
        const button = origin?.closest?.('button[data-hand-index]') || null;
        return button && this.element.contains(button) ? /** @type {HTMLButtonElement} */ (button) : null;
    }
    toggle(button) {
        if (this.busy) return;
        const id = Number(button.dataset.tileId); if (!Number.isInteger(id)) return;
        if (this.selected.has(id)) this.selected.delete(id); else this.selected.add(id);
        this.onSelectionChange(this.selectedTileIds()); this.render();
        this.onMessage(this.selected.has(id) ? 'Tile selected.' : 'Tile selection cleared.', 'neutral');
    }
    handleClick(event) { const button = this.eventButton(event); if (button) this.toggle(button); }
    handleKeydown(event) {
        const button = this.eventButton(event); if (!button) return;
        const current = Number(button.dataset.handIndex) || 0;
        if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
            event.preventDefault(); this.focusIndex = nextMahjongHandFocus(this.handButtons().length, current, event.key); this.handButton(this.focusIndex)?.focus(); return;
        }
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); this.toggle(button); return; }
        if (event.key === 'Escape') { event.preventDefault(); this.clearSelection(); this.onMessage('Tile selection cleared.', 'neutral'); }
    }

    matchesSelection(action) { return sameIds(list(action?.tile_ids), this.selectedTileIds()); }
}
