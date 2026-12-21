const SVG_NS = 'http://www.w3.org/2000/svg';
const SQRT3 = Math.sqrt(3);
const TERRAIN_LABELS = Object.freeze({ birch: 'birch grove', peat: 'peat bog', salt: 'salt flats', barley: 'barley field', copper: 'copper hill', mere: 'the mere' });
const GOOD_LABELS = Object.freeze({ birch: 'birch', peat: 'peat', salt: 'salt', barley: 'barley', copper: 'copper' });

/** @param {string} name @param {Record<string, unknown>} [attributes] */
const svgNode = (name, attributes = {}) => {
    const node = document.createElementNS(SVG_NS, name);
    Object.entries(attributes).forEach(([key, value]) => {
        if (value !== null && value !== undefined) node.setAttribute(key, String(value));
    });
    return node;
};

/** @param {unknown} value */
const asList = (value) => Array.isArray(value) ? value : [];
/** @param {number} value */
const rounded = (value) => Math.round(value * 100) / 100;

/**
 * Convert the server's hex-side coordinate units into stable SVG geometry.
 * @param {any} board
 * @param {number} [side]
 */
export const hearthmereBoardGeometry = (board, side = 64) => {
    const vertices = asList(board?.vertices).map((vertex) => ({
        id: Number(vertex.id), x: Number(vertex.x) * side, y: Number(vertex.y) * side,
    }));
    const vertexById = new Map(vertices.map((vertex) => [vertex.id, vertex]));
    const rowCounts = new Map();
    asList(board?.hexes).forEach((hex) => rowCounts.set(Number(hex.r), (rowCounts.get(Number(hex.r)) || 0) + 1));
    const hexes = asList(board?.hexes).map((hex) => {
        const q = Number(hex.q); const r = Number(hex.r);
        const centerUnitX = ((2 * q) + (rowCounts.get(r) === 4 ? 1 : 0)) * SQRT3 / 2;
        const centerUnitY = 1.5 * r;
        const center = { x: centerUnitX * side, y: centerUnitY * side };
        const points = [
            [SQRT3 / 2, .5], [0, 1], [-SQRT3 / 2, .5], [-SQRT3 / 2, -.5], [0, -1], [SQRT3 / 2, -.5],
        ].map(([dx, dy]) => ({ x: center.x + (dx * side), y: center.y + (dy * side) }));
        return { ...hex, id: Number(hex.id), q, r, center, points };
    });
    const hexById = new Map(hexes.map((hex) => [hex.id, hex]));
    const edges = asList(board?.edges).map((edge) => {
        const a = vertexById.get(Number(edge.a)); const b = vertexById.get(Number(edge.b));
        return { id: Number(edge.id), a, b, midpoint: a && b ? { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 } : null };
    }).filter((edge) => edge.a && edge.b);
    const edgeById = new Map(edges.map((edge) => [edge.id, edge]));
    const xs = vertices.map((vertex) => vertex.x); const ys = vertices.map((vertex) => vertex.y);
    const padding = 58;
    const minX = (xs.length ? Math.min(...xs) : 0) - padding;
    const minY = (ys.length ? Math.min(...ys) : 0) - padding;
    const maxX = (xs.length ? Math.max(...xs) : side * 8) + padding;
    const maxY = (ys.length ? Math.max(...ys) : side * 8) + padding;
    return {
        side, vertices, vertexById, hexes, hexById, edges, edgeById,
        viewBox: [rounded(minX), rounded(minY), rounded(maxX - minX), rounded(maxY - minY)],
    };
};

const pointsValue = (points) => points.map((point) => `${rounded(point.x)},${rounded(point.y)}`).join(' ');
const terrainLabel = (terrain) => TERRAIN_LABELS[terrain] || String(terrain || 'unknown terrain');

