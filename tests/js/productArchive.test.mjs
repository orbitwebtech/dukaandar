// P3: archive / restore / permanent delete helpers (resources/js/lib/productArchive.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/productArchive.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    CONFIRM_WORD, variantLabel, archiveConfirmText, restoreConfirmText, displayedStockProblems,
    canConfirmPermanentDelete, permanentDeleteSummary,
} from '../../resources/js/lib/productArchive.js';

test('variant labels come from the attributes, in either stored shape, then fall back to the SKU or id', () => {
    assert.equal(variantLabel({ attributes: { Color: 'Red', Size: 'M' } }), 'Color: Red, Size: M');
    assert.equal(variantLabel({ attributes: [{ key: 'Color', value: 'Blue' }] }), 'Color: Blue');
    assert.equal(variantLabel({ attributes: '{"Fabric":"Silk"}' }), 'Fabric: Silk');
    assert.equal(variantLabel({ attributes: {}, sku: 'V-1' }), 'V-1');
    assert.equal(variantLabel({ attributes: 'not json', id: 7 }), '#7');
});

test('the archive confirmation says it is kept and can be restored (D4)', () => {
    const text = archiveConfirmText({ name: 'Cotton Kurta' });
    assert.ok(text.startsWith('Archive "Cotton Kurta"?'));
    for (const kept of ['stock', 'variants', 'stock history', 'past orders and purchases are kept', 'restore it from the Archived view']) {
        assert.ok(text.includes(kept), kept);
    }
    assert.ok(!/cannot be undone/i.test(text), 'archiving can be undone');
});

test('the restore confirmation names the status the product keeps (D5)', () => {
    assert.ok(restoreConfirmText({ name: 'A', status: 'draft' }).includes('comes back as a draft'));
    assert.ok(restoreConfirmText({ name: 'B', status: 'active' }).includes('comes back as active'));
});

test('stock shown on the page: the product row and every non-zero variant, negatives included', () => {
    assert.deepEqual(displayedStockProblems({ stock_qty: 0, variants: [] }), []);
    assert.deepEqual(displayedStockProblems({ stock_qty: 5 }), ['5 in stock']);
    assert.deepEqual(displayedStockProblems({ stock_qty: -2 }), ['-2 in stock']);
    assert.deepEqual(displayedStockProblems({ stock_qty: 0, variants: [
        { attributes: { Color: 'Red' }, stock_qty: 3 }, { attributes: { Color: 'Blue' }, stock_qty: 0 }, { sku: 'G', stock_qty: -1 },
    ] }), ['Color: Red: 3', 'G: -1']);
});

test('the permanent delete is confirmed only by typing the exact word', () => {
    assert.equal(CONFIRM_WORD, 'DELETE');
    assert.equal(canConfirmPermanentDelete('DELETE'), true);
    assert.equal(canConfirmPermanentDelete('  DELETE '), true);
    for (const no of ['', 'delete', 'Delete', 'DELET', 'DELETE!', null, undefined]) assert.equal(canConfirmPermanentDelete(no), false, String(no));
});

test('the permanent delete summary names the product, its variants and that it cannot be undone', () => {
    assert.equal(permanentDeleteSummary({ name: 'Silk Saree', sku: 'SAREE', variants: [{}, {}, {}] }),
        'This permanently deletes "Silk Saree" (SKU SAREE), its 3 variants and its stock history. It cannot be undone.');
    assert.equal(permanentDeleteSummary({ name: 'Cap', sku: null, variants: [] }),
        'This permanently deletes "Cap" and its stock history. It cannot be undone.');
    assert.equal(permanentDeleteSummary({ name: 'One', variants: [{}] }), 'This permanently deletes "One", its 1 variant and its stock history. It cannot be undone.');
});
