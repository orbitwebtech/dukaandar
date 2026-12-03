// Offers P6: the Offer Report's helpers (resources/js/lib/offerReport.js) - money, labels, the tier line, the breakdown, the
// period in links and the CSV, and which links a member gets.  node --test tests/js/offerReport.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    BREAKDOWN, breakdownRows, formatMoney, offerLinks, ordersPageInfo, periodQuery, reportQuery, shareText, statusBadge, tierText, typeLabel, unitsText,
} from '../../resources/js/lib/offerReport.js';

test('money as the other reports show it', () => {
    assert.equal(formatMoney(1839.5), '₹1,839.5');
    assert.equal(formatMoney(10099.25), '₹10,099.25');
    assert.equal(formatMoney(0), '₹0');
    assert.equal(formatMoney(null), '₹0');
});

test('type and status labels; an unknown type shows as it is', () => {
    assert.equal(typeLabel('percent_off'), 'Percentage discount');
    assert.equal(typeLabel('order_reward'), 'Special price on order value');
    assert.equal(typeLabel('bundle'), 'bundle');
    assert.deepEqual(statusBadge('active'), { label: 'Active', color: 'success' });
    assert.deepEqual(statusBadge('inactive'), { label: 'Inactive', color: 'gray' });
    assert.deepEqual(statusBadge('deleted'), { label: 'Deleted', color: 'danger' });
});

test('units: a dash for an order-discount offer', () => {
    assert.equal(unitsText(null), '—');
    assert.equal(unitsText(1250), '1,250');
    assert.equal(unitsText(0), '0');
});

test('the quantity tiers reached', () => {
    assert.equal(tierText([{ min_qty: 3, orders: 1 }, { min_qty: 5, orders: 2 }]), '3+ items: 1 order · 5+ items: 2 orders');
    assert.equal(tierText([]), '');
    assert.equal(tierText(undefined), '');
});

test('the breakdown: six categories in order, offers first, each with its share of all discounts', () => {
    assert.deepEqual(BREAKDOWN.map((b) => b.key), ['item_offers', 'rewards', 'order_offers', 'coupons', 'manual_order', 'manual_line']);
    const rows = breakdownRows({ item_offers: 1440, rewards: 99.5, order_offers: 300, coupons: 340, manual_order: 70.25, manual_line: 150, total: 2399.75 });
    assert.deepEqual(rows.map((r) => [r.key, r.amount, r.share, r.offer]), [
        ['item_offers', 1440, 60, true], ['rewards', 99.5, 4.1, true], ['order_offers', 300, 12.5, true],
        ['coupons', 340, 14.2, false], ['manual_order', 70.25, 2.9, false], ['manual_line', 150, 6.3, false],
    ]);
    assert.ok(rows.every((r) => r.label));
    assert.deepEqual(breakdownRows({ total: 0 }).map((r) => [r.amount, r.share]), Array(6).fill([0, 0]));
});

test('the share of orders with an offer', () => {
    assert.equal(shareText({ offerShare: 75, salesOrders: 4 }), '75% of 4 orders');
    assert.equal(shareText({ offerShare: 66.67, salesOrders: 3 }), '66.67% of 3 orders');
    assert.equal(shareText({ offerShare: 100, salesOrders: 1 }), '100% of 1 order');
    assert.equal(shareText({ offerShare: 0, salesOrders: 0 }), 'No orders in this period');
});

test('the period travels with every link: only a custom period carries its dates', () => {
    assert.deepEqual(periodQuery('this_month', { from: '2026-12-01', to: '2026-12-31' }), { period: 'this_month' });
    assert.deepEqual(periodQuery('custom', { from: '2026-11-01', to: '2026-11-30' }), { period: 'custom', from: '2026-11-01', to: '2026-11-30' });
    assert.equal(reportQuery('custom', { from: '2026-11-01', to: '2026-11-30' }), 'period=custom&from=2026-11-01&to=2026-11-30');
    assert.equal(reportQuery('today', null), 'period=today');
});

test('links: the orders page for every row; Edit only with offers.update and never for a deleted offer', () => {
    const can = (list) => (p) => list.includes(p);
    assert.deepEqual(offerLinks(can(['reports.read']), { status: 'active' }), { orders: true, edit: false });
    assert.deepEqual(offerLinks(can(['reports.read', 'offers.update']), { status: 'inactive' }), { orders: true, edit: true });
    assert.deepEqual(offerLinks(can(['reports.read', 'offers.update']), { status: 'deleted' }), { orders: true, edit: false });
});

test('the orders page line: the range shown, nothing at all, or a page past the end (then a link to the last page)', () => {
    assert.deepEqual(ordersPageInfo({ total: 30, from: 26, to: 30, current_page: 2 }), { text: '26-30 of 30', pastEnd: false });
    assert.deepEqual(ordersPageInfo({ total: 0, from: null, to: null, current_page: 1 }), { text: 'No order used this offer in this period', pastEnd: false });
    assert.deepEqual(ordersPageInfo({ total: 3, from: null, to: null, current_page: 3 }), { text: 'Page 3 is past the end of this list of 3 orders', pastEnd: true });
    assert.deepEqual(ordersPageInfo({ total: 1, from: null, to: null, current_page: 2 }), { text: 'Page 2 is past the end of this list of 1 order', pastEnd: true });
    assert.equal(ordersPageInfo(undefined).pastEnd, false);
});
