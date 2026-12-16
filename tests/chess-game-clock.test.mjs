import assert from 'node:assert/strict';
import test from 'node:test';

import { formatClockMs } from '../htdocs/assets/js/chess-game.js';

test('formatClockMs formats elapsed play clock milliseconds', () => {
    assert.equal(formatClockMs(0), '0:00');
    assert.equal(formatClockMs(59_999), '0:59');
    assert.equal(formatClockMs(61_000), '1:01');
    assert.equal(formatClockMs(3_600_000), '1:00:00');
    assert.equal(formatClockMs(-1), '0:00');
});
