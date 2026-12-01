<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Product CSV export (P6): the products of the current Products list view, in the CSV import template's format.
 *
 * - Columns, their order, variant grouping (one row per variant, product columns repeated) and value formats are the
 *   import template's (ProductController::sampleCsv). A variable product's own selling_price, stock_qty and
 *   low_stock_threshold columns stay blank, as in the template; its variants carry those values.
 * - Which products: exactly the list view's filters (D-P6-1) - the normal view = active and draft products, the
 *   Archived view (status=archived) = archived products. No result = a header-only file (D-P6-2).
 * - UTF-8 with a byte-order mark (D-P6-3: the unchanged importer removes it before parsing), "\n" line endings like
 *   the sample CSV (D-P6-8).
 * - Quoting follows the importer's own convention (P6 correction, Option B): the backslash escape character, exactly
 *   as the importer reads it (fgetcsv with "\\"). Inside quotes that reader takes the character after a backslash
 *   literally (both are kept), so backslashes pair up: a quote after an ODD run is escaped, a quote after an EVEN run
 *   is not and must be doubled. field() writes exactly that (PHP's fputcsv left a quote after an even run single, which
 *   broke such values). A value ending in an odd number of backslashes gets one trailing space (the guard), so its
 *   closing quote is not read as escaped; the importer trims every cell, so the value comes back exactly. A file
 *   without backslashes is byte-identical to the RFC 4180 output; other values are byte-identical to fputcsv's output
 *   except a quote after an even run of backslashes.
 *   Spreadsheet limitation: Excel, LibreOffice and Google Sheets read RFC 4180 (no escape character), so a value
 *   containing a backslash directly before a quote (\") may show differently there (the quote moved, the row's cells
 *   shifted, or the next row merged into it), and a value ending in an odd number of backslashes shows one trailing
 *   space. The importer reads every value exactly.
 * - Formula protection (agreed): a value of the eight text columns below that starts with = + - @ tab or carriage
 *   return gets a leading apostrophe. Numeric columns are never changed. Re-importing such a value keeps the
 *   apostrophe (D-P6-4).
 * - Build, then send (P6 correction): the whole file is written first, in one read-only consistent snapshot (D-P6-5),
 *   CHUNK products at a time, into a temporary stream (SPOOL_MEMORY bytes in memory, the rest in a temporary file).
 *   The snapshot is closed before anything is sent; the file then goes out with its exact Content-Length. A failure
 *   while building sends no CSV: it is logged and the user is sent back to the Products list (same filters) with an
 *   error message. A transfer cut off after the headers cannot become an error message; its declared Content-Length
 *   lets the browser detect it (unless a proxy or compression removes the header).
 * - The file name's time is India Standard Time (P6 correction), whatever the application's timezone.
 */
final class ProductCsvExport
{
    /** The CSV import template's header (ProductController::sampleCsv), in its order. */
    public const HEADER = [
        'type', 'name', 'sku', 'barcode', 'category', 'description',
        'cost_price', 'selling_price', 'tax_rate', 'stock_qty', 'low_stock_threshold', 'status',
        'variant_attributes', 'variant_sku', 'variant_barcode', 'variant_cost', 'variant_price', 'variant_stock', 'variant_low_stock_threshold',
    ];

    /** The only columns that get formula protection (the approved list). */
    public const PROTECTED_COLUMNS = ['name', 'sku', 'barcode', 'category', 'description', 'variant_attributes', 'variant_sku', 'variant_barcode'];

    /** First characters a spreadsheet may treat as the start of a formula. */
    public const FORMULA_START = ['=', '+', '-', '@', "\t", "\r"];

    /** The list filters the export applies (the same ones ProductController::index applies). */
    public const FILTERS = ['search', 'status', 'category_id'];

    public const CHUNK = 500;
    public const BOM = "\xEF\xBB\xBF";
    public const EOL = "\n";

    /** The importer's escape character (fgetcsv(..., '"', '\\')), also the sample CSV's. */
    public const ESCAPE = '\\';

    /** Bytes of the file kept in memory while it is built; the rest goes to a temporary file. */
    public const SPOOL_MEMORY = 2 * 1024 * 1024;

    /** The file name's timezone (P6 correction): India Standard Time. */
    public const FILENAME_TIMEZONE = 'Asia/Kolkata';

    /** Shown on the Products list when the file could not be built. No technical detail: that goes to the log. */
    public const FAILED_MESSAGE = 'The CSV export could not be created, so nothing was downloaded. Please try again.';

