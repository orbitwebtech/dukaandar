import { AlertTriangle, Ban } from 'lucide-react';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import { deleteCustomerSummary } from '@/lib/customerDelete';

// Customers audit CU-M5: the customer list's delete confirmation - what deleting does, what is kept, and a warning
// about active coupons (it used to be a bare browser prompt). Option B (approved 2026-12-07): a customer with open
// orders (draft or confirmed) can't be deleted - the dialog says why, links to their orders and has no Delete button;
// the server refuses such a delete anyway.

/** The dialog's text for one customer row (also rendered on its own by the page tests). */
export function DeleteCustomerDetails({ customer }) {
    const summary = deleteCustomerSummary(customer);

    if (summary.blocked) {
        return (
            <div className="space-y-3 text-sm text-gray-700" data-delete-customer={customer?.id} data-delete-blocked="">
                <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-red-800" role="alert">
                    <div className="flex items-start gap-2">
                        <Ban className="mt-0.5 h-4 w-4 shrink-0" />
                        <p>{summary.blockedMessage}</p>
                    </div>
                </div>
                <p className="text-gray-500">Their open orders are listed in their order history.</p>
            </div>
        );
    }

    return (
        <div className="space-y-3 text-sm text-gray-700" data-delete-customer={customer?.id}>
            <p>{summary.effect}</p>
            <p>{summary.kept}</p>
            {summary.warnings.length > 0 && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-800" role="alert">
                    <div className="flex items-start gap-2">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                        <ul className="space-y-1">
                            {summary.warnings.map((w) => <li key={w}>{w}</li>)}
                        </ul>
                    </div>
                </div>
            )}
            <p className="text-gray-500">{summary.undo}</p>
        </div>
    );
}

/** The buttons under the text: Cancel + Delete, or - when open orders block the delete - Close + View orders. */
export function DeleteCustomerActions({ customer, onClose, onConfirm, processing = false, ordersUrl }) {
    if (deleteCustomerSummary(customer).blocked) {
        return (
            <div className="mt-5 flex justify-end gap-2">
                <Button type="button" variant="outline" onClick={onClose}>Close</Button>
                {ordersUrl && <Button href={ordersUrl} variant="primary">View orders</Button>}
            </div>
        );
    }

    return (
        <div className="mt-5 flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={onClose} disabled={processing}>Cancel</Button>
            <Button type="button" variant="danger" onClick={onConfirm} loading={processing} disabled={processing}>
                Delete customer
            </Button>
        </div>
    );
}

export default function DeleteCustomerModal({ customer, onClose, onConfirm, processing = false, ordersUrl }) {
    return (
        <Modal show={!!customer} onClose={processing ? () => {} : onClose} title={customer ? deleteCustomerSummary(customer).title : ''} maxWidth="md">
            {customer && (
                <>
                    <DeleteCustomerDetails customer={customer} />
                    <DeleteCustomerActions customer={customer} onClose={onClose} onConfirm={onConfirm} processing={processing} ordersUrl={ordersUrl} />
                </>
            )}
        </Modal>
    );
}
