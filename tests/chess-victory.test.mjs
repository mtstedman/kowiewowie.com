import assert from 'node:assert/strict';
import test from 'node:test';

import { detectVictory } from '../htdocs/assets/js/chess/victory.js';

const activeGame = {
    status: 'active',
    rules_state: { status: 'active', result: '*' },
};

test('detectVictory only returns decisive completion transitions', () => {
assert.deepEqual(
    detectVictory(activeGame, {
        status: 'completed',
        rules_state: { status: 'checkmate', result: '1-0' },
    }),
    { winner: 'white', label: 'Huzzah! White wins!' },
    'detects a white victory transition',
);

assert.deepEqual(
    detectVictory(activeGame, {
        status: 'completed',
        rules_state: { status: 'checkmate', result: '0-1' },
    }),
    { winner: 'black', label: 'Huzzah! Black wins!' },
    'detects a black victory transition',
);

assert.deepEqual(
    detectVictory(activeGame, {
        status: 'completed',
        result: '0-1',
        rules_state: { status: 'active', result: '*' },
    }),
    { winner: 'black', label: 'Huzzah! Black wins!' },
    'detects a resignation result stored on the completed game',
);

assert.equal(
    detectVictory(activeGame, {
        status: 'completed',
        rules_state: { status: 'stalemate', result: '1/2-1/2' },
    }),
    null,
    'draws do not produce a victory',
);

assert.equal(
    detectVictory(
        { status: 'completed', rules_state: { status: 'checkmate', result: '1-0' } },
        { status: 'completed', rules_state: { status: 'checkmate', result: '1-0' } },
    ),
    null,
    'an already-completed game does not celebrate again',
);

assert.equal(
    detectVictory(null, {
        status: 'completed',
        rules_state: { status: 'checkmate', result: '1-0' },
    }),
    null,
    'initial loading of a completed game does not celebrate',
);
});