/** @param {any} board @param {'hex'|'vertex'|'edge'|string} kind @param {number} id */
export const hearthmereTargetLabel = (board, kind, id) => {
    const geometry = hearthmereBoardGeometry(board);
    const describeHex = (hex) => `${terrainLabel(hex.terrain)}${hex.number === null || hex.number === undefined ? '' : ` number ${hex.number}`}`;
    if (kind === 'hex') { const hex = geometry.hexById.get(Number(id)); return hex ? `Hex ${id}, ${describeHex(hex)}` : `Hex ${id}`; }
    const adjacent = (vertex) => geometry.hexes.filter((hex) => hex.points.some((point) => Math.hypot(point.x - vertex.x, point.y - vertex.y) < .1));
    if (kind === 'vertex') { const vertex = geometry.vertexById.get(Number(id)); const near = vertex ? adjacent(vertex).map(describeHex) : []; return `Vertex ${id}${near.length ? ` beside ${near.join(', ')}` : ''}`; }
    if (kind === 'edge') { const edge = geometry.edgeById.get(Number(id)); const near = edge ? adjacent(edge.a).filter((hex) => adjacent(edge.b).some((other) => other.id === hex.id)).map(describeHex) : []; const dock = asList(board?.docks).find((item) => Number(item.edge) === Number(id)); const dockText = dock ? `, dock ${dock.rate}:1 ${dock.good ? GOOD_LABELS[dock.good] : 'any good'}` : ''; return `Edge ${id}${near.length ? ` along ${near.join(' and ')}` : ''}${dockText}`; }
    return `${titleCaseTarget(kind)} ${id}`;
};
const titleCaseTarget = (value) => String(value || 'target').replace(/\b\w/g, (letter) => letter.toUpperCase());
const seatShape = (seat) => ['circle', 'diamond', 'square', 'triangle'][Number(seat)] || 'circle';

/** @param {SVGElement} group @param {any} hex */
const appendMotif = (group, hex) => {
    const { x, y } = hex.center;
    const motif = svgNode('g', { class: 'hearthmere-motif', 'aria-hidden': 'true' });
    if (hex.terrain === 'birch') {
        [-18, 0, 18].forEach((dx, index) => motif.append(svgNode('path', { d: `M ${x + dx} ${y + 19} Q ${x + dx - 4} ${y} ${x + dx + (index - 1) * 3} ${y - 22} M ${x + dx - 7} ${y - 8} l 8 -6 l 7 6` })));
    } else if (hex.terrain === 'peat') {
        [-16, 3, 20].forEach((dx, index) => motif.append(svgNode('ellipse', { cx: x + dx, cy: y + (index % 2 ? 8 : -7), rx: 13, ry: 7 })));
    } else if (hex.terrain === 'salt') {
        motif.append(svgNode('path', { d: `M ${x - 26} ${y + 14} L ${x - 10} ${y - 17} L ${x + 2} ${y + 12} L ${x + 18} ${y - 20} L ${x + 28} ${y + 15} Z M ${x - 13} ${y + 1} L ${x + 20} ${y + 1}` }));
    } else if (hex.terrain === 'barley') {
        [-16, 0, 16].forEach((dx) => motif.append(svgNode('path', { d: `M ${x + dx} ${y + 22} L ${x + dx} ${y - 21} M ${x + dx} ${y - 12} l -8 -7 M ${x + dx} ${y - 3} l 8 -7 M ${x + dx} ${y + 7} l -8 -7` })));
    } else if (hex.terrain === 'copper') {
        motif.append(svgNode('path', { d: `M ${x - 28} ${y + 17} Q ${x - 16} ${y - 18} ${x} ${y + 3} Q ${x + 15} ${y + 22} ${x + 27} ${y - 16} M ${x - 11} ${y - 12} l 11 -10 l 10 10` }));
    } else {
        motif.append(svgNode('path', { d: `M ${x - 31} ${y - 10} q 12 -10 24 0 t 24 0 M ${x - 27} ${y + 5} q 12 -10 24 0 t 24 0 M ${x - 20} ${y + 20} q 12 -10 24 0 t 20 0` }));
    }
    group.append(motif);
};

