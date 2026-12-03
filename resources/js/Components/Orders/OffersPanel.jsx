import { createContext, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Tag, RotateCcw } from 'lucide-react';
import Badge from '@/Components/Badge';
import { answerCounts, keyPreviewResult, previewDelay, previewErrorKind, previewErrorText } from '@/lib/orderOffers';

// Offers Phase 3: the order form's offers - the panel (applied offers, removed ones, hints, why others don't apply, the saved
// offers that no longer apply, "Re-check offers", the save's offers error and a failed check), the context that gives each
// product row its offer (Form.jsx's ItemRow reads it - its props stay as they are) and the hook that asks the offers preview.
// The content comes from lib/orderOffers.js offersPanelModel(); the server decides (App\Services\OrderOfferPricing).

/** Each product row's offer by row key (lib/orderOffers.js offerRowsInfo()). */
export const OrderOffersContext = createContext({ rows: {} });

/** The XSRF token Laravel keeps in its cookie (the order form has no CSRF meta tag). */
const xsrfToken = () => {
    try {
        return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] || '');
    } catch {
        return '';
    }
};

const ANSWERS_KEPT = 30; // answers kept by form state (going back to a state checked moments ago needs no new check)

/**
 * Asks the offers preview about the form while offers are live and the form isn't being saved: typing waits
 * (lib/orderOffers.js previewDelay()), any other change asks at once; a request's answer is dropped once a newer request was
 * sent (a request counter). checkAtStart: ask about the starting form too (an edit - its panel fills at once); a new order's
 * starting form is not asked about. Answers are kept by the form state they are about (the body); the form's own answer is
 * the kept one that still counts (lib/orderOffers.js answerCounts(): it came while the form was at that state, or - the form
 * came back to the state - it is a good one at most ANSWER_REUSE_MS old), else that state is asked about again.
 * Returns the current body's key, the answer about the form as it is (ok with its result read back onto the rows, or the
 * kind of failure; null while none counts), the good answer to show (one about the form as it is, else the newest - while a
 * check is on its way), whether one is on its way, checkNow('soon' | 'force') and invalidate() (forget the answers: the
 * offers changed - ask again).
 */
