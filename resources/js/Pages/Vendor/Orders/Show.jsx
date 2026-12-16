import { Head, Link, router } from '@inertiajs/react';
import { useState, useRef, useEffect } from 'react';
import VendorLayout from '@/Layouts/VendorLayout';
import WaStatusLine, { useWhatsappStatusRefresh } from '@/Components/WhatsappStatusLine';
import SkuTag from '@/Components/SkuTag';
import { useStorePath, useCan } from '@/lib/storePath';
import { waLink, normalizePhone } from '@/lib/whatsapp';
import Card, { CardHeader } from '@/Components/Card';
import Badge from '@/Components/Badge';
import Button from '@/Components/Button';
import Modal from '@/Components/Modal';
import { statusOptions, statusChangeConfirmation } from '@/lib/orderStatus';
import {
    MessageCircle, Star, ExternalLink, Phone, User,
    FileText, ChevronDown, Download, Send, ArrowLeft, CheckCircle, Pencil, Trash2, Sparkles,
} from 'lucide-react';

const statusBadgeColor = { confirmed: 'blue', delivered: 'success', cancelled: 'danger', draft: 'gray' };
const paymentBadgeColor = { paid: 'success', pending: 'warning', partial: 'blue' };
const formatCurrency = (v) => '₹' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
const capitalize = (s) => s ? s.charAt(0).toUpperCase() + s.slice(1) : '—';
// Offers Phase 3 (Q15): what each offer applied to the order did (order_offers.kind)
const offerKindLabel = { item: 'Item offer', order: 'Order discount', reward: 'Special price' };
const cleanPhone = normalizePhone;

/** The XSRF token Laravel keeps in its cookie (for the review box's JSON requests). */
const xsrfToken = () => {
    try {
        return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '');
    } catch {
        return '';
    }
};