/** @param {SVGElement} root @param {any} geometry @param {any} view */
const drawIsland = (root, geometry, view) => {
    root.append(svgNode('rect', { class: 'hearthmere-water', x: geometry.viewBox[0], y: geometry.viewBox[1], width: geometry.viewBox[2], height: geometry.viewBox[3], rx: 24 }));
    geometry.hexes.forEach((hex) => {
        const group = svgNode('g', { 'data-hex': hex.id });
        group.append(svgNode('polygon', { class: `hearthmere-hex terrain-${hex.terrain}`, points: pointsValue(hex.points) }));
        appendMotif(group, hex);
        if (hex.number !== null && hex.number !== undefined) {
            group.append(svgNode('circle', { class: 'hearthmere-number', cx: hex.center.x, cy: hex.center.y, r: 17 }));
            const number = svgNode('text', { class: 'hearthmere-number-text', x: hex.center.x, y: hex.center.y }); number.textContent = String(hex.number); group.append(number);
        }
        root.append(group);
    });
    geometry.edges.forEach((edge) => root.append(svgNode('line', { class: 'hearthmere-edge-line', x1: edge.a.x, y1: edge.a.y, x2: edge.b.x, y2: edge.b.y })));

    asList(view?.trails).forEach((trail) => {
        const edge = geometry.edgeById.get(Number(trail.edge)); if (!edge) return;
        root.append(svgNode('line', { class: 'hearthmere-trail-shadow', x1: edge.a.x, y1: edge.a.y, x2: edge.b.x, y2: edge.b.y }));
        const path = svgNode('line', { class: 'hearthmere-trail', 'data-seat': Number(trail.seat), x1: edge.a.x, y1: edge.a.y, x2: edge.b.x, y2: edge.b.y }); root.append(path);
        const marker = svgNode('path', { class: 'hearthmere-seat-marker', 'data-seat': Number(trail.seat), d: markerPath(seatShape(trail.seat), edge.midpoint.x, edge.midpoint.y, 6) }); root.append(marker);
    });
    asList(view?.buildings).forEach((building) => {
        const vertex = geometry.vertexById.get(Number(building.vertex)); if (!vertex) return;
        const hall = building.kind === 'hall'; const width = hall ? 29 : 22; const height = hall ? 26 : 20;
        const group = svgNode('g', { 'data-building': building.kind, 'data-seat': Number(building.seat) });
        group.append(svgNode('rect', { class: 'hearthmere-building', 'data-seat': Number(building.seat), x: vertex.x - width / 2, y: vertex.y - height / 2 + 5, width, height, rx: 3 }));
        group.append(svgNode('path', { class: 'hearthmere-roof', d: `M ${vertex.x - width / 2 - 3} ${vertex.y - height / 2 + 6} L ${vertex.x} ${vertex.y - height / 2 - (hall ? 11 : 8)} L ${vertex.x + width / 2 + 3} ${vertex.y - height / 2 + 6} Z` }));
        group.append(svgNode('rect', { class: 'hearthmere-window', x: vertex.x - 4, y: vertex.y + 2, width: 8, height: hall ? 10 : 7, rx: 2 }));
        group.append(svgNode('path', { class: 'hearthmere-seat-marker', 'data-seat': Number(building.seat), d: markerPath(seatShape(building.seat), vertex.x + width / 2, vertex.y - height / 2, 6) }));
        root.append(group);
    });

    asList(view?.board?.docks).forEach((dock) => {
        const edge = geometry.edgeById.get(Number(dock.edge)); if (!edge?.midpoint) return;
        const centerX = geometry.viewBox[0] + geometry.viewBox[2] / 2; const centerY = geometry.viewBox[1] + geometry.viewBox[3] / 2;
        const dx = edge.midpoint.x - centerX; const dy = edge.midpoint.y - centerY; const length = Math.hypot(dx, dy) || 1;
        const end = { x: edge.midpoint.x + dx / length * 29, y: edge.midpoint.y + dy / length * 29 };
        root.append(svgNode('line', { class: 'hearthmere-dock', x1: edge.midpoint.x, y1: edge.midpoint.y, x2: end.x, y2: end.y }));
        [-.3, .05, .4].forEach((step) => {
            const x = edge.midpoint.x + (end.x - edge.midpoint.x) * (step + .45); const y = edge.midpoint.y + (end.y - edge.midpoint.y) * (step + .45);
            root.append(svgNode('line', { class: 'hearthmere-dock-plank', x1: x - dy / length * 8, y1: y + dx / length * 8, x2: x + dy / length * 8, y2: y - dx / length * 8 }));
        });
        const label = svgNode('text', { class: 'hearthmere-dock-label', x: end.x, y: end.y + 18 }); label.textContent = `${dock.rate}:1 ${dock.good ? GOOD_LABELS[dock.good] : 'any'}`; root.append(label);
    });

    const fogHex = geometry.hexById.get(Number(view?.board?.fog_hex));
    if (fogHex) {
        const fog = svgNode('g', { class: 'hearthmere-fog', 'aria-hidden': 'true' });
        [[-24, 5, 24, 14], [4, -6, 28, 17], [26, 8, 22, 13], [-4, 17, 35, 13]].forEach(([dx, dy, rx, ry]) => fog.append(svgNode('ellipse', { class: 'hearthmere-fog-cloud', cx: fogHex.center.x + dx, cy: fogHex.center.y + dy, rx, ry })));
        root.append(fog);
    }
};

