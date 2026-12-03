import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { BadgePercent, Plus, Edit2, Trash2, Search, AlertTriangle } from 'lucide-react';
import VendorLayout from '@/Layouts/VendorLayout';
import { useStorePath, useCan } from '@/lib/storePath';
import Badge from '@/Components/Badge';
import Button from '@/Components/Button';
import DataTable from '@/Components/DataTable';
import { TYPE_LABELS, STATUS_META, offerSummary, scheduleText } from '@/lib/offers';

// Offers Phase 1: the store's offers - search, status, activate / deactivate, edit and delete (each action only for
// users with its permission; the server checks every one). Offers Phase 3: orders apply them, and each offer shows how
// many orders used it (confirmed or delivered, not deleted - App\Support\OfferUsage).

/** "Used in 1 order" / "Used in 3 orders" (Q13). */
const usesText = (uses) => `Used in ${Number(uses) || 0} order${Number(uses) === 1 ? '' : 's'}`;

function ToggleSwitch({ checked, onChange, label }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            onClick={(e) => { e.stopPropagation(); onChange(); }}
            className={`relative inline-flex h-5 w-9 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2 ${checked ? 'bg-primary-500' : 'bg-gray-200'}`}
        >
            <span className={`pointer-events-none inline-block h-4 w-4 transform rounded-full bg-white shadow ring-0 transition duration-200 ${checked ? 'translate-x-4' : 'translate-x-0'}`} />
        </button>
    );
}

const typeColor = { percent_off: 'primary', amount_off: 'blue', buy_x_get_y: 'success', order_reward: 'warning' };

export default function Index({ offers, filters }) {
    const url = useStorePath();
    const can = useCan();
    const data = offers?.data || [];
    const meta = offers?.meta || {};
    const total = meta?.total ?? offers?.total ?? data.length;

    const [search, setSearch] = useState(filters?.search || '');
    const canCreate = can('offers.create');
    const canUpdate = can('offers.update');
    const canDelete = can('offers.delete');

    function applySearch(e) {
        e.preventDefault();
        router.get(url('/offers'), { search }, { preserveState: true, replace: true });
    }

    const handleToggle = (offer) => router.post(url(`/offers/${offer.id}/toggle`), {}, { preserveScroll: true });
    const handleDelete = (e, offer) => {
        e.stopPropagation();
        if (!window.confirm(`Delete offer "${offer.name}"? This can't be undone.`)) return;
        router.delete(url(`/offers/${offer.id}`), { preserveScroll: true });
    };

    const columns = [
        {
            key: 'name',
            label: 'Offer',
            render: (row) => (
                // Layout: the shared DataTable keeps cells on one line (whitespace-nowrap); the offer columns wrap instead and the
                // type badge sits under the name (no separate column), so long names and summaries stay inside their column
                // and the whole table fits the card - Status, Active and Actions included
                <div className="min-w-[10rem] max-w-xs whitespace-normal">
                    <p className="text-sm font-medium text-gray-900">{row.name}</p>
                    <div className="mt-1"><Badge color={typeColor[row.type] || 'gray'}>{TYPE_LABELS[row.type] || row.type}</Badge></div>
                    {row.description && <p className="text-xs text-gray-500 mt-1 line-clamp-2">{row.description}</p>}
                    <p data-offer-uses className="text-xs text-gray-500 mt-1">{usesText(row.uses)}</p>
                </div>
            ),
        },
        {
            key: 'summary',
            label: 'Details',
            sortable: false,
            render: (row) => (
                <div className="min-w-[13rem] max-w-md whitespace-normal">
                    <p data-offer-summary className="text-sm text-gray-700">{offerSummary(row)}</p>
                    {row.problems?.length > 0 && (
                        <ul data-offer-problems className="mt-1 space-y-0.5">
                            {row.problems.map((p) => (
                                <li key={p} className="flex items-start gap-1 text-xs text-amber-700">
                                    <AlertTriangle className="h-3 w-3 mt-0.5 flex-shrink-0" /> {p}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            ),
        },
        {
            key: 'starts_at',
            label: 'Schedule',
            hideOnMobile: true,
            render: (row) => <span className="block min-w-[7rem] text-sm text-gray-700 whitespace-normal">{scheduleText(row)}</span>,
        },
        {
            key: 'status',
            label: 'Status',
            render: (row) => (
                <div className="flex flex-col items-start gap-1">
                    <Badge color={STATUS_META[row.status]?.color || 'gray'}>{STATUS_META[row.status]?.label || row.status}</Badge>
                    {row.problems?.length > 0 && <Badge color="warning">Needs attention</Badge>}
                </div>
            ),
        },
        {
            key: 'active',
            label: 'Active',
            sortable: false,
            render: (row) => (canUpdate
                ? <ToggleSwitch checked={!!row.active} onChange={() => handleToggle(row)} label={row.active ? `Deactivate ${row.name}` : `Activate ${row.name}`} />
                : <span className="text-sm text-gray-700">{row.active ? 'Yes' : 'No'}</span>),
        },
    ];

    if (canUpdate || canDelete) {
        columns.push({
            key: 'actions',
            label: 'Actions',
            align: 'right',
            sortable: false,
            render: (row) => (
                <div className="inline-flex items-center gap-1" onClick={(e) => e.stopPropagation()}>
                    {canUpdate && (
                        <Button href={url(`/offers/${row.id}/edit`)} variant="ghost" size="xs"><Edit2 className="h-3.5 w-3.5" /> Edit</Button>
                    )}
                    {canDelete && (
                        <Button variant="ghost" size="xs" className="text-red-500 hover:bg-red-50 hover:text-red-600" onClick={(e) => handleDelete(e, row)}>
                            <Trash2 className="h-3.5 w-3.5" /> Delete
                        </Button>
                    )}
                </div>
            ),
        });
    }

    return (
        <VendorLayout title="Offers">
            <Head title="Offers" />

            <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <form onSubmit={applySearch} className="relative max-w-xs flex-1">
                    <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400 pointer-events-none" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search offers..."
                        className="w-full rounded-lg border border-gray-300 py-2 pl-9 pr-3 text-sm text-gray-900 placeholder-gray-400 focus:border-primary-500 focus:ring-1 focus:ring-primary-500 outline-none transition"
                    />
                </form>
                <div className="flex items-center gap-3">
                    <p className="text-sm text-gray-500">{total} offer{total !== 1 ? 's' : ''}</p>
                    {canCreate && (
                        <Button href={url('/offers/create')} size="sm"><Plus className="h-4 w-4" /> Create Offer</Button>
                    )}
                </div>
            </div>

            <DataTable
                columns={columns}
                data={data}
                pagination={offers}
                filterUrl={url('/offers')}
                filters={{ search }}
                compact
                emptyIcon={BadgePercent}
                emptyTitle={filters?.search ? 'No offers match your search' : 'No offers yet'}
                emptyDescription={canCreate ? 'Create an offer: a percentage or fixed discount, Buy X Get Y, or a special price on bigger orders.' : 'No offers have been created.'}
            />
        </VendorLayout>
    );
}
