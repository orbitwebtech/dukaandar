import { useEffect, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Minus, Plus } from 'lucide-react';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import Label from '@/Components/Label';
import TextInput from '@/Components/TextInput';
import { useStorePath } from '@/lib/storePath';
import { reasonAfterDirectionChange, reasonOptions, stockAfter, validateAdjustment } from '@/lib/stockAdjust';

/**
 * Adjust Stock (P2, decisions D6 / D7 / D8): increase or decrease a simple product's stock or one variant's by a
 * quantity, with a preset reason for that direction ("Other" needs a note). The server enforces every rule again.
 */
export function StockAdjustForm({ productId, productName, variant = null, currentStock = 0, reasons, onDone = () => {}, onCancel = () => {} }) {
    const url = useStorePath();
    const { data, setData, post, processing, errors, setError, clearErrors } = useForm({
        variant_id: variant ? variant.id : '',
        direction: 'increase',
        quantity: '',
        reason: '',
        note: '',
    });

    const decrease = data.direction === 'decrease';
    const after = stockAfter(currentStock, data.direction, data.quantity);
    const overDecrease = decrease && after !== null && after < 0; // refused on submit (D6): no negative result is shown
    const options = reasonOptions(reasons, data.direction);

    function setDirection(direction) {
        setData((d) => ({ ...d, direction, reason: reasonAfterDirectionChange(reasons, direction, d.reason) }));
        clearErrors('direction', 'reason', 'quantity');
    }

    function submit(e) {
        e.preventDefault();
        const found = validateAdjustment({ current: currentStock, ...data }, reasons);
        clearErrors();
        if (Object.keys(found).length) {
            setError(found);
            return;
        }
        post(url(`/products/${productId}/adjust-stock`), {
            preserveScroll: true,
            onSuccess: () => onDone(), // the dialog closes; the form is unmounted once it has faded out
        });
    }

    const directionButton = (value, label, Icon) => (
        <button
            type="button"
            onClick={() => setDirection(value)}
            aria-pressed={data.direction === value}
            data-direction={value}
            className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-sm font-medium transition ${
                data.direction === value
                    ? value === 'increase' ? 'bg-emerald-600 text-white shadow-sm' : 'bg-red-600 text-white shadow-sm'
                    : 'text-gray-600 hover:bg-gray-100'
            }`}
        >
            <Icon className="h-4 w-4" />
            {label}
        </button>
    );

    return (
        <form onSubmit={submit} className="space-y-4" data-stock-adjust-form>
            <div className="rounded-lg bg-gray-50 px-3 py-2 text-sm">
                <p className="font-medium text-gray-900">{productName}{variant?.label ? ` · ${variant.label}` : ''}</p>
                <p className="text-gray-500">Current stock: <span className="font-semibold text-gray-900" data-current-stock>{currentStock}</span></p>
            </div>
            {errors.variant_id && <p className="text-sm text-danger-500">{errors.variant_id}</p>}

            <div>
                <Label required>Adjustment</Label>
                <div className="flex gap-1 rounded-xl border border-gray-200 bg-white p-1">
                    {directionButton('increase', 'Increase', Plus)}
                    {directionButton('decrease', 'Decrease', Minus)}
                </div>
                {errors.direction && <p className="mt-1 text-sm text-danger-500">{errors.direction}</p>}
            </div>

            <div>
                <Label htmlFor="adjust-quantity" required>Quantity</Label>
                <TextInput
                    id="adjust-quantity"
                    type="number"
                    min="1"
                    max="1000000"
                    step="1"
                    inputMode="numeric"
                    value={data.quantity}
                    onChange={(e) => setData('quantity', e.target.value)}
                    placeholder="e.g. 5"
                    error={errors.quantity}
                />
                <p className="mt-1 text-xs text-gray-500" data-stock-preview>
                    {decrease && <span>Available: {currentStock}. </span>}
                    {after === null
                        ? <span>Enter a whole number of units to {decrease ? 'remove' : 'add'}.</span>
                        : !overDecrease && <span>Stock after this change: <span className="font-semibold text-gray-900">{currentStock} → {after}</span></span>}
                </p>
            </div>

            <div>
                <Label htmlFor="adjust-reason" required>Reason</Label>
                <select
                    id="adjust-reason"
                    value={data.reason}
                    onChange={(e) => { setData('reason', e.target.value); clearErrors('reason', 'note'); }}
                    className={`w-full rounded-xl border bg-white px-3.5 py-2.5 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 outline-none transition ${errors.reason ? 'border-danger-500' : 'border-gray-300'}`}
                >
                    <option value="">Choose a reason…</option>
                    {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </select>
                {errors.reason && <p className="mt-1 text-sm text-danger-500">{errors.reason}</p>}
            </div>

            <div>
                <Label htmlFor="adjust-note" required={data.reason === 'other'}>Note</Label>
                <textarea
                    id="adjust-note"
                    rows={2}
                    maxLength={500}
                    value={data.note}
                    onChange={(e) => setData('note', e.target.value)}
                    placeholder={data.reason === 'other' ? 'Required: describe the reason' : 'Optional'}
                    className={`w-full rounded-xl border bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 outline-none transition resize-none ${errors.note ? 'border-danger-500' : 'border-gray-300'}`}
                />
                <div className="mt-1 flex justify-between text-xs">
                    <span className="text-danger-500">{errors.note}</span>
                    <span className="text-gray-400">{data.note.length}/500</span>
                </div>
            </div>

            <div className="flex justify-end gap-2 pt-1">
                <Button type="button" variant="outline" onClick={onCancel} disabled={processing}>Cancel</Button>
                <Button type="submit" variant={decrease ? 'danger' : 'primary'} loading={processing}>
                    {decrease ? 'Remove stock' : 'Add stock'}
                </Button>
            </div>
        </form>
    );
}

/** target: { variant: {id, label} | null, currentStock } of the row being adjusted, or null when closed. */
export default function StockAdjustModal({ target, onClose, productId, productName, reasons }) {
    // The last row stays rendered while the dialog fades out (it would otherwise collapse to an empty header); the
    // form is unmounted after closing, and the key gives a fresh form for another row or a changed stock level.
    const [last, setLast] = useState(target);
    useEffect(() => { if (target) setLast(target); }, [target]);
    const shown = target || last;

    return (
        <Modal show={!!target} onClose={onClose} title="Adjust Stock" maxWidth="md">
            {shown && (
                <StockAdjustForm
                    key={`${shown.variant ? `v${shown.variant.id}` : 'product'}:${shown.currentStock}`}
                    productId={productId}
                    productName={productName}
                    variant={shown.variant}
                    currentStock={shown.currentStock}
                    reasons={reasons}
                    onDone={onClose}
                    onCancel={onClose}
                />
            )}
        </Modal>
    );
}
