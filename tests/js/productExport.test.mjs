// P6: Product CSV export link (resources/js/lib/productExport.js).
// Node's built-in test runner, no dependencies:  node --test tests/js/productExport.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { EXPORT_FILTERS, exportHref } from '../../resources/js/lib/productExport.js';

const BASE = '/store/shivam/products/export';

test('without filters the link is the plain export URL', () => {
    assert.equal(exportHref(BASE, {}), BASE);
    assert.equal(exportHref(BASE), BASE);
    assert.equal(exportHref(BASE, null), BASE);
});

test('the applied list filters are carried; blank ones are left out', () => {
    assert.equal(exportHref(BASE, { search: 'kurta', status: 'draft', category_id: 7 }), `${BASE}?search=kurta&status=draft&category_id=7`);
    assert.equal(exportHref(BASE, { search: '', status: 'active', category_id: null }), `${BASE}?status=active`);
    assert.equal(exportHref(BASE, { category_id: 0 }), `${BASE}?category_id=0`, 'a real value 0 is kept');
});

test('the Archived view exports archived products (status=archived)', () => {
    assert.equal(exportHref(BASE, { status: 'archived', search: 'old' }), `${BASE}?search=old&status=archived`);
});

test('values are URL-encoded and only the list filters are sent', () => {
    assert.equal(exportHref(BASE, { search: 'Kurta & Co = 100% ₹', page: 3, per_page: 50, sort: 'x' }),
        `${BASE}?search=Kurta+%26+Co+%3D+100%25+%E2%82%B9`);
    assert.deepEqual(EXPORT_FILTERS, ['search', 'status', 'category_id']);
});

// P6 correction: the Products page calls exportHref(base, { ...filters, search }) - the server's applied filters
// with the search box's current text, so an export clicked right after typing uses what was typed.
test('the search as typed replaces the applied search; the other applied filters stay', () => {
    const applied = { search: 'old', status: 'draft', category_id: '7' };
    assert.equal(exportHref(BASE, { ...applied, search: 'kurta' }), `${BASE}?search=kurta&status=draft&category_id=7`);
    assert.equal(exportHref(BASE, { status: 'archived', search: 'old' }), `${BASE}?search=old&status=archived`, 'nothing typed yet: the applied search');
});

test('a search box cleared before Enter exports without a search', () => {
    assert.equal(exportHref(BASE, { search: 'old', status: 'active', ...{ search: '' } }), `${BASE}?status=active`);
});

test('values are trimmed; whitespace-only values are left out', () => {
    assert.equal(exportHref(BASE, { search: '   ', status: 'draft' }), `${BASE}?status=draft`);
    assert.equal(exportHref(BASE, { search: '  kurta set \t', category_id: ' 7 ' }), `${BASE}?search=kurta+set&category_id=7`);
    assert.equal(exportHref(BASE, { search: '\n\t ' }), BASE);
});
