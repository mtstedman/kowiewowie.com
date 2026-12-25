const SVG_NS = 'http://www.w3.org/2000/svg';

const PALETTE = Object.freeze({
    ivory: '#fff8df', edge: '#d8c99f', ink: '#182033', red: '#d94b4b', green: '#27865c',
    blue: '#3478b8', gold: '#d89b2b', back: '#275d68', backLine: '#8fd1c7', shadow: '#7a6a4f',
});

const LABELS = Object.freeze({
    east: 'East wind', south: 'South wind', west: 'West wind', north: 'North wind',
    red: 'Red dragon', green: 'Green dragon', white: 'White dragon',
});
const NUMERALS = Object.freeze(['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine']);
const GLYPHS = Object.freeze(['', '一', '二', '三', '四', '五', '六', '七', '八', '九']);
const DOT_POSITIONS = Object.freeze([
    [], [[50, 58]], [[34, 40], [66, 76]], [[34, 36], [50, 58], [66, 80]],
    [[33, 36], [67, 36], [33, 80], [67, 80]], [[32, 34], [68, 34], [50, 58], [32, 82], [68, 82]],
    [[32, 32], [68, 32], [32, 58], [68, 58], [32, 84], [68, 84]],
    [[32, 30], [68, 30], [50, 45], [32, 60], [68, 60], [32, 86], [68, 86]],
    [[32, 29], [68, 29], [32, 49], [68, 49], [32, 69], [68, 69], [32, 89], [68, 89]],
    [[31, 29], [50, 29], [69, 29], [31, 58], [50, 58], [69, 58], [31, 87], [50, 87], [69, 87]],
]);

const tileLabel = (tile) => {
    const suit = String(tile?.suit || '');
    const rank = tile?.rank;
    if (suit === 'wind' || suit === 'dragon') return LABELS[String(rank)] || `${rank} ${suit}`;
    const number = NUMERALS[Number(rank)] || String(rank || 'Unknown');
    return `${number} ${suit === 'characters' ? 'character' : suit}`;
};