const markerPath = (shape, x, y, radius) => {
    if (shape === 'diamond') return `M ${x} ${y - radius} L ${x + radius} ${y} L ${x} ${y + radius} L ${x - radius} ${y} Z`;
    if (shape === 'square') return `M ${x - radius} ${y - radius} H ${x + radius} V ${y + radius} H ${x - radius} Z`;
    if (shape === 'triangle') return `M ${x} ${y - radius - 1} L ${x + radius + 1} ${y + radius} L ${x - radius - 1} ${y + radius} Z`;
    return `M ${x - radius} ${y} a ${radius} ${radius} 0 1 0 ${radius * 2} 0 a ${radius} ${radius} 0 1 0 ${-radius * 2} 0`;
};

/** @param {SVGElement} root @param {any} geometry @param {{hexes?: number[], vertices?: number[], edges?: number[]}} targets @param {{kind?: string, id?: number, ids?: number[]}} selection */
const drawTargets = (root, geometry, board, targets, selection) => {
    const selectedIds = new Set(Array.isArray(selection?.ids) ? selection.ids.map(Number) : []);
    const selected = (kind, id) => selection?.kind === kind && (Number(selection?.id) === id || selectedIds.has(id));
    asList(targets?.hexes).map(Number).forEach((id) => {
        const hex = geometry.hexById.get(id); if (!hex) return;
        const group = svgNode('g', { class: 'hearthmere-target', role: 'button', tabindex: '0', 'data-target-kind': 'hex', 'data-target-id': id, 'data-selected': selected('hex', id) ? 'true' : 'false', 'aria-label': `Choose ${hearthmereTargetLabel(board, 'hex', id)}` });
        group.append(svgNode('polygon', { class: 'hearthmere-target-indicator', points: pointsValue(hex.points) })); root.append(group);
    });
    asList(targets?.edges).map(Number).forEach((id) => {
        const edge = geometry.edgeById.get(id); if (!edge) return;
        const group = svgNode('g', { class: 'hearthmere-target', role: 'button', tabindex: '0', 'data-kind': 'edge', 'data-target-kind': 'edge', 'data-target-id': id, 'data-selected': selected('edge', id) ? 'true' : 'false', 'aria-label': `Choose ${hearthmereTargetLabel(board, 'edge', id)}` });
        group.append(svgNode('line', { class: 'hearthmere-target-hit', x1: edge.a.x, y1: edge.a.y, x2: edge.b.x, y2: edge.b.y }));
        group.append(svgNode('line', { class: 'hearthmere-target-indicator', x1: edge.a.x, y1: edge.a.y, x2: edge.b.x, y2: edge.b.y })); root.append(group);
    });
    asList(targets?.vertices).map(Number).forEach((id) => {
        const vertex = geometry.vertexById.get(id); if (!vertex) return;
        const group = svgNode('g', { class: 'hearthmere-target', role: 'button', tabindex: '0', 'data-kind': 'vertex', 'data-target-kind': 'vertex', 'data-target-id': id, 'data-selected': selected('vertex', id) ? 'true' : 'false', 'aria-label': `Choose ${hearthmereTargetLabel(board, 'vertex', id)}` });
        group.append(svgNode('circle', { class: 'hearthmere-target-hit', cx: vertex.x, cy: vertex.y, r: 23 }));
        group.append(svgNode('circle', { class: 'hearthmere-target-indicator', cx: vertex.x, cy: vertex.y, r: 14 })); root.append(group);
    });
};