    /**
     * The export response. The complete file is built first and sent only when that succeeded; a failure while
     * building (before any header is sent) is logged and answered with a redirect to the Products list - its filters
     * kept - and an error message, never with a partial CSV.
     */
    public static function download(Store $store, array $filters, bool $withCost = true): Response
    {
        try {
            $file = self::build($store, $filters, $withCost);
        } catch (Throwable $e) {
            report($e);

            return self::failed($store, $filters);
        }

        return self::send($store, $file);
    }

    /**
     * The complete CSV in a temporary stream, positioned at its start. Throws when anything fails; the stream is then
     * closed (its temporary file, if any, goes with it) and the read-only snapshot is already rolled back.
     *
     * @return resource
     */
    public static function build(Store $store, array $filters, bool $withCost = true)
    {
        $query = self::query($store, $filters);
        $file = fopen('php://temp/maxmemory:' . self::SPOOL_MEMORY, 'w+');
        if ($file === false) {
            throw new RuntimeException('The CSV export could not open its temporary file.');
        }
        try {
            self::write($query, $store, $file, $withCost);
            if (!rewind($file)) {
                throw new RuntimeException('The CSV export could not rewind its temporary file.');
            }
        } catch (Throwable $e) {
            fclose($file);
            throw $e;
        }

        return $file;
    }