/** Deterministic, original SVG artwork for the complete 34-tile Mahjong set. */
export class MahjongTileArt {
    /** @param {Document} documentNode @param {string} name @param {Record<string, string|number>} [attributes] */
    node(documentNode, name, attributes = {}) {
        const element = documentNode.createElementNS(SVG_NS, name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
        return element;
    }

    /** @param {Document} documentNode @param {any|null} tile @param {{faceDown?: boolean, label?: string}} [options] */
    createElement(documentNode, tile, { faceDown = false, label = '' } = {}) {
        const hidden = faceDown || tile === null;
        const ariaLabel = label || (hidden ? 'Face-down Mahjong tile' : tileLabel(tile));
        const svg = this.node(documentNode, 'svg', {
            viewBox: '0 0 100 124', role: 'img', focusable: 'false', 'aria-label': ariaLabel,
            'data-tile-code': hidden ? 'face-down' : String(tile?.code || ''),
        });
        svg.classList.add('mahjong-tile-art');
        svg.append(
            this.node(documentNode, 'rect', { x: 5, y: 7, width: 90, height: 110, rx: 9, fill: PALETTE.shadow, opacity: '.55' }),
            this.node(documentNode, 'rect', { x: 3, y: 3, width: 90, height: 110, rx: 9, fill: hidden ? PALETTE.back : PALETTE.ivory, stroke: PALETTE.edge, 'stroke-width': 3 }),
        );
        if (hidden) {
            svg.append(
                this.node(documentNode, 'path', { d: 'M16 18 H80 V98 H16 Z M24 26 L72 90 M72 26 L24 90 M16 58 H80 M48 18 V98', fill: 'none', stroke: PALETTE.backLine, 'stroke-width': 3, opacity: '.72' }),
                this.node(documentNode, 'path', { d: 'M24 18 L80 74 M16 42 L72 98 M72 18 L16 74 M80 42 L24 98', fill: 'none', stroke: PALETTE.backLine, 'stroke-width': 1.5, opacity: '.55' }),
            );
            return svg;
        }
        const suit = String(tile?.suit || '');
        const rank = Number(tile?.rank);
        if (suit === 'dots') this.drawDots(documentNode, svg, rank);
        else if (suit === 'bamboo') this.drawBamboo(documentNode, svg, rank);
        else if (suit === 'characters') this.drawCharacter(documentNode, svg, rank);
        else if (suit === 'wind') this.drawWind(documentNode, svg, String(tile?.rank || ''));
        else this.drawDragon(documentNode, svg, String(tile?.rank || ''));
        return svg;
    }

    drawDots(documentNode, svg, rank) {
        const colors = [PALETTE.red, PALETTE.green, PALETTE.blue];
        (DOT_POSITIONS[rank] || []).forEach(([cx, cy], index) => {
            const color = colors[(index + rank) % colors.length];
            svg.append(this.node(documentNode, 'circle', { cx, cy, r: rank === 1 ? 16 : 8, fill: 'none', stroke: color, 'stroke-width': rank === 1 ? 5 : 3 }));
            svg.append(this.node(documentNode, 'circle', { cx, cy, r: rank === 1 ? 5 : 2.5, fill: color }));
        });
    }

    drawBamboo(documentNode, svg, rank) {
        if (rank === 1) {
            svg.append(this.node(documentNode, 'path', { d: 'M24 77 Q42 36 70 28 Q58 46 77 54 Q58 56 50 83 Q42 65 24 77 Z', fill: PALETTE.green, stroke: PALETTE.ink, 'stroke-width': 2 }));
            svg.append(this.node(documentNode, 'circle', { cx: 67, cy: 35, r: 4, fill: PALETTE.red }));
            return;
        }
        const columns = rank <= 4 ? 2 : 3;
        const rows = Math.ceil(rank / columns);
        for (let index = 0; index < rank; index += 1) {
            const column = index % columns; const row = Math.floor(index / columns);
            const x = columns === 2 ? 37 + column * 27 : 27 + column * 23;
            const y = 28 + row * (60 / Math.max(1, rows - 1));
            const color = (index + rank) % 3 === 0 ? PALETTE.red : PALETTE.green;
            svg.append(this.node(documentNode, 'path', { d: `M ${x - 5} ${y + 10} L ${x + 5} ${y - 10} M ${x - 8} ${y + 3} L ${x + 8} ${y - 3}`, fill: 'none', stroke: color, 'stroke-width': 5, 'stroke-linecap': 'round' }));
        }
    }

    drawCharacter(documentNode, svg, rank) {
        const numeral = this.node(documentNode, 'text', { x: 48, y: 58, 'text-anchor': 'middle', fill: PALETTE.ink, 'font-size': 39, 'font-weight': 800, 'font-family': 'serif' });
        numeral.textContent = GLYPHS[rank] || String(rank);
        const mark = this.node(documentNode, 'text', { x: 48, y: 91, 'text-anchor': 'middle', fill: PALETTE.red, 'font-size': 25, 'font-weight': 900, 'font-family': 'serif' });
        mark.textContent = '萬';
        svg.append(numeral, mark);
    }

    drawWind(documentNode, svg, rank) {
        const index = ['east', 'south', 'west', 'north'].indexOf(rank);
        const letters = ['E', 'S', 'W', 'N'];
        const angles = [-90, 0, 90, 180];
        svg.append(this.node(documentNode, 'path', { d: `M48 22 L58 50 L82 58 L58 66 L48 94 L38 66 L14 58 L38 50 Z`, fill: PALETTE.gold, stroke: PALETTE.ink, 'stroke-width': 3, transform: `rotate(${angles[index] || 0} 48 58)` }));
        const text = this.node(documentNode, 'text', { x: 48, y: 66, 'text-anchor': 'middle', fill: PALETTE.ink, 'font-size': 25, 'font-weight': 900 });
        text.textContent = letters[index] || '?'; svg.append(text);
    }

    drawDragon(documentNode, svg, rank) {
        if (rank === 'white') {
            svg.append(this.node(documentNode, 'rect', { x: 25, y: 31, width: 46, height: 54, rx: 5, fill: 'none', stroke: PALETTE.blue, 'stroke-width': 6 }));
            svg.append(this.node(documentNode, 'path', { d: 'M32 40 L64 76 M64 40 L32 76', stroke: PALETTE.blue, 'stroke-width': 2, opacity: '.45' }));
            return;
        }
        const color = rank === 'red' ? PALETTE.red : PALETTE.green;
        svg.append(this.node(documentNode, 'path', { d: 'M48 21 C70 23 78 43 64 55 C82 70 66 94 44 87 C25 96 14 75 29 62 C13 45 25 25 48 21 Z', fill: 'none', stroke: color, 'stroke-width': 6 }));
        svg.append(this.node(documentNode, 'path', { d: 'M35 42 Q48 31 61 42 M34 70 Q48 82 62 69 M31 56 H65', fill: 'none', stroke: color, 'stroke-width': 4, 'stroke-linecap': 'round' }));
    }
}
