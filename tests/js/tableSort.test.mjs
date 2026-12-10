// Customers audit CU-M2: server-side sorting of the customer list (resources/js/lib/tableSort.js, used by DataTable's
// `serverSort`). The server side is tested in tests/Feature/CustomerListSortingTest.php.
//   node --test tests/js/tableSort.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { activeSort, nextSort, sortQuery } from '../../resources/js/lib/tableSort.js';

test('a new column starts ascending, or descending when the column asks for it', () => {
    assert.deepEqual(nextSort({}, 'name'), { sort: 'name', direction: 'asc' });
    assert.deepEqual(nextSort(undefined, 'name'), { sort: 'name', direction: 'asc' });
    assert.deepEqual(nextSort({ sort: 'name', direction: 'asc' }, 'total_spent', 'desc'), { sort: 'total_spent', direction: 'desc' });
    assert.deepEqual(nextSort({ sort: 'name', direction: 'desc' }, 'city', 'asc'), { sort: 'city', direction: 'asc' });
});

test('clicking the sorted column again flips the direction', () => {
    assert.deepEqual(nextSort({ sort: 'total_spent', direction: 'desc' }, 'total_spent', 'desc'), { sort: 'total_spent', direction: 'asc' });
    assert.deepEqual(nextSort({ sort: 'total_spent', direction: 'asc' }, 'total_spent', 'desc'), { sort: 'total_spent', direction: 'desc' });
    assert.deepEqual(nextSort({ sort: 'name', direction: 'asc' }, 'name'), { sort: 'name', direction: 'desc' });
});

test('the click keeps the search, the filters and the page size, and goes back to page 1', () => {
    const filters = { search: 'asha', type: 'vip', city: 'Surat', sort: 'name', direction: 'asc' };
    assert.deepEqual(sortQuery(filters, 'total_spent', 'desc', 25),
        { search: 'asha', type: 'vip', city: 'Surat', sort: 'total_spent', direction: 'desc', page: 1, per_page: 25 });
    assert.deepEqual(sortQuery({}, 'name', undefined, 10), { sort: 'name', direction: 'asc', page: 1, per_page: 10 });
    assert.deepEqual(sortQuery(null, 'name'), { sort: 'name', direction: 'asc', page: 1 });
    assert.equal(filters.sort, 'name', 'the page filters are not changed');
});

test('the arrow shows the server\'s sort; tables that sort themselves are unchanged', () => {
    assert.deepEqual(activeSort(true, { sort: 'total_spent', direction: 'desc' }, 'name', 'asc'), { key: 'total_spent', direction: 'desc' });
    assert.deepEqual(activeSort(true, { sort: 'city', direction: 'sideways' }, null, 'asc'), { key: 'city', direction: 'asc' });
    assert.deepEqual(activeSort(true, {}, 'name', 'desc'), { key: null, direction: 'asc' }, 'no server sort: no arrow (the default order)');
    assert.deepEqual(activeSort(false, { sort: 'total_spent', direction: 'desc' }, 'name', 'desc'), { key: 'name', direction: 'desc' });
    assert.deepEqual(activeSort(false, {}, null, 'asc'), { key: null, direction: 'asc' });
});
