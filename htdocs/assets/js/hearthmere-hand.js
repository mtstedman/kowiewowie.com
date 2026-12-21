const GOODS = Object.freeze(['birch', 'peat', 'salt', 'barley', 'copper']);
const GOOD_LABELS = Object.freeze({ birch: 'Birch', peat: 'Peat', salt: 'Salt', barley: 'Barley', copper: 'Copper' });
const TIDING_LABELS = Object.freeze({ lantern_watch: 'Lantern Watch', festival: 'Festival', trailblazers: 'Trailblazers', bounty: 'Bounty', toll: 'Toll' });

/** @param {unknown} value */
const titleCase = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
/** @param {string} tag @param {string} [className] @param {string} [text] @returns {any} */
const node = (tag, className = '', text = '') => {
    const element = document.createElement(tag); if (className) element.className = className; if (text) element.textContent = text; return element;
};
/** @param {any} view */
export const hearthmereHandActions = (view) => view?.self && view?.options && Array.isArray(view.options.actions) ? view.options.actions.map(String) : [];
/** @param {Record<string, unknown>|null|undefined} goods */
const goodsMap = (goods) => Object.fromEntries(GOODS.map((good) => [good, Math.max(0, Number(goods?.[good]) || 0)]));
const goodsText = (goods) => GOODS.map((good) => `${GOOD_LABELS[good]} ${Number(goods?.[good]) || 0}`).join(', ');

/** @param {string} label @param {string} value */
const option = (label, value) => { const item = node('option'); item.value = value; item.textContent = label; return item; };

export class HearthmereHandView {
    /** @param {HTMLElement} element @param {{onAction?: (input: Record<string, unknown>, pendingMessage?: string) => void, onMode?: (mode: string, card?: string) => void, onMessage?: (message: string, tone?: string) => void}} [callbacks] */
    constructor(element, { onAction, onMode, onMessage } = {}) {
        this.element = element;
        this.onAction = typeof onAction === 'function' ? onAction : () => {};
        this.onMode = typeof onMode === 'function' ? onMode : () => {};
        this.onMessage = typeof onMessage === 'function' ? onMessage : () => {};
        this.view = null; this.busy = false; this.draft = {};
        this.element.addEventListener('input', (event) => this.remember(event));
        this.element.addEventListener('change', (event) => this.remember(event));
    }

    /** @param {Event} event */
    remember(event) {
        const target = event.target;
        if (typeof HTMLInputElement !== 'undefined' && target instanceof HTMLInputElement && target.dataset.draftKey) this.draft[target.dataset.draftKey] = target.value;
        if (typeof HTMLSelectElement !== 'undefined' && target instanceof HTMLSelectElement && target.dataset.draftKey) this.draft[target.dataset.draftKey] = target.value;
    }

    /** @param {any} view @param {{busy?: boolean}} [state] */
    setState(view, { busy = false } = {}) { this.view = view; this.busy = busy === true; this.render(); }
    actions() { return new Set(hearthmereHandActions(this.view)); }
    allowed(type) { return this.actions().has(type) && !this.busy; }

    /** @param {string} key @param {number|string} fallback */
    draftValue(key, fallback = '') { return Object.prototype.hasOwnProperty.call(this.draft, key) ? String(this.draft[key]) : String(fallback); }

    /** @param {string} key @param {number} max */
    goodInput(key, max = null) {
        const input = node('input'); input.type = 'number'; input.min = '0'; if (Number.isFinite(max)) input.max = String(Math.max(0, max)); input.step = '1'; input.inputMode = 'numeric'; input.dataset.draftKey = key; input.value = this.draftValue(key, 0); return input;
    }

    goodsInputs(prefix, maximums) {
        const grid = node('div', 'hearthmere-goods-grid');
        GOODS.forEach((good) => {
            const label = node('label', 'hearthmere-good'); label.append(node('strong', '', GOOD_LABELS[good]));
            const maximum = maximums === null ? null : Number(maximums?.[good]) || 0; const input = this.goodInput(`${prefix}.${good}`, maximum); input.setAttribute('aria-label', `${GOOD_LABELS[good]} amount`); label.append(input); grid.append(label);
        });
        return grid;
    }

    readGoods(prefix) {
        return Object.fromEntries(GOODS.map((good) => [good, Math.max(0, Number.parseInt(this.draftValue(`${prefix}.${good}`, 0), 10) || 0)]));
    }

    actionButton(label, type, className = '') {
        const button = node('button', `hearthmere-button ${className}`.trim(), label); button.type = 'button'; button.disabled = this.busy;
        button.addEventListener('click', () => { if (this.allowed(type)) this.onAction({ type }, `${label}...`); }); return button;
    }