export class HearthmereBoardView {
    /** @param {HTMLElement} element @param {{onSelect?: (kind: string, id: number) => void}} [callbacks] */
    constructor(element, { onSelect } = {}) {
        this.element = element;
        this.onSelect = typeof onSelect === 'function' ? onSelect : () => {};
        this.view = null; this.targets = {}; this.selection = {}; this.busy = false;
        this.element.addEventListener('click', (event) => this.handleActivate(event));
        this.element.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            if (this.targetFromEvent(event)) { event.preventDefault(); this.handleActivate(event); }
        });
    }

    /** @param {{view?: any, targets?: {hexes?: number[], vertices?: number[], edges?: number[]}, selection?: any, busy?: boolean}} state */
    setState({ view = null, targets = {}, selection = {}, busy = false } = {}) {
        this.view = view; this.targets = targets; this.selection = selection; this.busy = busy === true; this.render();
    }

    /** @param {Event} event */
    targetFromEvent(event) {
        const origin = typeof Element !== 'undefined' && event.target instanceof Element ? event.target : null;
        const target = origin?.closest?.('[data-target-kind][data-target-id]') || null;
        return target && this.element.contains(target) ? target : null;
    }

    /** @param {Event} event */
    handleActivate(event) {
        const target = this.targetFromEvent(event); if (!target || this.busy) return;
        const id = Number(target.getAttribute('data-target-id')); const kind = target.getAttribute('data-target-kind') || '';
        if (!Number.isInteger(id) || !['hex', 'vertex', 'edge'].includes(kind)) return;
        this.onSelect(kind, id);
    }

    render() {
        const focused = typeof Element !== 'undefined' && document.activeElement instanceof Element && this.element.contains(document.activeElement) ? { kind: document.activeElement.getAttribute('data-target-kind'), id: document.activeElement.getAttribute('data-target-id') } : null;
        const board = this.view?.board;
        if (!board || !asList(board.hexes).length) {
            const empty = document.createElement('p'); empty.className = 'hearthmere-board-empty'; empty.textContent = 'The island will appear when the host starts the game.'; this.element.replaceChildren(empty); return;
        }
        const geometry = hearthmereBoardGeometry(board);
        const svg = svgNode('svg', { viewBox: geometry.viewBox.join(' '), role: 'group', 'aria-label': 'Hearthmere island with terrain, trails, buildings, docks, and fog' });
        drawIsland(svg, geometry, this.view);
        if (!this.busy) drawTargets(svg, geometry, board, this.targets, this.selection);
        this.element.replaceChildren(svg);
        if (focused?.kind && focused.id) {
            const nextTarget = this.element.querySelector(`[data-target-kind="${focused.kind}"][data-target-id="${focused.id}"]`) || this.element.querySelector('[data-target-kind][data-target-id]');
            if (nextTarget instanceof SVGElement) nextTarget.focus({ preventScroll: true });
        }
    }
}
