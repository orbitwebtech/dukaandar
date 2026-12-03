// Offers P6: the Offer Report's helpers - money, labels, the tier line, the discount breakdown, the period in links and which
// links a member gets. The figures themselves come from the server (App\Support\OfferReport); nothing is added up here except
// each category's share of the total.
import { TYPE_LABELS } from './offers.js';

/** Money as the other reports show it ("₹1,839.5"). */
export const formatMoney = (amount) => '₹' + Number(amount || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });

export const typeLabel = (type) => TYPE_LABELS[type] ?? type;

const STATUS_BADGES = {
    active: { label: 'Active', color: 'success' },
    inactive: { label: 'Inactive', color: 'gray' },
    deleted: { label: 'Deleted', color: 'danger' },
};

export const statusBadge = (status) => STATUS_BADGES[status] ?? { label: status, color: 'gray' };

/** Units discounted; an order-discount offer discounts no units ("—"). */
export const unitsText = (units) => (units === null || units === undefined ? '—' : Number(units).toLocaleString('en-IN'));

const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;

/** A quantity-tier offer's orders per tier reached: "3+ items: 1 order · 5+ items: 2 orders". */
export const tierText = (tiers) => (tiers ?? []).map((t) => `${t.min_qty}+ items: ${plural(t.orders, 'order')}`).join(' · ');

/** The discount categories, offers first (App\Support\OfferReport::BREAKDOWN). */
export const BREAKDOWN = [
    { key: 'item_offers', label: 'Item offers', offer: true },
    { key: 'rewards', label: 'Rewards at a special price', offer: true },
    { key: 'order_offers', label: 'Order discount offers', offer: true },
    { key: 'coupons', label: 'Coupons', offer: false },
    { key: 'manual_order', label: 'Manual order discounts', offer: false },
    { key: 'manual_line', label: 'Manual line discounts', offer: false },
];

/** Each category with its amount and its share of all discounts (%, one decimal). */
export function breakdownRows(breakdown = {}) {
    const total = Number(breakdown.total) || 0;
    return BREAKDOWN.map((b) => {
        const amount = Number(breakdown[b.key]) || 0;
        return { ...b, amount, share: total > 0 ? Math.round((amount / total) * 1000) / 10 : 0 };
    });
}

/** "75% of 4 orders" - the orders with an offer among the period's sales orders. */
export function shareText({ offerShare = 0, salesOrders = 0 } = {}) {
    if (!salesOrders) return 'No orders in this period';
    return `${Number(offerShare)}% of ${plural(salesOrders, 'order')}`;
}

/** The period for a link: only a custom period carries its dates. */
export function periodQuery(period, dateRange) {
    return period === 'custom' && dateRange ? { period, from: dateRange.from, to: dateRange.to } : { period };
}

export const reportQuery = (period, dateRange) => new URLSearchParams(periodQuery(period, dateRange)).toString();

/**
 * The orders page's list line ("26-30 of 30"), and whether the page asked for is past the last one - a bookmark, or orders
 * cancelled since the page links were made: then there is nothing to count from or to, and the page links to the last page.
 */
export function ordersPageInfo(orders = {}) {
    const total = Number(orders.total) || 0;
    if (!total) return { text: 'No order used this offer in this period', pastEnd: false };
    if (orders.from === null || orders.from === undefined) {
        return { text: `Page ${orders.current_page} is past the end of this list of ${plural(total, 'order')}`, pastEnd: true };
    }
    return { text: `${orders.from}-${orders.to} of ${total}`, pastEnd: false };
}

/** A row's links: its orders page always (reports.read); Edit only with offers.update, and never for a deleted offer. */
export function offerLinks(can, row) {
    return { orders: true, edit: can('offers.update') && row.status !== 'deleted' };
}