export function useOfferPreview({ live, url, body, submitting = false, checkAtStart = false }) {
    const bodyKey = useMemo(() => JSON.stringify(body), [body]);
    const [answers, setAnswers] = useState({});
    const [newestOk, setNewestOk] = useState(null);
    // this visit of the form state: a state the form left and came back to is a new visit (its number, and when it began)
    const visitRef = useRef({ key: null, n: 0, since: 0 });
    if (visitRef.current.key !== bodyKey) visitRef.current = { key: bodyKey, n: visitRef.current.n + 1, since: Date.now() };
    const kept = answers[bodyKey] ?? null;
    const answer = answerCounts(kept, visitRef.current) ? kept : null;
    const shown = kept?.ok ? kept : newestOk; // a good answer about this very state shows, even one asked about again
    const [inFlightKey, setInFlightKey] = useState(null);
    const [nowToken, setNowToken] = useState(0);
    const requestRef = useRef(0);
    const timerRef = useRef(null);
    const scheduledKeyRef = useRef(null); // the body a timer is set for, or a request is on its way for
    const lastBodyRef = useRef(checkAtStart ? null : body); // what the timing compares a change with
    const skipKeyRef = useRef(checkAtStart ? null : bodyKey); // a new order's starting form: not asked about
    const nowRef = useRef(null);
    const liveRef = useRef(live);
    const submittingRef = useRef(submitting);
    liveRef.current = live;
    submittingRef.current = submitting;

    const run = useCallback(async (sentBody, key) => {
        const id = ++requestRef.current;
        setInFlightKey(key);
        let next;
        try {
            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(sentBody),
            });
            if (id !== requestRef.current) return; // a newer request was sent: this answer is stale
            if (!res.ok) {
                next = { key, ok: false, kind: previewErrorKind(res.status) };
            } else {
                const json = await res.json();
                if (id !== requestRef.current) return;
                next = { key, ok: true, result: keyPreviewResult(json, sentBody.items.map((item) => item.key), sentBody.items) };
            }
        } catch {
            if (id !== requestRef.current) return;
            next = { key, ok: false, kind: previewErrorKind(0) };
        }
        if (scheduledKeyRef.current === key) scheduledKeyRef.current = null; // (a newer state may be waiting for its own check)
        // when it came, and whether during a visit of the state it is about (it counts until the form changes) or while the form
        // was at another state (0: it counts if the form comes back soon enough - lib/orderOffers.js answerCounts())
        next = { ...next, at: Date.now(), visit: visitRef.current.key === key ? visitRef.current.n : 0 };
        setInFlightKey(null);
        setAnswers((all) => {
            const others = Object.entries(all).filter(([k]) => k !== key).slice(-(ANSWERS_KEPT - 1));
            return Object.fromEntries([...others, [key, next]]);
        });
        if (next.ok) setNewestOk(next);
    }, [url]);

    useEffect(() => {
        if (!live || submitting) return;
        const now = nowRef.current;
        nowRef.current = null;
        // nothing to ask: a new order's starting form; answered by an answer that counts (a failure during this visit waits for
        // Retry or a change; an old or failed one from an earlier visit doesn't count - asked again); already on its way
        const nothingToAsk = now === 'force' ? false
            : now === 'soon' ? inFlightKey === bodyKey || !!answer?.ok
                : skipKeyRef.current === bodyKey || !!answer || scheduledKeyRef.current === bodyKey;
        if (nothingToAsk) {
            if (timerRef.current !== null && scheduledKeyRef.current !== bodyKey) {
                clearTimeout(timerRef.current); // a check still waiting for another state of the form: not needed any more
                timerRef.current = null;
                scheduledKeyRef.current = null;
            }
            return;
        }
        skipKeyRef.current = null;
        const delay = now ? 0 : previewDelay(lastBodyRef.current, body);
        lastBodyRef.current = body;
        clearTimeout(timerRef.current);
        scheduledKeyRef.current = bodyKey;
        timerRef.current = setTimeout(() => {
            timerRef.current = null;
            if (!liveRef.current || submittingRef.current) {
                scheduledKeyRef.current = null; // asked again once the save is over
                return;
            }
            run(body, bodyKey);
        }, delay);
    }, [live, submitting, bodyKey, body, answer, inFlightKey, nowToken, run]);

    useEffect(() => () => {
        clearTimeout(timerRef.current);
        scheduledKeyRef.current = null;
        requestRef.current++; // an answer arriving after this is dropped
    }, []);

    const checkNow = useCallback((mode = 'soon') => {
        nowRef.current = mode === 'force' || nowRef.current === 'force' ? 'force' : 'soon';
        setNowToken((n) => n + 1);
    }, []);

    const invalidate = useCallback(() => {
        setAnswers({});
        nowRef.current = 'force';
        setNowToken((n) => n + 1);
    }, []);

    return { bodyKey, answer, shown, loading: inFlightKey !== null, checkNow, invalidate };
}

function SectionTitle({ children }) {
    return <p className="text-[11px] font-semibold uppercase tracking-wide text-gray-500">{children}</p>;
}

const linkButton = 'text-xs font-medium underline-offset-2 hover:underline disabled:cursor-not-allowed disabled:no-underline';

/**
 * The offers panel. model: lib/orderOffers.js offersPanelModel(); format: money as the form shows it; loading: a check is on
 * its way; checked: an answer (or the saved order's offers) is shown; offersError: the save's "offers changed" refusal;
 * previewError: the kind of a failed check of the form as it is (lib/orderOffers.js previewErrorKind()). Every button is
 * type="button" - none submits the order.
 */
