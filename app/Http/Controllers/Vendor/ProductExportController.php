<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Support\ProductCsvExport;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Product CSV export (P6): downloads the products of the current Products list view (its search, status and
 * category filters; status=archived = the Archived view) in the CSV import template's format. The route requires
 * products.read AND products.create; the store comes from the route, so only this store's products are ever read.
 * The file is built completely before anything is sent; a failure redirects to the Products list with a message.
 * Kept apart from ProductController, which holds the CSV import - the import code is not touched.
 */
class ProductExportController extends Controller
{
    public function export(Request $request, Store $store): Response
    {
        // M9: cost cells only for users who may read purchases (they stay empty otherwise; the header is unchanged)
        return ProductCsvExport::download($store, $request->only(ProductCsvExport::FILTERS),
            $request->user()->hasPermission($store, 'purchases.read'));
    }
}
