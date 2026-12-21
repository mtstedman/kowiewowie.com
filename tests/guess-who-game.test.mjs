import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

import { CharacterPortrait } from '../htdocs/assets/js/guess-who-portraits.js';
import { GuessWhoGameController, guessWhoActionAvailability, mergeGuessWhoGame } from '../htdocs/assets/js/guess-who-game.js';

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8');

class FakeNode {
    constructor(name) {
        this.name = name;
        this.attributes = {};
        this.children = [];
        this.classList = { add: (...names) => { this.classes = [...(this.classes || []), ...names]; } };
    }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    append(...children) { this.children.push(...children); }
}

class FakeDocument {
    constructor() { this.namespaceCalls = 0; }
    createElementNS(_namespace, name) { this.namespaceCalls += 1; return new FakeNode(name); }
}

const descendants = (node) => [node, ...node.children.flatMap(descendants)];

const detailedGame = {
    id: 'game-1', status: 'active', state_version: 4, current_ply: 2, side_to_move: 'red',
    players: [], viewer: { seat_color: 'red', owns_seat: true, controls_current_turn: true },
    characters: [{ id: 'arlo', name: 'Arlo' }],
    questions: [{ id: 'hat', category: 'accessory', label: 'Hat?' }],
    turns: [{ ply: 1, color: 'blue', type: 'question', question_id: 'hat', character_id: null, answer: false }],
    remaining: { red: ['arlo'], blue: [] },
    secrets: { red: 'arlo', blue: null },
};

test('short poll payloads retain all detail collections', () => {
    const merged = mergeGuessWhoGame(detailedGame, {
        id: 'game-1', status: 'active', state_version: 4, current_ply: 2, side_to_move: 'red',
        viewer: { seat_color: 'red', owns_seat: true, controls_current_turn: true },
    });
    for (const key of ['characters', 'questions', 'turns', 'remaining', 'secrets']) {
        assert.strictEqual(merged[key], detailedGame[key], `${key} survives an abbreviated response`);
    }
});

test('controller ignores responses older than the displayed state version', () => {
    const controller = Object.create(GuessWhoGameController.prototype);
    controller.game = detailedGame;
    controller.stateVersion = 4;
    controller.gameId = 'game-1';
    controller.mergeGame = GuessWhoGameController.prototype.mergeGame;
    controller.renderGame = () => { throw new Error('stale state must not render'); };
    assert.equal(controller.applyGame({ state_version: 3, status: 'finished' }, { announce: false }), false);
    assert.equal(controller.game.status, 'active');
    assert.equal(controller.stateVersion, 4);
});

test('action availability requires a seated active current player and no pending request', () => {
    assert.equal(guessWhoActionAvailability(detailedGame).canAct, true);
    assert.equal(guessWhoActionAvailability(detailedGame, { loading: true }).canAct, true, 'a background poll does not cancel the active turn');
    assert.equal(guessWhoActionAvailability(detailedGame, { submitting: true }).canAct, false);
    assert.equal(guessWhoActionAvailability({ ...detailedGame, status: 'waiting' }).canAct, false);
    assert.equal(guessWhoActionAvailability({ ...detailedGame, status: 'finished' }).canAct, false);
    assert.equal(guessWhoActionAvailability({ ...detailedGame, viewer: { owns_seat: true, controls_current_turn: false } }).canAct, false);
    assert.equal(guessWhoActionAvailability({ ...detailedGame, viewer: { owns_seat: false, controls_current_turn: false } }).canResign, false);
});

test('portraits expose every askable trait in generated SVG artwork', () => {
    const character = {
        id: 'test', name: 'Test Face', hair_color: 'red', hair_style: 'long', eye_color: 'green', skin_tone: 'tan',
        glasses: true, hat: true, beard: true, moustache: true, earrings: true,
    };
    const documentNode = new FakeDocument();
    const svg = new CharacterPortrait(character).createElement(documentNode);
    assert.ok(documentNode.namespaceCalls > 10, 'portrait is drawn with createElementNS');
    assert.equal(svg.attributes['data-hair-color'], 'red');
    assert.equal(svg.attributes['data-hair-style'], 'long');
    assert.equal(svg.attributes['data-eye-color'], 'green');
    for (const trait of ['glasses', 'hat', 'beard', 'moustache', 'earrings']) {
        assert.equal(svg.attributes[`data-${trait}`], 'true');
        assert.ok(descendants(svg).some((node) => node.attributes['data-trait'] === trait), `${trait} has visible artwork`);
    }
    assert.ok(descendants(svg).some((node) => node.attributes['data-trait'] === 'hair-long'));
    assert.ok(descendants(svg).some((node) => node.attributes['data-trait'] === 'eyes-green'));

    const bald = new CharacterPortrait({ ...character, hair_color: null, hair_style: 'bald', hat: false, glasses: false, earrings: false }).createElement(new FakeDocument());
    const beard = descendants(bald).find((node) => node.attributes['data-trait'] === 'beard');
    const moustache = descendants(bald).find((node) => node.attributes['data-trait'] === 'moustache');
    assert.equal(beard.attributes.fill, '#f1ede8');
    assert.equal(beard.attributes.stroke, '#342d2a');
    assert.equal(moustache.attributes.fill, '#f1ede8');
    assert.equal(moustache.attributes.stroke, '#342d2a');
});

test('game page follows the shared shell and responsive board contract', async () => {
    const [page, css, board, game, portraits] = await Promise.all([
        read('htdocs/guess-who/game.php'),
        read('htdocs/assets/css/guess-who-game.css'),
        read('htdocs/assets/js/guess-who-board.js'),
        read('htdocs/assets/js/guess-who-game.js'),
        read('htdocs/assets/js/guess-who-portraits.js'),
    ]);
    assert.ok(page.includes("$pageStyles = ['/assets/css/guess-who.css', '/assets/css/guess-who-game.css'];"));
    assert.match(page, /<main[^>]*data-guess-who-game/);
    assert.match(page, /id="guess-who-board"[^>]*role="group"/);
    for (const partial of ['head.php', 'header.php', 'footer.php']) assert.ok(page.includes(`/partials/${partial}`));
    const scripts = [...page.matchAll(/<script\b(?:[^>"]|"[^"]*")*>/gi)].map((match) => match[0]);
    assert.equal(scripts.length, 1);
    assert.match(scripts[0], /type="module"/);
    assert.match(scripts[0], /src="\/assets\/js\/guess-who-game\.js\?v=/);
    assert.doesNotMatch(page, /<script\b(?![^>]*\ssrc=)[^>]*>/i);
    assert.doesNotMatch(page, /\son[a-z]+\s*=/i);
    assert.doesNotMatch(page, /\sstyle\s*=/i);
    assert.doesNotMatch(`${board}\n${game}\n${portraits}`, /\.innerHTML\b/);
    assert.match(board, /class GuessWhoBoardView/);
    assert.match(game, /class GuessWhoGameController/);
    assert.match(portraits, /class CharacterPortrait/);
    assert.match(css, /\.guess-who-game-page \.guess-who-detail-section\[hidden\][\s\S]*display:\s*none/);
    assert.match(css, /grid-template-columns:\s*repeat\(6,/);
    assert.match(css, /@media \(max-width: 520px\)[\s\S]*repeat\(4,/);
    assert.match(css, /@media \(max-width: 350px\)[\s\S]*repeat\(3,/);
    assert.match(css, /@media \(prefers-reduced-motion: reduce\)[\s\S]*transition:\s*none/);
});
