import { useState } from 'react';
import { Plus, Trash2, X, Wand2 } from 'lucide-react';
import Label from '@/Components/Label';
import TextInput from '@/Components/TextInput';
import Button from '@/Components/Button';
import {
    MAX_ATTRIBUTES, attributeProblem, combinationCount, comboKey,
    generateCombinations, normalizeValues, variantLabel,
} from '@/lib/variants';

const cellInput = 'w-full rounded-lg border px-2 py-1.5 text-sm outline-none focus:border-primary-500 focus:ring-1 focus:ring-primary-500';
const errClass = (e) => (e ? 'border-danger-500' : 'border-gray-300');

/**
 * Attribute builder + generated variant grid for a NEW variable product on a purchase card.
 * card.attributes: [{ name, values: [] }]
 * card.variants:   [{ key, attributes: {Color: 'Red'}, sku, barcode, cost, selling_price, qty }]
 * card.apply:      { cost, selling_price, qty }   ("Apply to all" helpers)
 * limits:          the product price limits sent with the page (ProductPriceLimits::forPurchaseForm()): a new
 *                  variant's selling price and cost (it becomes the variant's cost price) - the browser blocks saving above them
 */
export default function VariableProductFields({ card, uid, onChange, errors = {}, attributeSuggestions = [], limits = {} }) {
    const [drafts, setDrafts] = useState({}); // value being typed per attribute row
    const [generateError, setGenerateError] = useState(null);

    const attributes = card.attributes || [];
    const variants = card.variants || [];
    const apply = card.apply || {};
    const maxFor = { cost: limits.product_cost_max, selling_price: limits.selling_price_max }; // qty: unchanged

    const suggestionNames = attributeSuggestions.map((s) => s.name);
    const suggestionValues = (name) =>
        attributeSuggestions.find((s) => s.name.toLowerCase() === String(name || '').trim().toLowerCase())?.values || [];

    const setAttributes = (next) => onChange({ attributes: next });
    const updateAttr = (i, patch) => setAttributes(attributes.map((a, idx) => (idx === i ? { ...a, ...patch } : a)));

    const addValue = (i) => {
        const raw = String(drafts[i] ?? '');
        const parts = raw.split(',').map((s) => s.trim()).filter(Boolean);
        if (!parts.length) return;
        updateAttr(i, { values: normalizeValues([...(attributes[i].values || []), ...parts]) });
        setDrafts((d) => ({ ...d, [i]: '' }));
    };

    const removeValue = (i, value) => updateAttr(i, { values: attributes[i].values.filter((v) => v !== value) });

    const removeAttr = (i) => {
        setAttributes(attributes.filter((_, idx) => idx !== i));
        setDrafts({});
    };

    // Typed-but-not-added values count too, so nothing the user typed is silently ignored.
    const withDrafts = attributes.map((a, i) => ({ ...a, values: normalizeValues([...(a.values || []), ...String(drafts[i] ?? '').split(',')]) }));
    const problem = attributeProblem(withDrafts);
    const count = combinationCount(withDrafts);

    const generate = () => {
        if (problem) {
            setGenerateError(problem);
            return;
        }
        setGenerateError(null);
        setDrafts({});
        const existing = new Map(variants.map((v) => [comboKey(v.attributes), v]));
        const next = generateCombinations(withDrafts).map((combo) => {
            const key = comboKey(combo);
            const old = existing.get(key);
            return old
                ? { ...old, attributes: combo }
                : { key, attributes: combo, sku: '', barcode: '', cost: apply.cost ?? '', selling_price: apply.selling_price ?? '', qty: apply.qty ?? '' };
        });
        onChange({ attributes: withDrafts, variants: next });
    };

    const updateVariant = (r, patch) => onChange({ variants: variants.map((v, idx) => (idx === r ? { ...v, ...patch } : v)) });

    const applyToAll = (field) => {
        if (apply[field] === '' || apply[field] === undefined) return;
        onChange({ variants: variants.map((v) => ({ ...v, [field]: apply[field] })) });
    };

    // Attributes edited after generating: the grid no longer matches and the server would reject it.
    const generatedKeys = new Set(variants.map((v) => comboKey(v.attributes)));
    const currentKeys = problem ? null : generateCombinations(withDrafts).map(comboKey);
    const stale = variants.length > 0 && currentKeys && (currentKeys.length !== generatedKeys.size || currentKeys.some((k) => !generatedKeys.has(k)));

    const withQty = variants.filter((v) => Number(v.qty) > 0).length;
    const fieldError = (r, f) => errors[`variants.${r}.${f}`];

    return (
        <div className="space-y-4">
            {/* Attribute builder */}
            <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 space-y-3">
                <div className="flex items-center justify-between">
                    <Label className="mb-0">Attributes</Label>
                    <span className="text-xs text-gray-500">e.g. Color: Red, Blue · Size: S, M, L</span>
                </div>

                <datalist id={`attr-names-${uid}`}>
                    {suggestionNames.map((n) => <option key={n} value={n} />)}
                </datalist>

                {attributes.map((attr, i) => (
                    <div key={i} className="rounded-lg bg-white border border-gray-200 p-3 space-y-2">
                        <div className="flex items-start gap-2">
                            <div className="w-full sm:w-48 shrink-0">
                                <input
                                    type="text"
                                    list={`attr-names-${uid}`}
                                    value={attr.name}
                                    onChange={(e) => updateAttr(i, { name: e.target.value })}
                                    placeholder="Name (e.g. Color)"
                                    className={`${cellInput} ${errClass(errors[`attributes.${i}.name`])}`}
                                />
                                {errors[`attributes.${i}.name`] && <p className="mt-1 text-xs text-danger-500">{errors[`attributes.${i}.name`]}</p>}
                            </div>
                            <button type="button" onClick={() => removeAttr(i)} className="ml-auto p-1.5 text-gray-400 hover:text-red-500" title="Remove attribute">
                                <Trash2 className="h-4 w-4" />
                            </button>
                        </div>

                        <div className="flex flex-wrap items-center gap-1.5">
                            {(attr.values || []).map((v) => (
                                <span key={v} className="inline-flex items-center gap-1 rounded-full bg-primary-50 px-2.5 py-1 text-xs font-medium text-primary-700 ring-1 ring-inset ring-primary-200">
                                    {v}
                                    <button type="button" onClick={() => removeValue(i, v)} className="hover:text-primary-900" title={`Remove ${v}`}>
                                        <X className="h-3 w-3" />
                                    </button>
                                </span>
                            ))}
                            <datalist id={`attr-values-${uid}-${i}`}>
                                {suggestionValues(attr.name).map((v) => <option key={v} value={v} />)}
                            </datalist>
                            <input
                                type="text"
                                list={`attr-values-${uid}-${i}`}
                                value={drafts[i] ?? ''}
                                onChange={(e) => setDrafts((d) => ({ ...d, [i]: e.target.value }))}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter' || e.key === ',') {
                                        e.preventDefault();
                                        addValue(i);
                                    }
                                }}
                                onBlur={() => addValue(i)}
                                placeholder="Type a value, press Enter"
                                className={`min-w-[10rem] flex-1 ${cellInput} ${errClass(errors[`attributes.${i}.values`])}`}
                            />
                        </div>
                        {errors[`attributes.${i}.values`] && <p className="text-xs text-danger-500">{errors[`attributes.${i}.values`]}</p>}
                    </div>
                ))}

                <div className="flex flex-wrap items-center gap-2">
                    {attributes.length < MAX_ATTRIBUTES && (
                        <button
                            type="button"
                            onClick={() => setAttributes([...attributes, { name: '', values: [] }])}
                            className="inline-flex items-center gap-1 text-xs font-medium text-primary-600 hover:text-primary-700"
                        >
                            <Plus className="h-3.5 w-3.5" /> Add attribute
                        </button>
                    )}
                    <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={generate}>
                        <Wand2 className="h-4 w-4" /> {variants.length ? 'Regenerate' : 'Generate'} variants{count ? ` (${count})` : ''}
                    </Button>
                </div>
                {(generateError || errors.attributes) && <p className="text-xs text-danger-500">{generateError || errors.attributes}</p>}
                {stale && (
                    <p className="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-700 ring-1 ring-inset ring-amber-200">
                        Attributes changed since the variants were generated. Click “Regenerate variants” (typed values are kept).
                    </p>
                )}
            </div>

            {/* Variant grid */}
            {variants.length > 0 && (
                <div className="space-y-3">
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        {[['cost', 'Cost / unit (₹)'], ['selling_price', 'Selling Price (₹)'], ['qty', 'Qty']].map(([field, label]) => (
                            <div key={field} className="flex items-end gap-1.5">
                                <div className="flex-1">
                                    <Label className="text-xs">{label} — all</Label>
                                    <input
                                        type="number"
                                        min="0"
                                        max={maxFor[field]}
                                        step={field === 'qty' ? '1' : '0.01'}
                                        value={apply[field] ?? ''}
                                        onChange={(e) => onChange({ apply: { ...apply, [field]: e.target.value } })}
                                        className={`${cellInput} border-gray-300`}
                                    />
                                </div>
                                <Button type="button" size="xs" variant="secondary" onClick={() => applyToAll(field)}>Apply</Button>
                            </div>
                        ))}
                    </div>

                    <div className="overflow-x-auto rounded-lg border border-gray-200">
                        <table className="min-w-full divide-y divide-gray-100 text-sm">
                            <thead className="bg-gray-50/60">
                                <tr>
                                    {['Variant', 'SKU', 'Barcode', 'Cost (₹)*', 'Selling (₹)*', 'Qty'].map((h) => (
                                        <th key={h} className="px-2 py-2 text-left text-xs font-semibold uppercase text-gray-500 whitespace-nowrap">{h}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {variants.map((v, r) => {
                                    const skipped = !(Number(v.qty) > 0);
                                    return (
                                        <tr key={v.key} className={skipped ? 'bg-gray-50/80' : ''}>
                                            <td className="px-2 py-1.5 whitespace-nowrap">
                                                <span className={skipped ? 'text-gray-400' : 'font-medium text-gray-800'}>{variantLabel(v.attributes)}</span>
                                                {skipped && <span className="block text-[10px] text-gray-400">won't be created</span>}
                                                {fieldError(r, 'attributes') && <span className="block text-[10px] text-danger-500">{fieldError(r, 'attributes')}</span>}
                                            </td>
                                            {[['sku', 'text', 'w-32'], ['barcode', 'text', 'w-32'], ['cost', 'number', 'w-24'], ['selling_price', 'number', 'w-24'], ['qty', 'number', 'w-20']].map(([f, type, w]) => (
                                                <td key={f} className={`px-2 py-1.5 ${w}`}>
                                                    <input
                                                        type={type}
                                                        min={type === 'number' ? '0' : undefined}
                                                        max={maxFor[f]}
                                                        step={f === 'qty' ? '1' : type === 'number' ? '0.01' : undefined}
                                                        value={v[f] ?? ''}
                                                        onChange={(e) => updateVariant(r, { [f]: e.target.value })}
                                                        className={`${cellInput} ${errClass(fieldError(r, f))} ${skipped && f !== 'qty' ? 'opacity-60' : ''}`}
                                                    />
                                                    {fieldError(r, f) && <p className="mt-0.5 text-[10px] leading-tight text-danger-500">{fieldError(r, f)}</p>}
                                                </td>
                                            ))}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <p className="text-xs text-gray-500">
                        {withQty} of {variants.length} variants will be created. Variants with a blank or 0 quantity are skipped.
                    </p>
                </div>
            )}
            {errors.variants && <p className="text-sm text-danger-500">{errors.variants}</p>}
        </div>
    );
}
