export const CHECKERS_ART = Object.freeze({
    black: Object.freeze({
        man: '/assets/img/checkers/black-man.png',
        king: '/assets/img/checkers/black-king.png',
    }),
    red: Object.freeze({
        man: '/assets/img/checkers/red-man.png',
        king: '/assets/img/checkers/red-king.png',
    }),
});

export class CheckersPiece {
    constructor({ square, color, king = false }) {
        this.square = String(square || '');
        this.color = color === 'red' ? 'red' : 'black';
        this.king = king === true;
    }

    get type() {
        return this.king ? 'king' : 'man';
    }

    get art() {
        return CHECKERS_ART[this.color][this.type];
    }

    get label() {
        return `${this.color} ${this.type}`;
    }

    createElement(ownerDocument = document) {
        const piece = ownerDocument.createElement('span');
        piece.className = `checkers-piece checkers-piece--${this.color}`;
        piece.dataset.king = this.king ? 'true' : 'false';
        piece.setAttribute('aria-hidden', 'true');

        const image = ownerDocument.createElement('img');
        image.src = this.art;
        image.alt = '';
        image.draggable = false;
        image.addEventListener('error', () => {
            image.hidden = true;
            piece.classList.add('checkers-piece--fallback');
        }, { once: true });
        piece.append(image);
        return piece;
    }
}

export class Man extends CheckersPiece {
    constructor(options) {
        super({ ...options, king: false });
    }
}

export class King extends CheckersPiece {
    constructor(options) {
        super({ ...options, king: true });
    }
}

export const createCheckersPiece = (piece) => (piece?.king === true ? new King(piece) : new Man(piece));
