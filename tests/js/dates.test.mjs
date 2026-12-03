// Orders M11: date-only values in the date inputs (resources/js/lib/dates.js) - read as text, never moved through a UTC Date.
// Node's built-in test runner, no dependencies:  node --test tests/js/dates.test.mjs
process.env.TZ = 'Asia/Kolkata'; // the shop's browser (Node applies a TZ change at once)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { dateOnly, localToday } from '../../resources/js/lib/dates.js';

const inIst = new Date(2026, 0, 1).getTimezoneOffset() === -330;

test('dateOnly keeps the stored day of every form the server may send', () => {
    assert.equal(dateOnly('2026-12-01'), '2026-12-01');                       // the plain day (date:Y-m-d casts)
    assert.equal(dateOnly('2026-12-01T00:00:00.000000Z'), '2026-12-01');      // the older timestamp form of the same day
    assert.equal(dateOnly('2026-12-01 00:00:00'), '2026-12-01');
    assert.equal(dateOnly('1990-02-28'), '1990-02-28');
});

test('dateOnly gives an empty value when there is no day', () => {
    for (const none of [null, undefined, '', 'soon', '12/01/2026', 0]) {
        assert.equal(dateOnly(none), '', JSON.stringify(none));
    }
});

test('an edit sends back the same day however often it is saved (the M11 trap stays closed)', () => {
    let day = '2026-12-01';
    for (let round = 1; round <= 3; round++) {
        day = dateOnly(day);
        assert.equal(day, '2026-12-01', `round ${round}`);
    }
});

test('localToday is the browser\'s own calendar day, also between 00:00 and 05:30 IST', () => {
    assert.equal(localToday(new Date(2026, 11, 3, 1, 30)), '2026-12-03');     // 01:30 local time
    assert.equal(localToday(new Date(2026, 11, 3, 23, 59)), '2026-12-03');
    assert.equal(localToday(new Date(2027, 0, 1, 0, 0)), '2027-01-01');
    if (inIst) {
        // what the forms did before M11: at 01:30 IST toISOString() is still the previous day in UTC
        assert.equal(new Date(2026, 11, 3, 1, 30).toISOString().split('T')[0], '2026-12-02');
    }
});