    form(title, action, build, submitLabel) {
        const form = node('form', 'hearthmere-hand-block'); form.append(node('h3', '', title)); build(form);
        const submit = node('button', 'hearthmere-button hearthmere-button-primary', submitLabel); submit.type = 'submit'; submit.disabled = this.busy;
        form.append(submit);
        form.addEventListener('submit', (event) => { const gate = action.startsWith('play_tiding_') ? 'play_tiding' : action; event.preventDefault(); if (this.allowed(gate)) this.submitForm(action); });
        return form;
    }

    submitForm(action) {
        if (action === 'discard') {
            const goods = this.readGoods('discard'); const total = Object.values(goods).reduce((sum, value) => sum + value, 0); const required = Number(this.view?.options?.discard_count) || 0;
            if (total !== required) { this.onMessage(`Choose exactly ${required} goods to discard.`, 'error'); return; }
            this.onAction({ type: 'discard', goods }, 'Returning goods to the bank...');
        } else if (action === 'bank_trade') {
            const give = this.draftValue('bank.give', GOODS[0]); const want = this.draftValue('bank.want', GOODS[1]);
            if (give === want) { this.onMessage('Choose two different goods for a bank trade.', 'error'); return; }
            this.onAction({ type: 'bank_trade', give, want }, 'Trading with the bank...');
        } else if (action === 'offer_trade') {
            const give = this.readGoods('offer.give'); const want = this.readGoods('offer.want');
            if (!Object.values(give).some(Boolean) || !Object.values(want).some(Boolean)) { this.onMessage('Offer at least one good and request at least one good.', 'error'); return; }
            this.onAction({ type: 'offer_trade', give, want }, 'Sending the trade offer...');
        } else if (action === 'play_tiding_bounty') {
            const goods = this.readGoods('bounty');
            if (Object.values(goods).reduce((sum, value) => sum + value, 0) !== 2) { this.onMessage('Bounty must name exactly two goods.', 'error'); return; }
            this.onAction({ type: 'play_tiding', card: 'bounty', goods }, 'Reading Bounty...');
        } else if (action === 'play_tiding_toll') {
            this.onAction({ type: 'play_tiding', card: 'toll', good: this.draftValue('toll.good', GOODS[0]) }, 'Reading Toll...');
        }
    }

    renderGoods(root) {
        const self = this.view.self; const block = node('section', 'hearthmere-hand-block'); block.append(node('h3', '', `Goods · ${Object.values(goodsMap(self.goods)).reduce((sum, value) => sum + value, 0)} total`));
        const grid = node('div', 'hearthmere-goods-grid'); GOODS.forEach((good) => { const item = node('div', 'hearthmere-good'); item.append(node('strong', '', GOOD_LABELS[good]), node('span', '', String(self.goods?.[good] ?? 0)), node('small', '', `Bank ${this.view.bank?.[good] ?? 0} · ${self.rates?.[good] ?? 4}:1`)); grid.append(item); });
        block.append(grid, node('p', '', `Visible renown: ${this.view.players?.find?.((player) => player.seat === self.seat)?.renown ?? 0}. Total including hidden Festivals: ${self.renown_total}.`)); root.append(block);
    }

    renderDiscard(root) {
        if (!this.actions().has('discard')) return;
        const required = Number(this.view.options.discard_count) || 0;
        root.append(this.form(`Discard ${required} goods`, 'discard', (form) => form.append(node('p', '', 'Several settlers may discard at the same time.'), this.goodsInputs('discard', this.view.self.goods)), 'Confirm discard'));
    }

    renderBankTrade(root) {
        if (!this.actions().has('bank_trade')) return;
        root.append(this.form('Trade with the bank', 'bank_trade', (form) => {
            const giveLabel = node('label', 'hearthmere-field'); giveLabel.append(node('span', '', 'Give'));
            const give = node('select'); give.dataset.draftKey = 'bank.give'; GOODS.forEach((good) => give.append(option(`${GOOD_LABELS[good]} (${this.view.self.rates?.[good] ?? 4} required)`, good))); give.value = this.draftValue('bank.give', GOODS[0]); giveLabel.append(give);
            const wantLabel = node('label', 'hearthmere-field'); wantLabel.append(node('span', '', 'Receive'));
            const want = node('select'); want.dataset.draftKey = 'bank.want'; GOODS.forEach((good) => want.append(option(`${GOOD_LABELS[good]} (bank ${this.view.bank?.[good] ?? 0})`, good))); want.value = this.draftValue('bank.want', GOODS[1]); wantLabel.append(want); form.append(giveLabel, wantLabel);
        }, 'Make bank trade'));
    }

    renderOffer(root) {
        if (!this.actions().has('offer_trade')) return;
        root.append(this.form('Offer a player trade', 'offer_trade', (form) => {
            form.append(node('p', '', 'Goods you give'), this.goodsInputs('offer.give', this.view.self.goods), node('p', '', 'Goods you request'), this.goodsInputs('offer.want', null));
        }, 'Offer trade'));
    }

