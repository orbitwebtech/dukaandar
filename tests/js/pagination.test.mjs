// The shared pagination bar's logic (resources/js/lib/pagination.js, used by Components/Pagination.jsx): when the bar shows,
// its "Showing ..." line, and which of Laravel's links it renders (page numbers, Previous / Next, the "..." gaps).
//   node --test tests/js/pagination.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { paginationView } from '../../resources/js/lib/pagination.js';

// Laravel's links for page `current` of `last` pages (onEachSide 3, as LengthAwarePaginator::linkCollection builds them)
const link = (label, url, active = false) => ({ url, label, active });
const u = (page) => `http://x/admin/organizations?page=${page}`;
const linksFor = (current, last, gaps = []) => [
    link('&laquo; Previous', current > 1 ? u(current - 1) : null),
    ...Array.from({ length: last }, (_, i) => i + 1).flatMap((p) => (gaps.includes(p) ? [link('...', null)] : [link(String(p), u(p), p === current)])),
    link('Next &raquo;', current < last ? u(current + 1) : null),
];

test('hidden when everything fits on the one page you are on', () => {
    assert.equal(paginationView({ current_page: 1, last_page: 1, from: 1, to: 4, total: 4 }, linksFor(1, 1), 'organizations').visible, false);
    assert.equal(paginationView(null, []).visible, false);
    assert.equal(paginationView(undefined, undefined).visible, false);
});

test('shown with more than one page: the range line and the links', () => {
    const view = paginationView({ current_page: 2, last_page: 3, from: 11, to: 20, total: 24 }, linksFor(2, 3), 'organizations');
    assert.equal(view.visible, true);
    assert.equal(view.summary, 'Showing 11–20 of 24 organizations');
    assert.deepEqual(view.items.map((i) => [i.type, i.label, i.active]), [
        ['link', '&laquo; Previous', false], ['link', '1', false], ['link', '2', true], ['link', '3', false], ['link', 'Next &raquo;', false],
    ]);
});

test('a page past the end of a list that now fits on one page: shown, so Previous / 1 lead back', () => {
    // e.g. the only organization on page 2 was suspended: page 2 of 1, nothing to count from or to
    const view = paginationView({ current_page: 2, last_page: 1, from: null, to: null, total: 10 }, linksFor(2, 1), 'organizations');
    assert.equal(view.visible, true);
    assert.equal(view.summary, '10 organizations');
    assert.deepEqual(view.items.map((i) => i.label), ['&laquo; Previous', '1']);
});

test('disabled Previous / Next are left out; the "..." gaps stay, as gaps (not links)', () => {
    const view = paginationView({ current_page: 1, last_page: 12, from: 1, to: 10, total: 120 }, linksFor(1, 12, [9, 10]), 'results');
    const kinds = view.items.map((i) => (i.type === 'gap' ? '...' : i.label));
    assert.deepEqual(kinds, ['1', '2', '3', '4', '5', '6', '7', '8', '...', '...', '11', '12', 'Next &raquo;']);
    assert.ok(view.items.filter((i) => i.type === 'gap').every((i) => i.url === undefined));
});

test('every item has a unique, stable key - the same page link keeps its key from page to page (keyboard focus stays put)', () => {
    const one = paginationView({ current_page: 1, last_page: 12, from: 1, to: 10, total: 120 }, linksFor(1, 12, [9, 10]));
    const keys = one.items.map((i) => i.key);
    assert.equal(new Set(keys).size, keys.length);
    const two = paginationView({ current_page: 2, last_page: 12, from: 11, to: 20, total: 120 }, linksFor(2, 12, [9, 10]));
    const nextKey = (view) => view.items.find((i) => i.label === 'Next &raquo;').key;
    assert.equal(nextKey(one), nextKey(two));
    const pageThree = (view) => view.items.find((i) => i.label === '3').key;
    assert.equal(pageThree(one), pageThree(two));
});

test('the default label is "results"', () => {
    assert.equal(paginationView({ current_page: 1, last_page: 2, from: 1, to: 10, total: 15 }, linksFor(1, 2)).summary, 'Showing 1–10 of 15 results');
});
