// Customers Phase A: the customers form's limits (resources/js/lib/customerForm.js) - the same as the server's
// (CustomerController::customerRules(), tests/Feature/CustomerFormValidationTest.php).
//   node --test tests/js/customerForm.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { CUSTOMER_SIZES, NOTES_MAX_LENGTH, EARLIEST_DATE, sizePreferences } from '../../resources/js/lib/customerForm.js';

test('the limits are the server\'s (App\\Models\\Customer constants)', () => {
    const model = readFileSync(new URL('../../app/Models/Customer.php', import.meta.url), 'utf8');
    assert.deepEqual(CUSTOMER_SIZES, ['S', 'M', 'L', 'XL', 'XXL', 'Custom']);
    assert.match(model, /public const SIZES = \['S', 'M', 'L', 'XL', 'XXL', 'Custom'\];/);
    assert.equal(NOTES_MAX_LENGTH, 5000);
    assert.match(model, /public const NOTES_MAX_LENGTH = 5000;/);
    assert.equal(EARLIEST_DATE, '1900-01-01');
    assert.match(model, /public const EARLIEST_DATE = '1900-01-01';/);
});

test('FA-L2: a stored list of sizes opens unchanged', () => {
    assert.deepEqual(sizePreferences(['M', 'L']), ['M', 'L']);
    assert.deepEqual(sizePreferences([...CUSTOMER_SIZES]), CUSTOMER_SIZES);
    assert.deepEqual(sizePreferences([]), []);
});

test('FA-L2: anything else stored opens as known sizes only (an object used to crash the edit form)', () => {
    for (const stored of [null, undefined, '', 'M', 42, { a: 'b' }, { kurti: 'M' }, { 0: 'M' }]) {
        assert.deepEqual(sizePreferences(stored), [], JSON.stringify(stored));
    }
    assert.deepEqual(sizePreferences(['M', 'XS', 'L', ['XL'], { s: 'S' }, null, 'm']), ['M', 'L'], 'unknown and nested values left out');
    assert.deepEqual(sizePreferences(['M', 'M', 'L', 'M']), ['M', 'L'], 'each size once');
});
