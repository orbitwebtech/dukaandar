import { useEffect, useRef, useState } from 'react';
import { Search, ScanBarcode, X, Loader2 } from 'lucide-react';
import Badge from '@/Components/Badge';
import ProductThumb from '@/Components/Products/ProductThumb';
import { inr } from '@/lib/purchase';
import { useStorePath } from '@/lib/storePath';

/**
 * Pick an existing product of the current store by name, SKU or barcode: simple (Phase 6a) or
 * variable (Phase 6b; a variant's SKU / barcode also finds its product).
 * A barcode scanner types the code and presses Enter: Enter searches immediately and picks the
 * exact SKU / barcode match (or the only result) automatically.
 */
export default function ExistingProductPicker({ value, onSelect, onClear, error }) {
    const url = useStorePath();
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [loading, setLoading] = useState(false);
    const [message, setMessage] = useState(null);
    const latest = useRef(0);
    const inputRef = useRef(null);

    const search = async (q) => {
        const term = q.trim();
        const id = ++latest.current;
        if (!term) {
            setResults([]);
            setMessage(null);
            return [];
        }
        setLoading(true);
        try {
            const res = await fetch(url(`/purchases/product-search?q=${encodeURIComponent(term)}`), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const json = await res.json();
            if (id !== latest.current) return null; // a newer search has started
            setResults(json.products || []);
            setMessage(json.products?.length ? null : `No product matches “${term}”.`);
            return json.products || [];
        } catch (e) {
            if (id === latest.current) {
                setResults([]);
                setMessage('Search failed. Please try again.');
            }
            return null;
        } finally {
            if (id === latest.current) setLoading(false);
        }
    };

    // Debounced search while typing
    useEffect(() => {
        if (value) return undefined;
        const t = setTimeout(() => search(query), 250);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [query, value]);

    const pick = (p) => {
        setQuery('');
        setResults([]);
        setMessage(null);
        onSelect(p);
    };

    const onKeyDown = async (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault(); // never submit the whole purchase form from here
        const found = await search(query);
        if (!found) return;
        const exact = found.filter((p) => p.exact);
        if (exact.length === 1) pick(exact[0]);
        else if (found.length === 1) pick(found[0]);
    };

    if (value) {
        return (
            <div className="rounded-lg border border-primary-200 bg-primary-50/40 p-3">
                <div className="flex items-start justify-between gap-2">
                    <ProductThumb src={value.image} size={40} /* P5: Main Image, display only */ />
                    <div className="min-w-0 flex-1">
                        <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-gray-900">
                            {value.name}
                            {value.status !== 'active' && <Badge color="gray">Inactive ({value.status}) · stays inactive</Badge>}
                        </p>
                        <p className="mt-0.5 text-xs text-gray-600">
                            {(value.type === 'variable'
                                ? [
                                    `Variable · ${value.variants?.length || 0} variants`,
                                    value.category && `Category: ${value.category}`,
                                    value.sku && `SKU: ${value.sku}`,
                                    `GST rate: ${Number(value.tax_rate)}%`,
                                ]
                                : [
                                    value.category && `Category: ${value.category}`,
                                    value.sku && `SKU: ${value.sku}`,
                                    value.barcode && `Barcode: ${value.barcode}`,
                                    `Cost: ${value.cost_price != null ? inr(value.cost_price) : '—'}`,
                                    `Selling: ${value.selling_price != null ? inr(value.selling_price) : '—'}`,
                                    `GST rate: ${Number(value.tax_rate)}%`,
                                ]).filter(Boolean).join(' · ')}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={() => { onClear(); setTimeout(() => inputRef.current?.focus(), 0); }}
                        className="shrink-0 rounded px-2 py-1 text-xs font-medium text-primary-600 hover:bg-primary-100"
                    >
                        Change
                    </button>
                </div>
            </div>
        );
    }

    return (
        <div className="relative">
            <div className={`flex items-center gap-2 rounded-lg border bg-white px-3 ${error ? 'border-danger-500' : 'border-gray-300'} focus-within:border-primary-500 focus-within:ring-1 focus-within:ring-primary-500`}>
                <Search className="h-4 w-4 shrink-0 text-gray-400" />
                <input
                    ref={inputRef}
                    type="text"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    onKeyDown={onKeyDown}
                    placeholder="Search by name, SKU or scan a barcode"
                    className="w-full border-0 bg-transparent py-2.5 text-sm outline-none focus:ring-0"
                    autoComplete="off"
                />
                {loading ? <Loader2 className="h-4 w-4 shrink-0 animate-spin text-gray-400" /> : <ScanBarcode className="h-4 w-4 shrink-0 text-gray-400" />}
                {query && (
                    <button type="button" onClick={() => setQuery('')} className="text-gray-400 hover:text-gray-600" title="Clear">
                        <X className="h-4 w-4" />
                    </button>
                )}
            </div>
            {error && <p className="mt-1 text-xs text-danger-500">{error}</p>}
            {message && <p className="mt-1 text-xs text-gray-500">{message}</p>}

            {results.length > 0 && (
                <ul className="mt-1 max-h-64 overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg">
                    {results.map((p) => (
                        <li key={p.id}>
                            <button
                                type="button"
                                onClick={() => pick(p)}
                                className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-gray-50"
                            >
                                <ProductThumb src={p.image} size={40} /* P5 */ />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-medium text-gray-900">{p.name}</span>
                                    <span className="block truncate text-[11px] text-gray-500">
                                        {p.type === 'variable'
                                            ? [`Variable · ${p.variants?.length || 0} variants`, p.sku && `SKU ${p.sku}`,
                                                p.matched_variant_id && `Scanned: ${p.variants?.find((v) => v.id === p.matched_variant_id)?.label}`].filter(Boolean).join(' · ')
                                            : [p.sku && `SKU ${p.sku}`, p.barcode && `Barcode ${p.barcode}`, `Stock ${p.stock_qty}`].filter(Boolean).join(' · ')}
                                    </span>
                                </span>
                                <span className="flex shrink-0 items-center gap-1">
                                    {p.exact && <Badge color="primary">Exact match</Badge>}
                                    {p.status !== 'active' && <Badge color="gray">Inactive</Badge>}
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <p className="mt-1 text-[11px] text-gray-400">Simple and variable products. Press Enter (or scan) to pick an exact SKU / barcode match, including a variant's code.</p>
        </div>
    );
}
