const SVG_NS = 'http://www.w3.org/2000/svg';

const COLORS = Object.freeze({
    skin: { light: '#f4c9a8', medium: '#d99d75', tan: '#b97850', dark: '#75472f' },
    hair: { black: '#211d25', brown: '#70452d', blond: '#e5bd55', red: '#a84f2c', white: '#e8e5df' },
    eyes: { brown: '#704326', blue: '#3b83c6', green: '#3d8b62' },
});

/** Draws a portrait directly from the API character traits. */
export class CharacterPortrait {
    /** @param {any} character */
    constructor(character) {
        this.character = character || {};
    }

    /** @param {Document} documentNode @param {string} name @param {Record<string, string|number>} [attributes] */
    node(documentNode, name, attributes = {}) {
        const element = documentNode.createElementNS(SVG_NS, name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
        return element;
    }

    hairColor() {
        return COLORS.hair[this.character.hair_color] || '#665a52';
    }

    facialHairColor() {
        return this.character.hair_style === 'bald' ? '#f1ede8' : this.hairColor();
    }

    /** @param {Document} [documentNode] */
    createElement(documentNode = document) {
        const character = this.character;
        const svg = this.node(documentNode, 'svg', {
            viewBox: '0 0 120 140', role: 'img', focusable: 'false',
            'aria-label': `${String(character.name || 'Character')} portrait`,
            'data-hair-color': character.hair_color || 'none',
            'data-hair-style': character.hair_style || '',
            'data-eye-color': character.eye_color || '',
            'data-glasses': character.glasses === true ? 'true' : 'false',
            'data-hat': character.hat === true ? 'true' : 'false',
            'data-beard': character.beard === true ? 'true' : 'false',
            'data-moustache': character.moustache === true ? 'true' : 'false',
            'data-earrings': character.earrings === true ? 'true' : 'false',
        });
        svg.classList.add('guess-who-portrait');

        const skin = COLORS.skin[character.skin_tone] || COLORS.skin.medium;
        const hair = this.hairColor();
        svg.append(this.node(documentNode, 'rect', { x: 2, y: 2, width: 116, height: 136, rx: 14, fill: '#dce7f2' }));

        if (character.hair_style === 'long') {
            svg.append(this.node(documentNode, 'path', { d: 'M25 54 Q25 15 60 15 Q96 15 96 56 L102 121 L18 121 Z', fill: hair, stroke: '#4d4540', 'stroke-width': 2, 'data-trait': 'hair-long' }));
        }

        svg.append(
            this.node(documentNode, 'circle', { cx: 25, cy: 74, r: 12, fill: skin }),
            this.node(documentNode, 'circle', { cx: 95, cy: 74, r: 12, fill: skin }),
            this.node(documentNode, 'ellipse', { cx: 60, cy: 72, rx: 38, ry: 48, fill: skin }),
        );

        if (character.hair_style === 'short') {
            svg.append(this.node(documentNode, 'path', { d: 'M23 58 Q25 18 60 17 Q96 18 98 58 Q82 41 61 43 Q41 39 23 58 Z', fill: hair, stroke: '#4d4540', 'stroke-width': 2, 'data-trait': 'hair-short' }));
        } else if (character.hair_style === 'curly') {
            const curls = this.node(documentNode, 'g', { fill: hair, stroke: '#4d4540', 'stroke-width': 2, 'data-trait': 'hair-curly' });
            [[28,48],[36,32],[49,25],[63,24],[77,28],[89,39],[94,52],[23,58]].forEach(([cx, cy]) => {
                curls.append(this.node(documentNode, 'circle', { cx, cy, r: 14 }));
            });
            svg.append(curls);
        } else if (character.hair_style === 'bald') {
            svg.append(this.node(documentNode, 'path', { d: 'M32 42 Q60 20 88 42', fill: 'none', stroke: '#b78667', 'stroke-width': 2, 'data-trait': 'bald' }));
        }

        const eye = COLORS.eyes[character.eye_color] || COLORS.eyes.brown;
        svg.append(
            this.node(documentNode, 'circle', { cx: 45, cy: 69, r: 5, fill: '#fff' }),
            this.node(documentNode, 'circle', { cx: 75, cy: 69, r: 5, fill: '#fff' }),
            this.node(documentNode, 'circle', { cx: 45, cy: 69, r: 3.2, fill: eye, 'data-trait': `eyes-${character.eye_color || 'brown'}` }),
            this.node(documentNode, 'circle', { cx: 75, cy: 69, r: 3.2, fill: eye, 'data-trait': `eyes-${character.eye_color || 'brown'}` }),
            this.node(documentNode, 'path', { d: 'M60 72 L56 86 L64 86', fill: 'none', stroke: '#925f43', 'stroke-width': 2, 'stroke-linecap': 'round' }),
            this.node(documentNode, 'path', { d: 'M47 103 Q60 111 73 103', fill: 'none', stroke: '#9d4050', 'stroke-width': 3, 'stroke-linecap': 'round' }),
        );

        if (character.glasses === true) {
            const glasses = this.node(documentNode, 'g', { fill: 'none', stroke: '#313847', 'stroke-width': 3, 'data-trait': 'glasses' });
            glasses.append(
                this.node(documentNode, 'circle', { cx: 44, cy: 69, r: 11 }),
                this.node(documentNode, 'circle', { cx: 76, cy: 69, r: 11 }),
                this.node(documentNode, 'path', { d: 'M55 69 H65 M22 65 L33 68 M98 65 L87 68' }),
            );
            svg.append(glasses);
        }

        const facialHair = this.facialHairColor();
        if (character.beard === true) {
            svg.append(this.node(documentNode, 'path', { d: 'M36 91 Q40 126 60 129 Q82 126 86 91 Q74 104 60 105 Q47 104 36 91 Z', fill: facialHair, stroke: '#342d2a', 'stroke-width': 2, opacity: 0.96, 'data-trait': 'beard' }));
        }
        if (character.moustache === true) {
            const moustache = this.node(documentNode, 'g', { fill: facialHair, stroke: '#342d2a', 'stroke-width': 1.5, 'data-trait': 'moustache' });
            moustache.append(
                this.node(documentNode, 'ellipse', { cx: 52, cy: 96, rx: 11, ry: 5, transform: 'rotate(-12 52 96)' }),
                this.node(documentNode, 'ellipse', { cx: 68, cy: 96, rx: 11, ry: 5, transform: 'rotate(12 68 96)' }),
            );
            svg.append(moustache);
        }
        if (character.earrings === true) {
            svg.append(
                this.node(documentNode, 'circle', { cx: 22, cy: 85, r: 4, fill: '#f0bf32', stroke: '#7c6118', 'data-trait': 'earrings' }),
                this.node(documentNode, 'circle', { cx: 98, cy: 85, r: 4, fill: '#f0bf32', stroke: '#7c6118', 'data-trait': 'earrings' }),
            );
        }
        if (character.hat === true) {
            svg.append(
                this.node(documentNode, 'path', { d: 'M31 35 L37 8 H83 L89 35 Z', fill: '#5866a9', stroke: '#26305d', 'stroke-width': 3, 'data-trait': 'hat' }),
                this.node(documentNode, 'rect', { x: 20, y: 32, width: 80, height: 9, rx: 4, fill: '#3c477e' }),
            );
        }

        return svg;
    }
}
