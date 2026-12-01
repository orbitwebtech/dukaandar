// Orders audit H4 / F-5: the order form's customer picker matches phone numbers by their digits
// (resources/js/lib/customerSearch.js). Node's built-in test runner, no dependencies:
//   node --test tests/js/customerSearch.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { customerMatches } from '../../resources/js/lib/customerSearch.js';

const asha = { id: 1, name: 'Asha Patel', whatsapp: '+919876543210' };
const ravi = { id: 2, name: 'Ravi', whatsapp: '+919811111111' };

test('a number typed with spaces, "+" or hyphens finds the stored customer', () => {
    for (const q of ['98765 43210', '+91 98765 43210', '+91 98765-43210', '91-98765-43210', '  98765 43210  ', '9876543210', '919876543210', '+919876543210']) {
        assert.equal(customerMatches(asha, q), true, q);
    }
});

test('part of a number still matches, by digits', () => {
    assert.equal(customerMatches(asha, '98765'), true);
    assert.equal(customerMatches(asha, '987 65'), true);
    assert.equal(customerMatches(asha, '43210'), true);
    assert.equal(customerMatches(ravi, '98765 43210'), false);
});

test('names still match, case-insensitively', () => {
    assert.equal(customerMatches(asha, 'asha'), true);
    assert.equal(customerMatches(asha, 'PATEL'), true);
    assert.equal(customerMatches(asha, 'ravi'), false);
});

test('a text query is not matched by the digits it happens to contain', () => {
    // "A1 Traders" contains a 1; Ravi's number is full of 1s - but this is a name search
    assert.equal(customerMatches(ravi, 'A1 Traders'), false);
    assert.equal(customerMatches(ravi, 'Room 11'), false);
});

test('a query with no digits at all is never matched by the digit rule', () => {
    for (const q of ['-', '- -', '+ -', ' + ']) {
        assert.equal(customerMatches(asha, q), false, JSON.stringify(q));
    }
    // Unchanged from before H4: the number exactly as typed - every stored number contains a "+"
    assert.equal(customerMatches(asha, '+'), true);
});

test('the existing normalisation is unchanged: a leading trunk 0 is not stripped (D5)', () => {
    assert.equal(customerMatches(asha, '09876543210'), false);
});

test('an empty query matches everyone, and missing fields are safe', () => {
    assert.equal(customerMatches(asha, ''), true);
    assert.equal(customerMatches(asha, undefined), true);
    assert.equal(customerMatches({ id: 3, name: null, whatsapp: null }, '98765'), false);
    assert.equal(customerMatches({ id: 4 }, 'asha'), false);
});
