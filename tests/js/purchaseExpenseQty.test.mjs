// Purchases: Qty is optional on an expense line ("Add this to a Product?" unticked). Left empty it stays empty (sent and
// saved as null) and the line amount is the cost, as on the server (PurchaseService::lineTotals()); product lines keep
// their required Qty. Checks the preview maths and the payload (resources/js/lib/purchase.js,
// resources/js/Components/Purchases/cardModel.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/purchaseExpenseQty.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { QTY_MAX, lineTotals, sumTotals } from '../../resources/js/lib/purchase.js';

// cardModel.js imports through the app's '@/' alias (resources/js), which Vite resolves; map it the same way here
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier.startsWith('@/')) {
            return nextResolve(new URL(`../../resources/js/${specifier.slice(2)}.js`, import.meta.url).href, context);
        }
        return nextResolve(specifier, context);
    },
});
const { newCard, cardFromServer, isExpenseCard, cardQty, cardTotals, toPayload } = await import('../../resources/js/Components/Purchases/cardModel.js');

const expense = (qty, cost, gst = 0) => ({ ...newCard(), name: 'Expense', qty, cost, gst_percent: gst });
const newSimple = (qty, cost) => ({ ...newCard(), addToProduct: true, productType: 'simple', name: 'Mug', qty, cost, selling_price: '150' });
// a saved expense line that was saved without a quantity (the edit page sends qty null)
const savedNoQty = () => cardFromServer({ id: 7, mode: 'expense', name: 'Rent', gst_percent: 0, lines: [{ qty: null, cost: 5000 }] });

// ---------------------------------------------------------------- the line maths

test('lineTotals: no quantity (null) - the cost is the line amount; a quantity multiplies', () => {
    assert.deepEqual(lineTotals(null, '500', 18), { subtotal: 500, gst: 90, total: 590 });
    assert.deepEqual(lineTotals(2, '500', 18), { subtotal: 1000, gst: 180, total: 1180 });
    assert.deepEqual(lineTotals('', '500', 18), { subtotal: 0, gst: 0, total: 0 }, 'any other blank (a product line) still counts as 0');
});

test('the most a Qty may be mirrors the server (max:1000000)', () => {
    assert.equal(QTY_MAX, 1000000);
});

// ---------------------------------------------------------------- which cards are expense lines

test('only an unticked card is an expense line', () => {
    assert.equal(isExpenseCard(newCard()), true, 'a new card starts as an expense line');
    assert.equal(isExpenseCard({ ...newCard(), addToProduct: true }), false, 'ticked: a product');
    assert.equal(isExpenseCard(savedNoQty()), true, 'a saved expense line');
    assert.equal(isExpenseCard({ ...savedNoQty(), addToProduct: true }), false, 'a saved expense line being converted to a product');
    const savedProduct = cardFromServer({ id: 8, mode: 'saved_product', item_type: 'new_simple', name: 'Mug', gst_percent: 0, lines: [{ qty: 2, cost: 80 }] });
    assert.equal(isExpenseCard(savedProduct), false, 'a saved product line');
});

// ---------------------------------------------------------------- an empty expense Qty stays empty

test('a new card starts with an empty Qty - nothing is filled in automatically', () => {
    const card = { ...newCard(), name: 'Electricity bill', cost: '500', gst_percent: 18 };
    assert.equal(card.qty, '', 'not 1');
    assert.equal(toPayload(card).qty, null, 'left untouched on an expense line: saved without a quantity');
    assert.deepEqual(cardTotals(card), { subtotal: 500, gst: 90, total: 590 });
    const ticked = { ...card, addToProduct: true, productType: 'simple', selling_price: '700' };
    assert.equal(toPayload(ticked).qty, '', 'ticked "Add this to a Product?": still empty, the user must type a Qty');
    assert.deepEqual(cardTotals(ticked), { subtotal: 0, gst: 0, total: 0 });
});

test('cardQty: an empty expense Qty stays empty (null) - never 1; a product without a Qty counts as 0', () => {
    for (const blank of ['', '   ', null, undefined]) assert.equal(cardQty(expense(blank, 500)), null, JSON.stringify(blank));
    assert.equal(cardQty(expense('4', 500)), '4');
    assert.equal(cardQty(savedNoQty()), null, 'a line saved without a qty comes back empty');
    assert.equal(cardQty(newSimple('', 80)), 0);
    assert.equal(cardQty({ ...savedNoQty(), addToProduct: true, productType: 'simple' }), 0, 'converting a no-qty line to a product: no quantity yet');
});

test('preview: an expense without a Qty shows the cost as the amount, plus GST', () => {
    assert.deepEqual(cardTotals(expense('', '500', 18)), { subtotal: 500, gst: 90, total: 590 });
    assert.deepEqual(cardTotals(expense(null, '500', 18)), { subtotal: 500, gst: 90, total: 590 });
    assert.deepEqual(cardTotals(expense('2', '500', 18)), { subtotal: 1000, gst: 180, total: 1180 }, 'a typed qty multiplies');
    assert.deepEqual(cardTotals(savedNoQty()), { subtotal: 5000, gst: 0, total: 5000 });
});

test('preview: product cards without a Qty still show nothing (no default quantity)', () => {
    assert.deepEqual(cardTotals(newSimple('', '80')), { subtotal: 0, gst: 0, total: 0 });
    const existing = { ...newCard(), addToProduct: true, productType: 'existing', existing: { id: 1, type: 'simple' }, qty: '', cost: '45.5' };
    assert.deepEqual(cardTotals(existing), { subtotal: 0, gst: 0, total: 0 });
    assert.deepEqual(cardTotals({ ...savedNoQty(), addToProduct: true, productType: 'simple' }), { subtotal: 0, gst: 0, total: 0 });
});

test('the bill preview matches the amounts the server saves (PurchaseExpenseOptionalQtyTest)', () => {
    const cards = [expense(null, 1250.50, 18), expense('', 80.25, 12), expense(undefined, 99.99), expense('   ', 10.40, 5), expense(3, 45.50)];
    assert.deepEqual(cards.map(cardTotals), [
        { subtotal: 1250.50, gst: 225.09, total: 1475.59 },
        { subtotal: 80.25, gst: 9.63, total: 89.88 },
        { subtotal: 99.99, gst: 0, total: 99.99 },
        { subtotal: 10.40, gst: 0.52, total: 10.92 },
        { subtotal: 136.50, gst: 0, total: 136.50 },
    ]);
    assert.deepEqual(sumTotals(cards.map(cardTotals)), { subtotal: 1577.64, gst: 235.24, total: 1812.88 });
});

// ---------------------------------------------------------------- payload

test('the payload sends an empty expense Qty as null (never 1); a product card sends its Qty as typed', () => {
    for (const blank of ['', '   ', null]) {
        assert.deepEqual(toPayload(expense(blank, '500', 18)), { mode: 'expense', name: 'Expense', qty: null, cost: '500', gst_percent: 18 }, JSON.stringify(blank));
    }
    assert.equal(toPayload(expense('3', '500')).qty, '3');
    assert.deepEqual(toPayload(savedNoQty()), { id: 7, mode: 'expense', name: 'Rent', qty: null, cost: 5000, gst_percent: 0 });
    const product = toPayload(newSimple('', '80'));
    assert.equal(product.mode, 'new_simple');
    assert.equal(product.qty, '', 'a product card sends its blank qty, and the server refuses it');
});
