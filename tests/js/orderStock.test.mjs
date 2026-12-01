// Orders audit M6: the stock shown on an order line (resources/js/lib/orderStock.js) - stock on hand, what other
// Confirmed orders reserve (sent by the server), and what is available for this order. Hints only: nothing blocks the
// form (the server checks). Node's built-in test runner, no dependencies:  node --test tests/js/orderStock.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { stockKey, lineStock, stockHint } from '../../resources/js/lib/orderStock.js';

const cap = { id: 7, type: 'simple', stock_qty: 10 };
const saree = { id: 9, type: 'variable', variants: [{ id: 31, stock_qty: 20 }, { id: 32, stock_qty: 0 }] };

test('a line\'s stock row: the variant, the simple product, or none', () => {
    assert.equal(stockKey(cap, null), 'p:7');
    assert.equal(stockKey(saree, 31), 'v:31');
    assert.equal(stockKey(saree, null), null, 'a variable product without a variant moves no stock');
    assert.equal(stockKey(undefined, null), null);
});

test('available = on hand - reserved by other confirmed orders', () => {
    assert.deepEqual(lineStock({ product: cap, variantId: null, reservedStock: { 'p:7': 6 } }), { onHand: 10, reserved: 6, available: 4 });
    assert.deepEqual(lineStock({ product: saree, variantId: 31, reservedStock: { 'v:31': 5, 'p:7': 6 } }), { onHand: 20, reserved: 5, available: 15 });
    assert.deepEqual(lineStock({ product: cap, variantId: null }), { onHand: 10, reserved: 0, available: 10 }, 'nothing reserved');
    assert.equal(lineStock({ product: saree, variantId: null, reservedStock: {} }), null);
});

test('an edited delivered order gets back what it took', () => {
    assert.deepEqual(lineStock({ product: cap, variantId: null, reservedStock: { 'p:7': 6 }, ownTaken: 3 }), { onHand: 13, reserved: 6, available: 7 });
});

test('over-promised: available can be below zero', () => {
    assert.deepEqual(lineStock({ product: cap, variantId: null, reservedStock: { 'p:7': 12 } }), { onHand: 10, reserved: 12, available: -2 });
});

test('the hint without reservations keeps the old wording', () => {
    assert.deepEqual(stockHint({ onHand: 10, reserved: 0, available: 10 }, 2), { text: '10 in stock', tone: 'ok' });
    assert.deepEqual(stockHint({ onHand: 10, reserved: 0, available: 10 }, 11), { text: 'Only 10 in stock', tone: 'over' });
    assert.deepEqual(stockHint({ onHand: 0, reserved: 0, available: 0 }, 1), { text: 'Out of stock', tone: 'out' });
});

test('the hint with reservations shows available and reserved', () => {
    assert.deepEqual(stockHint({ onHand: 10, reserved: 6, available: 4 }, 2), { text: '4 available (6 reserved)', tone: 'ok' });
    assert.deepEqual(stockHint({ onHand: 10, reserved: 6, available: 4 }, 5), { text: 'Only 4 available (6 reserved)', tone: 'over' });
    assert.deepEqual(stockHint({ onHand: 10, reserved: 12, available: -2 }, 1), { text: 'None available (12 reserved)', tone: 'out' });
    assert.deepEqual(stockHint({ onHand: 0, reserved: 3, available: -3 }, 1), { text: 'Out of stock', tone: 'out' });
});

test('a cancelled order needs no stock: the hint is shown without a warning', () => {
    assert.deepEqual(stockHint({ onHand: 0, reserved: 0, available: 0 }, 1, { needsStock: false }), { text: 'Out of stock', tone: 'ok' });
    assert.deepEqual(stockHint({ onHand: 10, reserved: 6, available: 4 }, 9, { needsStock: false }), { text: '4 available (6 reserved)', tone: 'ok' });
});

test('no stock row, no hint', () => {
    assert.equal(stockHint(null, 1), null);
});