export default function Show({ order, settings = {}, invoiceLink = '', activeCoupons = [], orderVersion = null, allowedStatuses = null, whatsapp = null, reviewDraft = null, reviewSuggestBlocked = null }) {
    const url = useStorePath();
    const can = useCan();
    const [showReviewModal, setShowReviewModal] = useState(false);
    const [reviewSaving, setReviewSaving] = useState(false); // Customers FA-L8: "Mark as reviewed" is disabled while its request runs
    const [showInvoicePanel, setShowInvoicePanel] = useState(false);
    // M5: the status picked in the dropdown, waiting for the confirmation box (nothing is saved before Confirm)
    const [pendingStatus, setPendingStatus] = useState(null);
    // C2: the order keeps showing a deleted customer, but their review / coupon actions are hidden
    const customerDeleted = !!order.customer?.deleted_at;

    const handleDelete = () => {
        if (!window.confirm(`Delete order #${order.order_number}? This will revert stock and release any coupon. This cannot be undone.`)) return;
        router.delete(url(`/orders/${order.id}`));
    };

    const subtotal = Number(order.subtotal || 0);
    const discountAmount = Number(order.discount_amount || 0);
    const taxTotal = Number(order.tax_total || 0);
    const shippingCost = Number(order.shipping_cost || 0);
    const pricesIncludeTax = !!order.prices_include_tax;
    const grandTotal = Number(order.total || 0);
    // Offers Phase 3: the order-discount offer (an amount of its own, never with a coupon / manual discount), the offers applied
    // (names, kinds, savings - their terms never come to the page) and what they saved in all (their rows add up to the lines'
    // offer discounts plus the order-discount offer). An order without offers has none: nothing below shows.
    const offerDiscount = Number(order.offer_discount_amount || 0);
    const orderOffers = order.order_offers ?? [];
    const orderDiscountOffer = orderOffers.find((offer) => offer.kind === 'order');
    const offersSaved = orderOffers.reduce((paise, offer) => paise + Math.round(Number(offer.discount_amount || 0) * 100), 0) / 100;

    // ---- WhatsApp message builder ----
    const firstCouponCode = activeCoupons[0]?.code || '';
    const buildInvoiceMessage = () => {
        let template = settings.whatsapp_template ||
            'Hello [CustomerName],\n\nThank you for your purchase from [ShopName].\n\nYou can find your Invoice on below Link: [InvoiceLink]';

        // If no coupon is available, drop any line that references [CouponCode]
        if (!firstCouponCode) {
            template = template
                .split('\n')
                .filter((line) => !line.includes('[CouponCode]'))
                .join('\n');
        }

        return template
            .replace(/\[CustomerName\]/g, order.customer?.name || '')
            .replace(/\[OrderID\]/g, `#${order.order_number}`)
            .replace(/\[Total\]/g, formatCurrency(grandTotal))
            .replace(/\[ShopName\]/g, settings.shop_name || '')
            .replace(/\[InvoiceLink\]/g, invoiceLink || '')
            .replace(/\[CouponCode\]/g, firstCouponCode);
    };

    const buildCouponMessage = (coupon) => {
        const expiresFmt = coupon.expires_at
            ? new Date(coupon.expires_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })
            : '';
        const lines = [
            `Hi ${order.customer?.name || ''}, here's a coupon for you from ${settings.shop_name || ''}!`,
            ``,
            `Code: ${coupon.code}`,
            `${coupon.discount} off${coupon.name ? ` (${coupon.name})` : ''}`,
        ];
        if (expiresFmt) lines.push(`Valid until ${expiresFmt}`);
        return lines.join('\n');
    };

    const sendCouponWhatsApp = (coupon) => {
        if (!order.customer?.whatsapp) return;
        window.open(waLink(order.customer.whatsapp, buildCouponMessage(coupon)), '_blank');
    };

    // ---- Step 1: Download PDF ----
    const handleDownloadPdf = () => {
        window.open(url(`/orders/${order.id}/invoice-pdf?download=1`), '_blank');
    };

    // ---- Step 2: Send message on WhatsApp ----
    const handleSendWhatsApp = () => {
        if (!order.customer?.whatsapp) return;
        window.open(waLink(order.customer.whatsapp, buildInvoiceMessage()), '_blank');

        // Mark as sent. The review box no longer opens by itself afterwards (bug report 2026-12-16: it popped up when the
        // shop came back from the WhatsApp tab) - "Send review request on WhatsApp" in the review card opens it.
        router.post(url(`/orders/${order.id}/send-invoice`), {}, { preserveState: true, preserveScroll: true });
    };

    // ---- Send via WhatsApp ----
    // On mobile (Android/iOS) where WhatsApp is in the share sheet, use Web Share with the PDF.
    // On desktop, go straight to wa.me — the message includes [InvoiceLink] so customer gets the PDF link.
    const isMobile = typeof navigator !== 'undefined' && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);

    const handleSharePdf = async () => {
        if (!isMobile) {
            handleSendWhatsApp();
            return;
        }
        try {
            const response = await fetch(url(`/orders/${order.id}/invoice-pdf?download=1`));
            const blob = await response.blob();
            const file = new File([blob], `Invoice-${order.order_number}.pdf`, { type: 'application/pdf' });

            if (navigator.canShare && navigator.canShare({ files: [file] })) {
                await navigator.share({
                    title: `Invoice ${order.order_number}`,
                    text: buildInvoiceMessage(),
                    files: [file],
                });
                // mark as sent; no review box by itself (as on desktop, 2026-12-16)
                router.post(url(`/orders/${order.id}/send-invoice`), {}, { preserveState: true, preserveScroll: true });
            } else {
                handleSendWhatsApp();
            }
        } catch (err) {
            handleSendWhatsApp();
        }
    };

    // ---- WhatsApp W2: send from the store's connected number (Cloud API) ----
    // whatsapp is null when the store hasn't connected WhatsApp: the buttons above keep opening WhatsApp on this device.
    // Approved 2026-12-15: a CONNECTED store never opens WhatsApp on this device - "Send on WhatsApp" sends the PDF from
    // the connected number at once (the card shows the exact approved message) and stays disabled, with the reason, until
    // it can go (a customer number, the template approved by Meta, orders.update - the route's permission).
    const invoiceBlockedReason = !whatsapp ? null
        : !order.customer?.whatsapp ? 'This customer has no WhatsApp number.'
        : whatsapp.templates?.invoice !== 'APPROVED' ? 'Meta has not approved the invoice message yet. You can send it once it is approved.'
        : !can('orders.update') ? 'You need permission to update orders to send it.'
        : null;
    const canSendInvoice = !!whatsapp && !invoiceBlockedReason;
    const waInvoice = whatsapp?.invoice ?? null;
    const [waSending, setWaSending] = useState(false);
    // W3 + review preview (approved 2026-12-15): a CONNECTED store never opens WhatsApp on this device for the review
    // request - its review box shows the exact approved message and sends it from the connected number only on "Send".
    // Send stays disabled, with the reason, until it can go: a customer number, the shop's Google review link
    // (reviewPreview is null without it), the template approved by Meta, customers.update (the route's permission).
    // A store that hasn't connected keeps the options that open WhatsApp here.
    // (reviewBlockedReason is below the review suggestion: which template must be approved depends on the suggestion)
    const waReview = whatsapp?.review ?? null;
    const [waReviewSending, setWaReviewSending] = useState(false);

    // ---- Review suggestion (approved 2026-12-16; written by Google Gemini, no fallback - the button is disabled when it can't) ----
    // "Suggest a review" writes a short review from what the customer bought; the shop can change it, "Try another" or
    // remove it. With a suggestion, the review itself is in the message, with its page (copy the review, then open Google)
    // instead of the Google link - a connected store sends the "review with text" template (2026-12-16, option A: "Remove"
    // sends the link-only template), the wa.me message carries the text too. reviewText null = no suggestion in this
    // message. The link stays the same for the order.
    const canSuggestReview = can('customers.update') && !customerDeleted && !!settings.google_review_link && !!order.customer;
    const [reviewText, setReviewText] = useState(reviewDraft?.text ?? null);
    const [reviewUrl, setReviewUrl] = useState(reviewDraft?.url ?? null);
    // the message with the suggestion, "{{4}}" where the review goes (filled in below as it is typed)
    const [reviewTextPreview, setReviewTextPreview] = useState(whatsapp?.reviewTextPreview ?? null);
    const [reviewBusy, setReviewBusy] = useState(false);
    const [reviewError, setReviewError] = useState(null);
    // Gemini (2026-12-16): why "Suggest a review" / "Try another" are disabled - not set up, paused after a failure, the
    // shop's daily limit. A failure here pauses it for retry_after seconds (the server keeps the same pause).
    const [suggestBlocked, setSuggestBlocked] = useState(reviewSuggestBlocked);
    useEffect(() => {
        if (!suggestBlocked?.retryAfter) return undefined;
        const timer = setTimeout(() => setSuggestBlocked(null), suggestBlocked.retryAfter * 1000);
        return () => clearTimeout(timer);
    }, [suggestBlocked]);
    const withSuggestion = reviewText !== null && !!reviewUrl;
    const suggestionEmpty = reviewText !== null && reviewText.trim() === '';
    // the template value is one line (Meta refuses new lines in it) - shown exactly as it is sent
    const reviewMessagePreview = (withSuggestion && reviewTextPreview)
        ? reviewTextPreview.split('{{4}}').join(reviewText.replace(/\s+/g, ' ').trim())
        : whatsapp?.reviewPreview || '—';

    const reviewBlockedReason = !whatsapp ? null
        : !order.customer?.whatsapp ? 'This customer has no WhatsApp number.'
        : customerDeleted ? 'This customer has been deleted.'
        : !whatsapp.reviewPreview ? 'Add your Google review link in Settings → Shop Profile first.'
        : withSuggestion && whatsapp.templates?.review_text !== 'APPROVED'
            ? 'Meta has not approved the review message with the suggested review yet. You can send it once it is approved, or remove the suggestion.'
        : !withSuggestion && whatsapp.templates?.review !== 'APPROVED' ? 'Meta has not approved the review message yet. You can send it once it is approved.'
        : !can('customers.update') ? 'You need permission to update customers to send it.'
        : null;
    const canSendReview = !!whatsapp && !reviewBlockedReason;

    const reviewDraftRequest = async (method, path, body) => {
        setReviewBusy(true);
        setReviewError(null);
        try {
            const res = await fetch(url(path), {
                method,
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: body ? JSON.stringify(body) : undefined,
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok && json?.suggest_unavailable) {
                setSuggestBlocked(json.retry_after ? { message: json.message, retryAfter: json.retry_after } : json.message);
                return null;
            }
            if (!res.ok) {
                setReviewError(res.status === 403 ? 'You need permission to update customers to do this.'
                    : json?.errors?.review_text?.[0] || json?.message || 'Something went wrong. Try again.');
                return null;
            }
            setReviewUrl(json.url);
            setReviewTextPreview(json.preview ?? null);
            return json;
        } catch {
            setReviewError('Could not reach the server. Check your connection and try again.');
            return null;
        } finally {
            setReviewBusy(false);
        }
    };

    const suggestReview = async () => {
        const json = await reviewDraftRequest('POST', `/orders/${order.id}/review-draft/suggest`);
        if (json) setReviewText(json.text);
    };

    const suggestionBoxProps = {
        text: reviewText,
        setText: setReviewText,
        busy: reviewBusy,
        error: reviewError,
        openedAt: reviewDraft?.opened_at ?? null,
        blockedReason: typeof suggestBlocked === 'string' ? suggestBlocked : suggestBlocked?.message ?? null,
        onSuggest: suggestReview,
        onRemove: () => { setReviewText(null); setReviewError(null); },
    };

    const sendReviewFromNumber = () => {
        if (!order.customer?.whatsapp || suggestionEmpty) return;
        setReviewError(null);
        router.post(url(`/orders/${order.id}/whatsapp/review`), reviewText !== null ? { review_text: reviewText } : {}, {
            preserveScroll: true,
            preserveState: true, // a refused send keeps the box open with what was typed
            onStart: () => setWaReviewSending(true),
            onFinish: () => setWaReviewSending(false),
            onError: (errors) => setReviewError(errors.review_text || Object.values(errors)[0] || null),
            onSuccess: (page) => { if (!page.props.flash?.error) setShowReviewModal(false); },
        });
    };

    const sendInvoiceFromNumber = () => {
        if (!order.customer?.whatsapp) return;
        router.post(url(`/orders/${order.id}/whatsapp/invoice`), {}, {
            preserveScroll: true,
            onStart: () => setWaSending(true),
            onFinish: () => setWaSending(false),
            onSuccess: (page) => {
                if (!page.props.flash?.error && settings.google_review_link) setShowReviewModal(true);
            },
        });
    };

    // W4: a coupon from the connected number - needs the approved coupon template and coupons.update + customers.read (the
    // route's permissions, like "Issue Coupon"). Approved 2026-12-15: a CONNECTED store never opens WhatsApp on this device
    // - the button stays disabled, with the reason, until it can go; a store that hasn't connected keeps opening WhatsApp here.
    const couponBlockedReason = !whatsapp ? null
        : !order.customer?.whatsapp ? 'This customer has no WhatsApp number.'
        : whatsapp.templates?.coupon !== 'APPROVED' ? 'Meta has not approved the coupon message yet. You can send coupons once it is approved.'
        : !(can('coupons.update') && can('customers.read')) ? 'You need permission to issue coupons to send them.'
        : null;
    const canSendCoupon = !!whatsapp && !couponBlockedReason;
    const waCouponMessages = whatsapp?.coupons?.messages ?? {};
    const [waCouponSending, setWaCouponSending] = useState(null); // the issuance id being sent

    const sendCouponFromNumber = (coupon) => {
        if (!order.customer?.whatsapp) return;
        router.post(url(`/customers/${order.customer.id}/coupons/${coupon.id}/whatsapp`), {}, {
            preserveScroll: true,
            onStart: () => setWaCouponSending(coupon.id),
            onFinish: () => setWaCouponSending(null),
        });
    };

    // Delivery status arrives from Meta's webhook: the WhatsApp panel is refreshed for a minute while a message is on its way
    useWhatsappStatusRefresh([waInvoice, waReview, ...Object.values(waCouponMessages)]);

    // ---- Google review ----
    // the review suggestion's page when the box has one, else the Google review link
    const reviewLink = () => (withSuggestion ? reviewUrl : settings.google_review_link || '');

    const buildReviewMessage = () => {
        const link = reviewLink();
        const tpl = settings.review_text;
        if (!tpl) return link;
        return tpl
            .replace(/\[CustomerName\]/g, order.customer?.name || '')
            .replace(/\[ShopName\]/g, settings.shop_name || '')
            .replace(/\[ReviewLink\]/g, link);
    };

    // 2026-12-16: the suggested review itself goes in the wa.me message too (as typed - wa.me keeps new lines)
    const suggestionLines = () => `Here is a short review you can use or change:\n\n"${reviewText.trim()}"`;

    const sendReview = (withText) => {
        if (!order.customer?.whatsapp || !settings.google_review_link || suggestionEmpty) return;
        const msg = !withSuggestion ? (withText ? buildReviewMessage() : reviewLink())
            : withText ? `${buildReviewMessage()}\n\n${suggestionLines()}`
            : `${suggestionLines()}\n\nCopy it and post it here: ${reviewUrl}`;
        // WhatsApp opens first (a browser blocks a window opened after waiting for the server); the page's link is already
        // known, and the text as the shop left it is saved straight after - long before the customer can open it
        window.open(waLink(order.customer.whatsapp, msg), '_blank');
        if (withSuggestion) reviewDraftRequest('PUT', `/orders/${order.id}/review-draft`, { review_text: reviewText });
        setShowReviewModal(false);
    };

    // ---- Status updates ----
    // M3: each change also sends the version of the order this page shows (the same props as the shown status, payment and
    // notes): refused if someone changed the order since; the page then shows the latest order and its version
    // M5: a new status is only saved after the confirmation box (the dropdown keeps showing the saved status meanwhile);
    // the payment dropdown below still saves at once (user decision)
    const handleStatusChange = (newStatus) => {
        if (newStatus === order.status) return;
        setPendingStatus(newStatus);
    };

    const confirmStatusChange = () => {
        const newStatus = pendingStatus;
        if (!newStatus) return; // a second click while the box fades out
        setPendingStatus(null);
        router.patch(url(`/orders/${order.id}/quick`), {
            status: newStatus, payment_status: order.payment_status,
            payment_method: order.payment_method, notes: order.notes,
            order_version: orderVersion,
        }, { preserveState: true });
    };

    const statusConfirmation = pendingStatus ? statusChangeConfirmation({
        orderNumber: order.order_number,
        from: order.status,
        to: pendingStatus,
        itemCount: (order.items ?? []).reduce((sum, item) => sum + (Number(item.qty) || 0), 0),
        couponCode: order.coupon_code ?? '',
        paymentStatus: order.payment_status,
    }) : null;
    // keeps the box's text while it fades out after Confirm / Cancel
    const lastStatusConfirmation = useRef(null);
    if (statusConfirmation) lastStatusConfirmation.current = { ...statusConfirmation, to: pendingStatus };
    const shownStatusConfirmation = lastStatusConfirmation.current;

    const handlePaymentStatusChange = (val) => {
        router.patch(url(`/orders/${order.id}/quick`), {
            status: order.status, payment_status: val,
            payment_method: order.payment_method, notes: order.notes,
            order_version: orderVersion,
        }, { preserveState: true });
    };

    const variantLabel = (item) => {
        if (!item.variant?.attributes) return null;
        const a = item.variant.attributes;
        return typeof a === 'object' ? Object.entries(a).map(([k, v]) => `${k}: ${v}`).join(', ') : String(a);
    };

    return (
        <VendorLayout title={`Order #${order.order_number}`}>
            <Head title={`Order #${order.order_number}`} />

            <div className="max-w-4xl space-y-5">

                {/* ── Back link ── */}
                <Link href={url('/orders')} className="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700 transition">
                    <ArrowLeft className="h-4 w-4" /> Back to Orders
                </Link>

                {/* ── Status bar ── */}
                <div className="flex flex-wrap items-center gap-3">
                    <div className="relative">
                        <select value={order.status} onChange={(e) => handleStatusChange(e.target.value)}
                            className="appearance-none rounded-lg border border-gray-300 bg-white pl-3 pr-8 py-2.5 text-sm font-medium text-gray-700 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition cursor-pointer">
                            {/* M5: statuses this order can't change to are greyed out (not hidden) */}
                            {statusOptions(allowedStatuses).map((option) => (
                                <option key={option.value} value={option.value} disabled={option.disabled}>{option.label}</option>
                            ))}
                        </select>
                        <ChevronDown className="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" />
                    </div>
                    <div className="relative">
                        <select value={order.payment_status} onChange={(e) => handlePaymentStatusChange(e.target.value)}
                            className="appearance-none rounded-lg border border-gray-300 bg-white pl-3 pr-8 py-2.5 text-sm font-medium text-gray-700 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition cursor-pointer">
                            <option value="paid">Paid</option>
                            <option value="pending">Pending</option>
                            <option value="partial">Partial</option>
                        </select>
                        <ChevronDown className="pointer-events-none absolute right-2 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400" />
                    </div>
                    {order.invoice_sent && <Badge color="success"><CheckCircle className="h-3 w-3 mr-1" /> Invoice Sent</Badge>}

                    <div className="ml-auto flex items-center gap-2">
                        <Link
                            href={url(`/orders/${order.id}/edit`)}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 transition"
                        >
                            <Pencil className="h-4 w-4" /> Edit Order
                        </Link>
                        {can('orders.delete') && (
                            <button
                                type="button"
                                onClick={handleDelete}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-red-200 bg-white px-3 py-2 text-sm font-medium text-red-600 hover:bg-red-50 transition"
                            >
                                <Trash2 className="h-4 w-4" /> Delete
                            </button>
                        )}
                    </div>
                </div>

                {/* ── Invoice & WhatsApp Section ── */}
                <Card className="border-emerald-200 bg-emerald-50/30">
                    <CardHeader
                        title="Invoice & WhatsApp"
                        subtitle="Download the invoice PDF and send it to the customer via WhatsApp"
                    />

                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        {/* Download PDF */}
                        <button
                            type="button"
                            onClick={handleDownloadPdf}
                            className="flex items-center gap-3 rounded-xl border-2 border-gray-200 bg-white p-4 hover:border-primary-300 hover:shadow-sm transition text-left"
                        >
                            <div className="flex-shrink-0 h-10 w-10 rounded-lg bg-red-50 flex items-center justify-center">
                                <FileText className="h-5 w-5 text-red-500" />
                            </div>
                            <div>
                                <p className="text-sm font-semibold text-gray-900">Download PDF</p>
                                <p className="text-xs text-gray-400">Save invoice to device</p>
                            </div>
                        </button>

                        {/* View in browser */}
                        <a
                            href={url(`/orders/${order.id}/invoice-pdf`)}
                            target="_blank"
                            className="flex items-center gap-3 rounded-xl border-2 border-gray-200 bg-white p-4 hover:border-primary-300 hover:shadow-sm transition text-left"
                        >
                            <div className="flex-shrink-0 h-10 w-10 rounded-lg bg-blue-50 flex items-center justify-center">
                                <ExternalLink className="h-5 w-5 text-blue-500" />
                            </div>
                            <div>
                                <p className="text-sm font-semibold text-gray-900">View Invoice</p>
                                <p className="text-xs text-gray-400">Open in browser</p>
                            </div>
                        </a>

                        {/* Share on WhatsApp: a connected store only from its number (W2), else with PDF on mobile / link on desktop */}
                        <button
                            type="button"
                            onClick={whatsapp ? sendInvoiceFromNumber : handleSharePdf}
                            disabled={!order.customer?.whatsapp || waSending || (!!whatsapp && !canSendInvoice)}
                            className="flex items-center gap-3 rounded-xl border-2 border-emerald-300 bg-emerald-50 p-4 hover:border-emerald-400 hover:shadow-sm transition text-left disabled:opacity-50 disabled:cursor-not-allowed"
                        >
                            <div className="flex-shrink-0 h-10 w-10 rounded-lg bg-emerald-100 flex items-center justify-center">
                                <Send className="h-5 w-5 text-emerald-600" />
                            </div>
                            <div>
                                <p className="text-sm font-semibold text-emerald-800">{waSending ? 'Sending…' : 'Send on WhatsApp'}</p>
                                <p className="text-xs text-emerald-600">
                                    {whatsapp
                                        ? `Sends the PDF from ${whatsapp.number || 'your WhatsApp number'}`
                                        : (isMobile ? 'Share PDF + message' : 'Opens WhatsApp with message + invoice link')}
                                </p>
                            </div>
                        </button>
                    </div>

                    {/* WhatsApp W2: the latest invoice sent from the connected number */}
                    <WaStatusLine message={waInvoice} className="mt-3" />
                    {invoiceBlockedReason && <p className="mt-3 text-xs text-amber-700">{invoiceBlockedReason}</p>}

                    {/* WhatsApp message preview: a connected store's approved message, else the shop's own wording */}
                    <div className="mt-4 rounded-lg bg-white border border-gray-200 p-3">
                        <p className="text-xs font-medium text-gray-400 uppercase tracking-wider mb-1.5">WhatsApp Message Preview</p>
                        <p className="text-sm text-gray-700 whitespace-pre-wrap">{whatsapp ? whatsapp.invoicePreview : buildInvoiceMessage()}</p>
                        {whatsapp && <p className="mt-1.5 text-xs text-gray-400">The invoice PDF is attached to the message.</p>}
                    </div>
                </Card>

                {/* ── Review Reminder ── */}
                {order.status === 'delivered' && settings.google_review_link && !order.customer?.reviewed_at && !customerDeleted && (
                    <Card className="border-amber-200 bg-amber-50/40">
                        <div className="flex items-start gap-4">
                            <div className="flex-shrink-0 h-10 w-10 rounded-full bg-amber-100 flex items-center justify-center">
                                <Star className="h-5 w-5 text-amber-600" />
                            </div>
                            <div className="flex-1 min-w-0">
                                <h3 className="font-semibold text-gray-900 text-sm">Ask {order.customer?.name || 'this customer'} for a Google review</h3>
                                <p className="text-xs text-gray-500 mt-0.5">
                                    {can('customers.update')
                                        ? `Send the review link via WhatsApp, then tap "Mark as reviewed" once they've left a review.`
                                        : 'Send the review link via WhatsApp.'}
                                </p>
                                <div className="flex flex-wrap gap-2 mt-3">
                                    {/* review suggestion (2026-12-16): every store opens the box first - it holds "Suggest a
                                        review"; a store that hasn't connected still sends by opening WhatsApp from there */}
                                    <button
                                        onClick={() => setShowReviewModal(true)}
                                        disabled={!order.customer?.whatsapp || waReviewSending}
                                        title="Shows the message before it is sent"
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-medium text-white hover:bg-emerald-700 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                    >
                                        <Send className="h-4 w-4" /> {waReviewSending ? 'Sending…' : 'Send review request on WhatsApp'}
                                    </button>
                                    {/* Customers audit follow-up (approved 2026-12-07): the button needs customers.update, like the
                                        route it calls (the server still checks it) */}
                                    {can('customers.update') && (
                                        <button
                                            // Customers FA-L8: always "mark" - the server sets it, so a double-click or a
                                            // page opened before someone else marked the customer never clears the mark
                                            onClick={() => router.post(url(`/customers/${order.customer.id}/toggle-reviewed`), { reviewed: true }, {
                                                preserveScroll: true,
                                                onStart: () => setReviewSaving(true),
                                                onFinish: () => setReviewSaving(false),
                                            })}
                                            disabled={reviewSaving}
                                            className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            <CheckCircle className="h-4 w-4" /> Mark as reviewed
                                        </button>
                                    )}
                                </div>
                                <WaStatusLine message={waReview} className="mt-2" />
                            </div>
                        </div>
                    </Card>
                )}

                {/* ── Active Coupons for Customer (for FUTURE orders) ── */}
                {activeCoupons.length > 0 && !customerDeleted && (
                    <Card>
                        <CardHeader
                            title="Coupons issued to this customer"
                            subtitle={`For ${order.customer?.name || 'this customer'}'s next order — not applied to this one. To apply a coupon to the current order, enter the code when creating the order.`}
                        />
                        <div className="space-y-2">
                            {activeCoupons.map((c) => {
                                const minVal = Number(c.min_order_value || 0);
                                const meetsMin = grandTotal >= minVal;
                                return (
                                    <div key={c.id} className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50/40 p-3">
                                        <div className="flex-1">
                                            <div className="flex items-baseline gap-2 flex-wrap">
                                                <span className="font-mono font-semibold text-amber-800 text-base">{c.code}</span>
                                                <span className="text-sm text-gray-700">{c.discount} off</span>
                                                {c.name && <span className="text-xs text-gray-500">— {c.name}</span>}
                                            </div>
                                            <p className="text-xs text-gray-500 mt-0.5">
                                                {minVal > 0 && (
                                                    <span className={meetsMin ? 'text-emerald-700' : 'text-gray-500'}>
                                                        Min order {formatCurrency(minVal)}
                                                        {!meetsMin && ` (needs ${formatCurrency(minVal - grandTotal)} more)`}
                                                    </span>
                                                )}
                                                {minVal > 0 && ' · '}
                                                Expires {c.expires_at ? new Date(c.expires_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'}
                                            </p>
                                            {/* W4: the latest time this coupon was sent from the connected number */}
                                            <WaStatusLine message={waCouponMessages[c.id]} className="mt-1" />
                                        </div>
                                        <button
                                            onClick={() => (whatsapp ? sendCouponFromNumber(c) : sendCouponWhatsApp(c))}
                                            disabled={!order.customer?.whatsapp || waCouponSending === c.id || (!!whatsapp && !canSendCoupon)}
                                            title={canSendCoupon
                                                ? (whatsapp.coupons?.previews?.[c.id] || `Sends from ${whatsapp.number || 'your WhatsApp number'}`)
                                                : undefined}
                                            className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-2 text-sm font-medium text-white hover:bg-emerald-700 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                        >
                                            <Send className="h-4 w-4" /> {waCouponSending === c.id ? 'Sending…' : 'Send on WhatsApp'}
                                        </button>
                                    </div>
                                );
                            })}
                        </div>
                        {couponBlockedReason && <p className="mt-3 text-xs text-amber-700">{couponBlockedReason}</p>}
                    </Card>
                )}

                {/* ── Order Info ── */}
                <Card>
                    <CardHeader title="Order Details" />
                    <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                        <div>
                            <p className="text-xs font-medium text-gray-500 uppercase tracking-wide">Order #</p>
                            <p className="mt-1 text-sm font-semibold text-gray-900">#{order.order_number}</p>
                        </div>
                        <div>
                            <p className="text-xs font-medium text-gray-500 uppercase tracking-wide">Date</p>
                            <p className="mt-1 text-sm text-gray-900">
                                {order.order_date ? new Date(order.order_date).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'}
                            </p>
                        </div>
                        <div>
                            <p className="text-xs font-medium text-gray-500 uppercase tracking-wide">Salesperson</p>
                            <p className="mt-1 text-sm text-gray-900">{order.sales_person?.name || '—'}</p>
                        </div>
                        <div>
                            <p className="text-xs font-medium text-gray-500 uppercase tracking-wide">Status</p>
                            <div className="mt-1"><Badge color={statusBadgeColor[order.status] || 'gray'}>{capitalize(order.status)}</Badge></div>
                        </div>
                        <div>
                            <p className="text-xs font-medium text-gray-500 uppercase tracking-wide">Payment</p>
                            <div className="mt-1 flex items-center gap-2">
                                <Badge color={paymentBadgeColor[order.payment_status] || 'gray'}>{capitalize(order.payment_status)}</Badge>
                                <span className="text-xs text-gray-400">via {capitalize(order.payment_method)}</span>
                            </div>
                        </div>
                        {order.coupon_code && (
                            <div>
                                <p className="text-xs font-medium text-gray-500 uppercase tracking-wide">Coupon</p>
                                <p className="mt-1 text-sm font-mono font-semibold text-primary-700">{order.coupon_code}</p>
                            </div>
                        )}
                    </div>
                </Card>

                {/* ── Customer ── */}
                <Card>
                    <CardHeader title="Customer" />
                    <div className="flex items-start gap-4">
                        <div className="flex-shrink-0 h-10 w-10 rounded-full bg-primary-50 flex items-center justify-center">
                            <User className="h-5 w-5 text-primary-500" />
                        </div>
                        <div className="flex-1 min-w-0">
                            <p className="text-sm font-semibold text-gray-900">
                                {order.customer?.name || '—'}
                                {customerDeleted && <Badge color="gray" className="ml-2">Deleted customer</Badge>}
                            </p>
                            {order.customer?.whatsapp && (
                                <div className="mt-1 flex items-center gap-2">
                                    <Phone className="h-3.5 w-3.5 text-gray-400" />
                                    <span className="text-sm text-gray-600">{order.customer.whatsapp}</span>
                                    <a href={waLink(order.customer.whatsapp)} target="_blank" rel="noopener noreferrer"
                                        className="inline-flex items-center gap-1 rounded-md bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 hover:bg-emerald-100 transition">
                                        <MessageCircle className="h-3 w-3" /> Open WhatsApp
                                    </a>
                                </div>
                            )}
                        </div>
                    </div>
                </Card>

                {/* ── Items ── */}
                <Card padding={false}>
                    <div className="p-6 pb-4">
                        <CardHeader title="Order Items" className="mb-0" />
                    </div>
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-gray-100">
                            <thead>
                                <tr className="bg-gray-50/60">
                                    <th className="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Product</th>
                                    <th className="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Qty</th>
                                    <th className="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Unit Price</th>
                                    <th className="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Discount</th>
                                    <th className="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Line Total</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 bg-white">
                                {(order.items || []).map((item) => {
                                    // Offers Phase 3: the line's discount is its manual discount plus its offer discount (a line has
                                    // at most one of them), green when an offer took it off
                                    const offerAmount = Number(item.offer_discount_amount || 0);
                                    const lineDiscount = Number(item.line_discount_amount || 0) + offerAmount;
                                    return (
                                        <tr key={item.id} className="hover:bg-gray-50 transition-colors">
                                            <td className="px-6 py-3.5">
                                                <p className="text-sm font-medium text-gray-900">
                                                    {item.product?.name || '—'}<SkuTag sku={item.product?.sku} />
                                                    {item.is_reward && <Badge color="success" className="ml-2">Reward</Badge>}
                                                </p>
                                                {variantLabel(item) && <p className="text-xs text-gray-400 mt-0.5">{variantLabel(item)}<SkuTag sku={item.variant?.sku} /></p>}
                                                {item.offer_label && <p className="text-xs text-emerald-700 mt-0.5">{item.offer_label}</p>}
                                            </td>
                                            <td className="px-6 py-3.5 text-right text-sm text-gray-700">{item.qty}</td>
                                            <td className="px-6 py-3.5 text-right text-sm text-gray-700">{formatCurrency(item.unit_price)}</td>
                                            <td className={`px-6 py-3.5 text-right text-sm ${offerAmount > 0 ? 'text-emerald-600' : 'text-gray-500'}`}>
                                                {lineDiscount > 0 ? <>-{formatCurrency(lineDiscount)}</> : '—'}
                                            </td>
                                            <td className="px-6 py-3.5 text-right text-sm font-semibold text-gray-900">{formatCurrency(item.line_total)}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>

                    <div className="border-t border-gray-100 px-6 py-4">
                        <div className="ml-auto max-w-xs space-y-2">
                            <div className="flex justify-between text-sm text-gray-600">
                                <span>Subtotal</span>
                                <span className="font-medium text-gray-900">{formatCurrency(subtotal)}</span>
                            </div>
                            {discountAmount > 0 && (
                                <div className="flex justify-between text-sm text-gray-600">
                                    <span>Discount{order.discount_type === 'percent' ? ` (${order.discount_value}%)` : ''}</span>
                                    <span className="font-medium text-red-600">- {formatCurrency(discountAmount)}</span>
                                </div>
                            )}
                            {offerDiscount > 0 && (
                                <div className="flex justify-between text-sm text-gray-600">
                                    <span>Offer: {orderDiscountOffer?.name ?? ''}</span>
                                    <span className="font-medium text-emerald-600">- {formatCurrency(offerDiscount)}</span>
                                </div>
                            )}
                            {taxTotal > 0 && (
                                <div className="flex justify-between text-sm text-gray-600">
                                    <span>GST {pricesIncludeTax ? '(included)' : ''}</span>
                                    <span className="font-medium text-gray-900">{pricesIncludeTax ? '' : '+ '}{formatCurrency(taxTotal)}</span>
                                </div>
                            )}
                            {shippingCost > 0 && (
                                <div className="flex justify-between text-sm text-gray-600">
                                    <span>Shipping</span>
                                    <span className="font-medium text-gray-900">+ {formatCurrency(shippingCost)}</span>
                                </div>
                            )}
                            <div className="border-t border-gray-200 pt-2 flex justify-between">
                                <span className="font-semibold text-gray-900">Grand Total</span>
                                <span className="text-lg font-bold text-primary-700">{formatCurrency(grandTotal)}</span>
                            </div>
                            {offersSaved > 0 && (
                                <p className="text-right text-xs font-medium text-emerald-700">You saved {formatCurrency(offersSaved)} with offers</p>
                            )}
                        </div>
                    </div>

                    {/* Offers Phase 3: the offers applied to this order (name, what it did, saving) */}
                    {orderOffers.length > 0 && (
                        <div className="border-t border-gray-100 px-6 py-4">
                            <p className="mb-2 text-xs font-semibold text-gray-500 uppercase tracking-wider">Offers on this order</p>
                            <ul className="space-y-1.5">
                                {orderOffers.map((offer) => (
                                    <li key={offer.id} className="flex items-center justify-between gap-3 text-sm">
                                        <span className="flex min-w-0 flex-wrap items-center gap-2">
                                            <span className="font-medium text-gray-900">{offer.name}</span>
                                            <Badge color="success">{offerKindLabel[offer.kind] ?? offer.kind}</Badge>
                                        </span>
                                        <span className="flex-shrink-0 font-medium text-emerald-600">- {formatCurrency(offer.discount_amount)}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </Card>

                {/* ── Notes ── */}
                {order.notes && (
                    <Card>
                        <div className="flex items-start gap-3">
                            <FileText className="h-5 w-5 text-gray-400 mt-0.5 flex-shrink-0" />
                            <div>
                                <p className="text-sm font-semibold text-gray-700 mb-1">Notes</p>
                                <p className="text-sm text-gray-600 whitespace-pre-wrap">{order.notes}</p>
                            </div>
                        </div>
                    </Card>
                )}
            </div>

            {/* ── Google Review Modal ── a connected store: the preview of the approved message, sent only on "Send" (nothing
                opens on this device); a store that hasn't connected: the options that open WhatsApp here */}
            <Modal show={showReviewModal} onClose={() => setShowReviewModal(false)}
                title={whatsapp ? 'Send the review request?' : 'Google review moklava chhe?'} maxWidth={whatsapp || canSuggestReview ? 'md' : 'sm'}>
                {whatsapp ? (
                <div className="space-y-4 pt-1">
                    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                        <dt className="text-gray-500">To</dt>
                        <dd className="text-gray-900">{order.customer?.name || 'Customer'}{order.customer?.whatsapp ? ` · ${order.customer.whatsapp}` : ''}</dd>
                        <dt className="text-gray-500">From</dt>
                        <dd className="text-gray-900">{whatsapp.number || 'Your WhatsApp number'}</dd>
                    </dl>
                    {canSuggestReview && <ReviewSuggestionBox {...suggestionBoxProps} />}
                    <div className="rounded-lg border border-gray-200 bg-gray-50 p-3">
                        <p className="mb-1.5 text-xs font-medium uppercase tracking-wider text-gray-400">Message</p>
                        <p className="whitespace-pre-wrap break-words text-sm text-gray-700">{reviewMessagePreview}</p>
                    </div>
                    {reviewBlockedReason && <p className="text-xs text-amber-700">{reviewBlockedReason}</p>}
                    <WaStatusLine message={waReview} />
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" onClick={() => setShowReviewModal(false)}>Cancel</Button>
                        <Button type="button" onClick={sendReviewFromNumber} disabled={!canSendReview || waReviewSending || reviewBusy || suggestionEmpty}>
                            <Send className="h-4 w-4" /> {waReviewSending ? 'Sending…' : 'Send'}
                        </Button>
                    </div>
                </div>
                ) : (
                <div className="space-y-3 pt-1">
                    <p className="text-sm text-gray-500">
                        Share a Google review link with <span className="font-medium text-gray-700">{order.customer?.name || 'the customer'}</span> on WhatsApp.
                    </p>
                    {canSuggestReview && <ReviewSuggestionBox {...suggestionBoxProps} />}
                    <button type="button" onClick={() => sendReview(false)} disabled={reviewBusy || suggestionEmpty} className="flex w-full items-center gap-3 rounded-lg border border-gray-200 px-4 py-3 text-left hover:bg-gray-50 transition disabled:opacity-50 disabled:cursor-not-allowed">
                        <div className="flex-shrink-0 h-8 w-8 rounded-lg bg-blue-50 flex items-center justify-center"><ExternalLink className="h-4 w-4 text-blue-500" /></div>
                        <div><p className="text-sm font-medium text-gray-900">Share review link</p><p className="text-xs text-gray-400">{withSuggestion ? 'Send the suggested review and its link' : 'Send only the Google review URL'}</p></div>
                    </button>
                    <button type="button" onClick={() => sendReview(true)} disabled={reviewBusy || suggestionEmpty} className="flex w-full items-center gap-3 rounded-lg border border-gray-200 px-4 py-3 text-left hover:bg-gray-50 transition disabled:opacity-50 disabled:cursor-not-allowed">
                        <div className="flex-shrink-0 h-8 w-8 rounded-lg bg-amber-50 flex items-center justify-center"><Star className="h-4 w-4 text-amber-500" /></div>
                        <div><p className="text-sm font-medium text-gray-900">Share link + review text</p><p className="text-xs text-gray-400">Send with a pre-written review message</p></div>
                    </button>
                    <button type="button" onClick={() => setShowReviewModal(false)} className="w-full rounded-lg border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-500 hover:bg-gray-50 transition">
                        Not now
                    </button>
                </div>
                )}
            </Modal>

            {/* ── M5: confirm a change of status (what it will do); nothing is saved until Confirm ── */}
            <Modal show={pendingStatus !== null} onClose={() => setPendingStatus(null)} title={shownStatusConfirmation?.title ?? ''} maxWidth="md">
                <div className="space-y-4 pt-1">
                    <ul className="list-disc space-y-1.5 pl-5 text-sm text-gray-700">
                        {(shownStatusConfirmation?.effects ?? []).map((effect) => <li key={effect}>{effect}</li>)}
                    </ul>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" onClick={() => setPendingStatus(null)}>{shownStatusConfirmation?.cancelLabel}</Button>
                        <Button type="button" variant={shownStatusConfirmation?.to === 'cancelled' ? 'danger' : 'primary'} onClick={confirmStatusChange}>
                            {shownStatusConfirmation?.confirmLabel}
                        </Button>
                    </div>
                </div>
            </Modal>
        </VendorLayout>
    );
}

/** The longest suggested review (ReviewDraft::MAX_LENGTH - it is sent inside the WhatsApp message, max 1024 characters). */
const REVIEW_MAX_LENGTH = 500;

/**
 * Review suggestion (2026-12-16): the review box's "Suggested review" - "Suggest a review" (Gemini, from what the
 * customer bought), then the editable text with "Try another" and "Remove". text null = no suggestion in this message.
 */
function ReviewSuggestionBox({ text, setText, busy, error, openedAt, blockedReason, onSuggest, onRemove }) {
    return (
        <div className="rounded-lg border border-amber-200 bg-amber-50/50 p-3">
            <div className="flex items-center justify-between gap-2">
                <p className="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wider text-amber-700">
                    Suggested review <AiBadge />
                </p>
                {text !== null && (
                    <div className="flex gap-3 text-xs">
                        <button type="button" onClick={onSuggest} disabled={busy || !!blockedReason} title={blockedReason || undefined}
                            className="font-medium text-amber-700 hover:underline disabled:opacity-50 disabled:no-underline disabled:cursor-not-allowed">
                            {busy ? 'Writing…' : 'Try another'}
                        </button>
                        <button type="button" onClick={onRemove} disabled={busy} className="text-gray-500 hover:underline disabled:opacity-50">Remove</button>
                    </div>
                )}
            </div>
            {text === null ? (
                <>
                    <p className="mt-1 text-xs text-gray-600">
                        Give the customer a short review, written from what they bought, to copy and post on Google. They can change it before posting.
                    </p>
                    <button type="button" onClick={onSuggest} disabled={busy || !!blockedReason}
                        className="mt-2 inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-sm font-medium text-amber-800 hover:bg-amber-50 transition disabled:opacity-50 disabled:cursor-not-allowed">
                        <Sparkles className="h-4 w-4" /> {busy ? 'Writing…' : 'Suggest a review'} <AiBadge />
                    </button>
                </>
            ) : (
                <>
                    <textarea value={text} onChange={(e) => setText(e.target.value)} rows={4} maxLength={REVIEW_MAX_LENGTH} aria-label="Suggested review"
                        className="mt-2 w-full rounded-lg border border-gray-300 bg-white p-2 text-sm text-gray-800 focus:border-amber-400 focus:outline-none focus:ring-2 focus:ring-amber-100" />
                    <p className="mt-1 text-xs text-gray-500">
                        The review is in the message, with a link to a page where the customer copies it and opens your Google review page.
                        {openedAt ? ' The customer has opened it.' : ''}
                    </p>
                </>
            )}
            {blockedReason && <p className="mt-1.5 text-xs text-amber-700">{blockedReason}</p>}
            {error && <p className="mt-1.5 text-xs text-red-600">{error}</p>}
        </div>
    );
}

/** 2026-12-16 (user decision): the suggestion is written by AI (Gemini) - a small label only, no "Written by AI" text. */
function AiBadge() {
    return <span className="rounded bg-violet-100 px-1.5 py-px text-[10px] font-semibold normal-case tracking-normal text-violet-700">AI</span>;
}