    /**
     * Sends a built file with its exact Content-Length (a transfer cut off later is detectable by the browser) and
     * closes the stream once it is sent. No database query runs here.
     *
     * @param  resource  $file
     */
    public static function send(Store $store, $file): StreamedResponse
    {
        $size = fstat($file)['size'];
        rewind($file);

        return response()->streamDownload(function () use ($file) {
            try {
                while (!feof($file)) {
                    $chunk = fread($file, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
            } finally {
                fclose($file);
            }
        }, self::filename($store), ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Length' => (string) $size]);
    }

    /** Back to the Products list with the applied filters and the error message. */
    public static function failed(Store $store, array $filters): RedirectResponse
    {
        return redirect()->route('products.index', ['store' => $store] + self::listFilters($filters))->with('error', self::FAILED_MESSAGE);
    }

    /** The applied filters worth carrying back to the list: known keys, non-blank strings only. */
    public static function listFilters(array $filters): array
    {
        $kept = [];
        foreach (self::FILTERS as $key) {
            if (($value = self::filter($filters, $key)) !== null) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    /** products-{store-slug}-{YYYY-MM-DD-HHmm}.csv, the time in India Standard Time (D-P6-7, P6 correction). */
    public static function filename(Store $store): string
    {
        return 'products-' . $store->slug . '-' . now(self::FILENAME_TIMEZONE)->format('Y-m-d-Hi') . '.csv';
    }

    /**
     * The products of the list view (the same filters as ProductController::index): search in name / SKU, status,
     * category; status "archived" = the Archived view (archived products only), otherwise active and draft products.
     */
    public static function query(Store $store, array $filters): Builder
    {
        $archived = self::filter($filters, 'status') === 'archived';
        $query = ($archived ? Product::onlyTrashed() : Product::query())->where('store_id', $store->id);

        if ($search = self::filter($filters, 'search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }
        if (!$archived && ($status = self::filter($filters, 'status'))) {
            $query->where('status', $status);
        }
        if ($categoryId = self::filter($filters, 'category_id')) {
            $query->where('category_id', $categoryId);
        }

        return $query;
    }

    /**
     * Writes the BOM, the header and every product's rows to $out, reading inside one read-only consistent snapshot
     * (its own transaction, unless one is already open - that one is left open). An error is thrown on, after the
     * snapshot is rolled back.
     *
     * @param  resource  $out
     */
    public static function write(Builder $query, Store $store, $out, bool $withCost = true): void
    {
        $own = DB::transactionLevel() === 0;
        try {
            if ($own) {
                if (DB::getDriverName() === 'mysql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY'); // the next transaction only
                }
                DB::beginTransaction(); // every chunk below reads the same snapshot; no locking read is made
            }
            if (fwrite($out, self::BOM) !== strlen(self::BOM)) {
                throw new RuntimeException('The CSV export could not write its file.');
            }
            self::line($out, self::HEADER);
            $query->with([
                'category' => fn ($q) => $q->where('store_id', $store->id)->select('id', 'name'),
                'variants' => fn ($q) => $q->where('store_id', $store->id)->orderBy('id'),
            ])->lazyById(self::CHUNK)->each(function (Product $product) use ($out, $withCost) {
                foreach (self::rows($product, $withCost) as $row) {
                    self::line($out, $row);
                }
            });
        } finally {
            if ($own && DB::transactionLevel() > 0) {
                DB::rollBack(); // ends the read-only snapshot - nothing was written
            }
        }
    }

    /**
     * A product's rows, as cells in HEADER order: one row for a simple product; one per variant for a variable product
     * (its default variant first, so a re-import keeps it the default; then by id), product columns repeated.
     * Orders audit M9: without $withCost (purchases.read) the cost_price / variant_cost cells are empty - the header
     * (the import template) stays the same.
     *
     * @return list<list<string>>
     */
    public static function rows(Product $product, bool $withCost = true): array
    {
        $common = [
            'type' => $product->type,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category' => $product->category?->name,
            'description' => $product->description,
            'cost_price' => $withCost ? $product->cost_price : null,
            'tax_rate' => $product->tax_rate,
            'status' => $product->status,
        ];

        if ($product->type !== 'variable') {
            return [self::cells($common + [
                'selling_price' => $product->selling_price,
                'stock_qty' => $product->stock_qty,
                'low_stock_threshold' => $product->low_stock_threshold,
            ])];
        }

        $variants = $product->variants
            ->sortBy([fn ($a, $b) => (int) $b->is_default <=> (int) $a->is_default, fn ($a, $b) => $a->id <=> $b->id])
            ->values();
        if ($variants->isEmpty()) {
            return [self::cells($common)];
        }

        return $variants->map(fn (ProductVariant $v) => self::cells($common + [
            'variant_attributes' => self::attributes($v->getAttribute('attributes')),
            'variant_sku' => $v->sku,
            'variant_barcode' => $v->barcode,
            'variant_cost' => $withCost ? $v->cost_price : null,
            'variant_price' => $v->price,
            'variant_stock' => $v->stock_qty,
            'variant_low_stock_threshold' => $v->low_stock_threshold,
        ]))->all();
    }

    /** A spreadsheet-safe text value: a leading apostrophe when it starts like a formula. */
    public static function protect(string $value): string
    {
        return $value !== '' && in_array($value[0], self::FORMULA_START, true) ? "'" . $value : $value;
    }

    /**
     * The trailing-backslash guard (Option B): a value ending in an odd number of backslashes gets one space, so the
     * importer does not read its closing quote as escaped. The importer trims every cell: the value comes back exactly.
     */
    public static function guard(string $value): string
    {
        $trailing = strlen($value) - strlen(rtrim($value, self::ESCAPE));

        return $trailing % 2 === 1 ? $value . ' ' : $value;
    }

    /** The import's "Key:Value|Key:Value" format. */
    private static function attributes(mixed $attributes): string
    {
        $parts = [];
        foreach (is_array($attributes) ? $attributes : [] as $key => $value) {
            if ($value !== null && $value !== '' && !is_array($value)) {
                $parts[] = $key . ':' . $value;
            }
        }

        return implode('|', $parts);
    }

    /** Values in HEADER order as text (null = blank); protection on the protected columns only. */
    private static function cells(array $values): array
    {
        return array_map(function (string $column) use ($values) {
            $text = ($values[$column] ?? null) === null ? '' : (string) $values[$column];

            return in_array($column, self::PROTECTED_COLUMNS, true) ? self::protect($text) : $text;
        }, self::HEADER);
    }

    /** One filter value as the list reads it: a string, or null (missing, blank or not a string). */
    private static function filter(array $filters, string $key): ?string
    {
        $value = $filters[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * One CSV value in the importer's convention. It is quoted when fputcsv would quote it (it contains the delimiter,
     * the quote, the backslash, a line break, a tab or a space); inside the quotes it mirrors how the importer's reader
     * pairs backslashes: the character after a backslash is written as is (the reader keeps both), every other quote is
     * doubled. Values ending in an odd run of backslashes have already been given the guard's space.
     */
    private static function field(string $value): string
    {
        if (strpbrk($value, ",\"\\\n\r\t ") === false) {
            return $value;
        }
        if (!str_contains($value, self::ESCAPE)) {
            return '"' . str_replace('"', '""', $value) . '"'; // no backslash: every quote doubled, as fputcsv does
        }
        $quoted = '';
        $taken = false; // the previous character was a backslash that takes this one
        for ($i = 0, $length = strlen($value); $i < $length; $i++) {
            $char = $value[$i];
            if ($taken) {
                $quoted .= $char;
                $taken = false;
            } elseif ($char === self::ESCAPE) {
                $quoted .= $char;
                $taken = true;
            } elseif ($char === '"') {
                $quoted .= '""';
            } else {
                $quoted .= $char;
            }
        }

        return '"' . $quoted . '"';
    }

    /** One CSV record in the importer's convention (field(), after the guard), the sample CSV's "\n" line ending. */
    private static function line($out, array $cells): void
    {
        $record = implode(',', array_map(fn (string $cell) => self::field(self::guard($cell)), $cells)) . self::EOL;
        if (fwrite($out, $record) !== strlen($record)) {
            throw new RuntimeException('The CSV export could not write its file.');
        }
    }
}
