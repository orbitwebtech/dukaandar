import { useEffect, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import Label from '@/Components/Label';
import TextInput from '@/Components/TextInput';
import { useStorePath } from '@/lib/storePath';
import { CONFIRM_WORD, canConfirmPermanentDelete, displayedStockProblems, permanentDeleteSummary } from '@/lib/productArchive';

/**
 * Delete permanently (P3, C4 / D9): a separate, explicit step for an ARCHIVED product. The confirmation word must be
 * typed. The server re-checks everything on locked rows and its refusal is shown here; what this page shows about
 * stock is only a warning.
 */
export function PermanentDeleteForm({ product, onDone = () => {}, onCancel = () => {} }) {
    const url = useStorePath();
    const [typed, setTyped] = useState('');
    const form = useForm({});
    const stock = displayedStockProblems(product);
    const ready = canConfirmPermanentDelete(typed);

    function submit(e) {
        e.preventDefault();
        if (!ready) return;
        form.delete(url(`/products/${product.id}/permanent`), {
            preserveScroll: true,
            onSuccess: () => onDone(),
        });
    }

    return (
        <form onSubmit={submit} className="space-y-4" data-permanent-delete-form>
            <div className="flex gap-3 rounded-lg border border-red-200 bg-red-50 px-3 py-3">
                <AlertTriangle className="h-5 w-5 flex-shrink-0 text-red-600" />
                <div className="space-y-1 text-sm">
                    <p className="font-medium text-red-800">{permanentDeleteSummary(product)}</p>
                    <p className="text-red-700">
                        Only possible when the product and all its variants have 0 stock and it never appeared in an order
                        or on a purchase bill. Products with history stay archived, so those records stay complete.
                    </p>
                </div>
            </div>

            {stock.length > 0 && (
                <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800" data-displayed-stock>
                    This page shows stock ({stock.join(', ')}), so the delete will be refused unless it is 0 by now.
                </p>
            )}

            <div>
                <Label htmlFor="permanent-delete-confirm" required>Type {CONFIRM_WORD} to confirm</Label>
                <TextInput
                    id="permanent-delete-confirm"
                    value={typed}
                    onChange={(e) => setTyped(e.target.value)}
                    autoComplete="off"
                    placeholder={CONFIRM_WORD}
                />
            </div>

            {form.errors.permanent_delete && (
                <p className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" data-permanent-delete-error>{form.errors.permanent_delete}</p>
            )}

            <div className="flex justify-end gap-2 pt-1">
                <Button type="button" variant="outline" onClick={onCancel} disabled={form.processing}>Cancel</Button>
                <Button type="submit" variant="danger" disabled={!ready} loading={form.processing}>Delete permanently</Button>
            </div>
        </form>
    );
}

/** product: the archived product to delete ({id, name, sku, stock_qty, variants}), or null when closed. */
export default function PermanentDeleteDialog({ product, onClose }) {
    // The last product stays rendered while the dialog fades out; a new one gets a fresh form.
    const [last, setLast] = useState(product);
    useEffect(() => { if (product) setLast(product); }, [product]);
    const shown = product || last;

    return (
        <Modal show={!!product} onClose={onClose} title="Delete permanently" maxWidth="md">
            {shown && <PermanentDeleteForm key={shown.id} product={shown} onDone={onClose} onCancel={onClose} />}
        </Modal>
    );
}
