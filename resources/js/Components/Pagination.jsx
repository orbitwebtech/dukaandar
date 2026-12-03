import { Link } from '@inertiajs/react';
import { paginationView } from '@/lib/pagination';

/**
 * Pagination bar for a Laravel length-aware paginator, styled like the Purchases and Expenses lists:
 * "Showing 1–10 of 24 {label}" plus the Previous / page-number / Next links (disabled links are left out; Laravel's "..."
 * gaps stay as plain gaps). Pass the paginator itself as `meta` (it carries current_page, last_page, from, to and total)
 * and its `links`. Nothing is shown when everything fits on the one page you are on; a page past the end (e.g. its last
 * row was removed) still shows the bar, so its links lead back. The rules are in lib/pagination.js.
 */
export default function Pagination({ links = [], meta, label = 'results' }) {
    const view = paginationView(meta, links, label);
    if (!view.visible) return null;

    return (
        <div className="px-4 py-3 border-t border-gray-100 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500">
            <span>{view.summary}</span>
            <nav aria-label="Pagination" className="flex flex-wrap gap-1">
                {view.items.map((item) => (item.type === 'gap' ? (
                    <span key={item.key} aria-hidden="true" className="px-2 py-1 text-gray-400">…</span>
                ) : (
                    <Link
                        key={item.key}
                        href={item.url}
                        preserveScroll
                        preserveState
                        aria-current={item.active ? 'page' : undefined}
                        className={`px-2 py-1 rounded ${item.active ? 'bg-primary-500 text-white' : 'border border-gray-200 hover:bg-gray-50'}`}
                        dangerouslySetInnerHTML={{ __html: item.label }}
                    />
                )))}
            </nav>
        </div>
    );
}