    renderPendingTrade(root) {
        const trade = this.view.pending?.trade; if (!trade) return;
        const block = node('section', 'hearthmere-hand-block'); block.append(node('h3', '', `Trade offered by seat ${trade.seat}`), node('p', 'hearthmere-trade-summary', `Gives ${goodsText(trade.give)}. Wants ${goodsText(trade.want)}.`));
        const actions = this.actions();
        if (actions.has('respond_trade')) {
            const row = node('div', 'hearthmere-button-row');
            [['Accept trade', true], ['Decline trade', false]].forEach(([label, accept]) => { const button = node('button', `hearthmere-button${accept ? ' hearthmere-button-primary' : ''}`, String(label)); button.type = 'button'; button.disabled = this.busy; button.addEventListener('click', () => { if (this.allowed('respond_trade')) this.onAction({ type: 'respond_trade', accept }, `${label}...`); }); row.append(button); }); block.append(row);
        }
        if (actions.has('confirm_trade')) {
            const accepted = Array.isArray(trade.responses) ? trade.responses.filter((response) => response.status === 'accepted') : [];
            const label = node('label', 'hearthmere-field'); label.append(node('span', '', 'Accepted settler'));
            const select = node('select'); select.dataset.draftKey = 'trade.seat'; accepted.forEach((response) => select.append(option(`Seat ${response.seat}`, String(response.seat)))); select.value = this.draftValue('trade.seat', accepted[0]?.seat ?? ''); label.append(select); block.append(label);
            const confirm = node('button', 'hearthmere-button hearthmere-button-primary', 'Complete accepted trade'); confirm.type = 'button'; confirm.disabled = this.busy || accepted.length === 0; confirm.addEventListener('click', () => { if (this.allowed('confirm_trade')) this.onAction({ type: 'confirm_trade', seat: Number.parseInt(select.value, 10) }, 'Completing trade...'); }); block.append(confirm);
        }
        if (actions.has('cancel_trade')) block.append(this.actionButton('Cancel trade', 'cancel_trade'));
        root.append(block);
    }

    renderTidings(root) {
        const cards = Array.isArray(this.view.self.tidings) ? this.view.self.tidings : [];
        const block = node('section', 'hearthmere-hand-block'); block.append(node('h3', '', `Tidings · ${cards.length}`));
        if (cards.length === 0) block.append(node('p', '', 'No tidings in hand.'));
        else {
            const list = node('ul', 'hearthmere-tiding-list');
            cards.forEach((item) => {
                const row = node('li'); row.append(node('span', '', `${TIDING_LABELS[item.card] || titleCase(item.card)}${item.card === 'festival' ? ' · hidden renown' : ''}`));
                if (item.playable && this.actions().has('play_tiding') && ['lantern_watch', 'trailblazers'].includes(item.card)) {
                    const play = node('button', 'hearthmere-button', `Play ${TIDING_LABELS[item.card]}`); play.type = 'button'; play.disabled = this.busy; play.addEventListener('click', () => { if (this.allowed('play_tiding')) this.onMode(item.card, item.card); }); row.append(play);
                }
                list.append(row);
            }); block.append(list);
        }
        root.append(block);
        const playable = new Set(Array.isArray(this.view.options.playable_tidings) ? this.view.options.playable_tidings : []);
        if (this.actions().has('play_tiding') && playable.has('bounty')) root.append(this.form('Play Bounty', 'play_tiding_bounty', (form) => form.append(node('p', '', 'Choose two available goods in any combination.'), this.goodsInputs('bounty', this.view.bank)), 'Take bounty'));
        if (this.actions().has('play_tiding') && playable.has('toll')) root.append(this.form('Play Toll', 'play_tiding_toll', (form) => { const label = node('label', 'hearthmere-field'); label.append(node('span', '', 'Good to collect')); const select = node('select'); select.dataset.draftKey = 'toll.good'; GOODS.forEach((good) => select.append(option(GOOD_LABELS[good], good))); select.value = this.draftValue('toll.good', GOODS[0]); label.append(select); form.append(label); }, 'Collect toll'));
    }

    render() {
        const active = typeof HTMLElement !== 'undefined' && document.activeElement instanceof HTMLElement && this.element.contains(document.activeElement) ? document.activeElement.dataset.draftKey || '' : '';
        const root = node('div', 'hearthmere-hand-view');
        if (!this.view?.self || !this.view?.options) { this.element.replaceChildren(root); return; }
        this.renderGoods(root); this.renderDiscard(root); this.renderPendingTrade(root); this.renderBankTrade(root); this.renderOffer(root); this.renderTidings(root);
        this.element.replaceChildren(root);
        if (active) { const nextField = this.element.querySelector(`[data-draft-key="${active}"]`); if (nextField instanceof HTMLElement) nextField.focus({ preventScroll: true }); }
    }
}
