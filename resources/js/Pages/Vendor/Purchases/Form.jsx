import { useMemo } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath } from '@/lib/storePath';
import Card, { CardHeader } from '@/Components/Card';
import TextInput from '@/Components/TextInput';
import Label from '@/Components/Label';
import Button from '@/Components/Button';
import PurchaseItemCard from '@/Components/Purchases/PurchaseItemCard';
import { cardFromServer, cardTotals, newCard, toPayload } from '@/Components/Purchases/cardModel';
import { inr, sumTotals } from '@/lib/purchase';
import { ArrowLeft, Plus, AlertCircle } from 'lucide-react';

export default function PurchaseForm({ purchase, cards = [], categories = [], attributeSuggestions = [], limits = {} }) {
    const url = useStorePath();
    const isEdit = !!purchase;
    const today = new Date().toISOString().split('T')[0];

    const form = useForm({
        supplier: purchase?.supplier || '',
        purchase_date: purchase?.purchase_date || today,
        notes: purchase?.notes || '',
        items: isEdit && cards.length ? cards.map(cardFromServer) : [newCard()],
    });
    const { data, setData, processing, errors, clearErrors } = form;

    // Only the payload contract is sent; UI-only card state stays in the browser.
    form.transform((d) => ({
        supplier: d.supplier,
        purchase_date: d.purchase_date,
        notes: d.notes,
        items: d.items.map(toPayload),
    }));

    // Functional update: cards also patch themselves asynchronously (duplicate-name check), so never
    // write back a stale copy of the other cards / fields.
    const updateCard = (i, patch) => setData((d) => ({ ...d, items: d.items.map((c, idx) => (idx === i ? { ...c, ...patch } : c)) }));
    const addCard = () => setData('items', [...data.items, newCard()]);
    const removeCard = (i) => {
        setData('items', data.items.filter((_, idx) => idx !== i));
        clearErrors(); // error keys are index-based; drop stale ones
    };

    const cardErrors = (i) => {
        const prefix = `items.${i}.`;
        return Object.fromEntries(Object.entries(errors).filter(([k]) => k.startsWith(prefix)).map(([k, v]) => [k.slice(prefix.length), v]));
    };

    const totals = useMemo(() => sumTotals(data.items.map(cardTotals)), [data.items]);
    const errorCount = Object.keys(errors).length;

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true };
        if (isEdit) form.put(url(`/purchases/${purchase.id}`), options);
        else form.post(url('/purchases'), options);
    };

    return (
        <VendorLayout title={isEdit ? 'Edit Purchase' : 'Add Purchase'}>
            <Head title={isEdit ? 'Edit Purchase' : 'Add Purchase'} />

            <div className="max-w-4xl">
                <Link href={url('/purchases')} className="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700 mb-4">
                    <ArrowLeft className="h-4 w-4" /> Back to Purchases
                </Link>

                <form onSubmit={submit} className="space-y-4">
                    {errorCount > 0 && (
                        <div className="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                            <div>
                                <p className="font-medium">Please fix the highlighted fields.</p>
                                {errors.items && <p className="mt-0.5">{errors.items}</p>}
                            </div>
                        </div>
                    )}

                    {/* Bill header */}
                    <Card>
                        <CardHeader title={isEdit ? 'Edit Purchase' : 'New Purchase'} subtitle="One bill can hold several items." className="mb-4" />
                        <div className="space-y-4">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <Label>Supplier</Label>
                                    <TextInput
                                        value={data.supplier}
                                        onChange={(e) => setData('supplier', e.target.value)}
                                        placeholder="Optional"
                                        error={errors.supplier}
                                    />
                                </div>
                                <div>
                                    <Label required>Date</Label>
                                    <TextInput
                                        type="date"
                                        value={data.purchase_date}
                                        onChange={(e) => setData('purchase_date', e.target.value)}
                                        error={errors.purchase_date}
                                    />
                                </div>
                            </div>
                            <div>
                                <Label>Notes</Label>
                                <textarea
                                    value={data.notes}
                                    onChange={(e) => setData('notes', e.target.value)}
                                    rows={2}
                                    placeholder="Invoice number, batch, anything to remember"
                                    className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm"
                                />
                                {errors.notes && <p className="mt-1 text-xs text-red-600">{errors.notes}</p>}
                            </div>
                        </div>
                    </Card>

                    {/* Item cards */}
                    {data.items.length === 0 && (
                        <div className="rounded-2xl border border-dashed border-gray-300 bg-white px-4 py-8 text-center text-sm text-gray-500">
                            No items yet. Click “Add item” to add one.
                        </div>
                    )}
                    {data.items.map((card, i) => (
                        <PurchaseItemCard
                            key={card._key}
                            card={card}
                            index={i}
                            onChange={(patch) => updateCard(i, patch)}
                            onRemove={() => removeCard(i)}
                            errors={cardErrors(i)}
                            categories={categories}
                            attributeSuggestions={attributeSuggestions}
                            limits={limits}
                        />
                    ))}

                    <Button type="button" variant="outline" onClick={addCard}>
                        <Plus className="h-4 w-4" /> Add item
                    </Button>

                    {/* Bill total */}
                    <Card className="sticky bottom-0 z-10">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <div className="grid grid-cols-3 gap-4 text-sm sm:gap-8">
                                <div>
                                    <p className="text-xs text-gray-500">Subtotal</p>
                                    <p className="font-medium text-gray-900">{inr(totals.subtotal)}</p>
                                </div>
                                <div>
                                    <p className="text-xs text-gray-500">GST</p>
                                    <p className="font-medium text-gray-900">{inr(totals.gst)}</p>
                                </div>
                                <div>
                                    <p className="text-xs text-gray-500">Grand total</p>
                                    <p className="text-lg font-bold text-primary-700">{inr(totals.total)}</p>
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                <Link href={url('/purchases')}>
                                    <Button variant="outline" type="button">Cancel</Button>
                                </Link>
                                <Button type="submit" loading={processing}>{isEdit ? 'Save changes' : 'Record purchase'}</Button>
                            </div>
                        </div>
                        <p className="mt-2 text-[11px] text-gray-400">Totals are a preview; the final amounts are calculated when the purchase is saved.</p>
                    </Card>
                </form>
            </div>
        </VendorLayout>
    );
}