export default function OffersPanel({ model, format, loading = false, checked = false, offersError = null, previewError = null,
    onRemove, onRestore, onAddReward, onRecheck, onUndoRecheck, onRetry }) {
    const nothing = model.applied.length === 0 && model.removed.length === 0 && model.hints.length === 0 && model.notApplied.length === 0
        && model.noLongerApplies.length === 0;

    return (
        <div data-offers-panel className="mt-4 space-y-3 rounded-lg border border-emerald-200 bg-emerald-50/40 p-3">
            <div className="flex items-center justify-between gap-2">
                <p className="flex items-center gap-1.5 text-sm font-semibold text-emerald-800">
                    <Tag className="h-4 w-4" /> Offers
                    {model.saving > 0 && <span className="text-xs font-medium text-emerald-700">· saves {format(model.saving)}</span>}
                </p>
                {loading && <span className="text-xs text-gray-500">Checking offers…</span>}
            </div>

            {offersError && <p data-offers-error className="text-sm font-medium text-red-600">{offersError}</p>}

            {previewError && (
                <div data-offers-check-failed className="flex flex-wrap items-center justify-between gap-2 rounded border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                    <span><span className="font-semibold">Couldn't check offers.</span> {previewErrorText(previewError)}</span>
                    <button type="button" onClick={onRetry} className="inline-flex items-center gap-1 rounded border border-red-300 bg-white px-2 py-1 font-medium text-red-700 hover:bg-red-100">
                        <RotateCcw className="h-3 w-3" /> Retry
                    </button>
                </div>
            )}

            {model.applied.length > 0 && (
                <ul data-offers-applied className="space-y-1.5">
                    {model.applied.map((offer) => (
                        <li key={`${offer.kind}:${offer.offerId}`} className="flex items-center justify-between gap-2 text-sm">
                            <span className="flex min-w-0 flex-wrap items-center gap-1.5">
                                <span className="font-medium text-gray-900">{offer.name}</span>
                                <Badge color="success">{offer.kindLabel}</Badge>
                                {offer.saved && <span className="text-[10px] text-gray-500">as saved</span>}
                            </span>
                            <span className="flex shrink-0 items-center gap-2">
                                <span className="font-medium text-emerald-700">− {format(offer.saving)}</span>
                                <button type="button" onClick={() => onRemove(offer.offerId, offer.name)} className={`${linkButton} text-gray-500 hover:text-red-600`}>
                                    Remove
                                </button>
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            {checked && !loading && nothing && <p className="text-xs text-gray-500">No offer applies to this order yet.</p>}
            {!checked && !previewError && <p className="text-xs text-gray-500">Offers are checked as products are added.</p>}

            {model.removed.length > 0 && (
                <div data-offers-removed className="space-y-1">
                    <SectionTitle>Removed by you</SectionTitle>
                    <ul className="space-y-1">
                        {model.removed.map((offer) => (
                            <li key={offer.offerId} className="flex items-center justify-between gap-2 text-sm">
                                <span className="text-gray-500 line-through">{offer.name}</span>
                                <button type="button" onClick={() => onRestore(offer.offerId)} className={`${linkButton} text-primary-600`}>Restore</button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {model.hints.length > 0 && (
                <ul data-offers-hints className="space-y-1">
                    {model.hints.map((hint) => (
                        <li key={hint.key} className="flex items-center justify-between gap-2 text-xs text-amber-800">
                            <span>{hint.message}</span>
                            {hint.add && !hint.add.already && (
                                <button
                                    type="button"
                                    disabled={!hint.add.available}
                                    onClick={() => onAddReward(hint.add.suggestion, hint.add.offerName)}
                                    className="shrink-0 rounded border border-emerald-400 bg-white px-2 py-1 font-medium text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:border-gray-200 disabled:text-gray-400 disabled:hover:bg-white"
                                >
                                    {hint.add.available ? 'Add' : hint.add.disabledReason}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {model.noLongerApplies.length > 0 && (
                <div data-offers-no-longer className="space-y-1">
                    <SectionTitle>No longer applies</SectionTitle>
                    <ul className="space-y-0.5 text-xs text-gray-600">
                        {model.noLongerApplies.map((offer) => (
                            <li key={offer.offerId}><span className="font-medium text-gray-800">{offer.name}</span>: {offer.reason}</li>
                        ))}
                    </ul>
                </div>
            )}

            {model.showRecheck && (
                <div className="flex flex-wrap items-center gap-2">
                    <button type="button" onClick={onRecheck} className="inline-flex items-center gap-1 rounded border border-primary-300 bg-white px-2 py-1 text-xs font-medium text-primary-700 hover:bg-primary-50">
                        <RotateCcw className="h-3 w-3" /> Re-check offers
                    </button>
                    <span className="text-[11px] text-gray-500">Judge this order's offers again with today's offers when it is saved.</span>
                </div>
            )}
            {model.recheck && (
                <p data-offers-rechecking className="text-xs text-gray-600">
                    The offers are checked again for this save.{' '}
                    <button type="button" onClick={onUndoRecheck} className={`${linkButton} text-primary-600`}>Keep the saved offers</button>
                </p>
            )}

            {model.notApplied.length > 0 && (
                <details data-offers-not-applied className="text-xs text-gray-600">
                    <summary className="cursor-pointer select-none">Why other offers don't apply</summary>
                    <ul className="mt-1 list-disc space-y-0.5 pl-5">
                        {model.notApplied.map((offer) => (
                            <li key={offer.offerId}><span className="font-medium text-gray-800">{offer.name}</span>: {offer.reason}</li>
                        ))}
                    </ul>
                </details>
            )}
        </div>
    );
}
