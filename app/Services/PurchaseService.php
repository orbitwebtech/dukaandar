<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Store;
use App\Models\User;
use App\Support\FiniteNumber;
use App\Support\ProductPriceLimits;
use App\Support\PurchaseAmountLimits;
use App\Support\StoreLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Multi-item purchase bills.
 *
 * Each submitted "card" has a `mode`:
 *   expense       - normal purchase line (no product, no stock); qty is optional - left empty it is saved as NULL and
 *                   the line amount is the cost
 *   new_simple    - create a new simple product from this card
 *   new_variable  - create a new variable product (+ variants with qty > 0)
 *   existing_simple - add stock to an EXISTING simple product of this store (Phase 6a); optionally
 *                   sets its cost_price to this cost (update_cost_price, default on) and its
 *                   selling_price (needs products.update). Never changes tax_rate or status.
 *   existing_variable - add stock to EXISTING variants of an existing variable product (Phase 6b):
 *                   rows {variant_id, qty, cost, update_cost_price, selling_price}; blank / zero qty
 *                   rows are skipped; per variant the same cost / selling price rules as existing_simple.
 *                   One line per purchased variant. No variants are created; parent stock is untouched.
 *   saved_product - an already-saved product line; only qty / cost / GST may change
 *
 * A card with an `id` refers to a saved purchase_items row of this purchase.
 * Sending mode new_simple / new_variable WITH the id of a saved expense row
 * converts that expense line into a product (approved Expense -> Product conversion).
 *
 * Phase gates: new SIMPLE (Phase 4) and new VARIABLE (Phase 5) product cards without an id
 * are enabled. The switches are kept so either can be turned off again if needed.
 */
class PurchaseService
{
    public const MODE_EXPENSE = 'expense';
    public const MODE_NEW_SIMPLE = 'new_simple';
    public const MODE_NEW_VARIABLE = 'new_variable';
    public const MODE_SAVED_PRODUCT = 'saved_product';
    public const MODE_EXISTING_SIMPLE = 'existing_simple';
    public const MODE_EXISTING_VARIABLE = 'existing_variable';

    public const MODES = [self::MODE_EXPENSE, self::MODE_NEW_SIMPLE, self::MODE_NEW_VARIABLE, self::MODE_SAVED_PRODUCT, self::MODE_EXISTING_SIMPLE, self::MODE_EXISTING_VARIABLE];

    /** Upper bound on variant rows sent for one existing variable product. */
    public const MAX_EXISTING_VARIANT_ROWS = 500;

    public const LOW_STOCK_THRESHOLD = 5;
    public const MAX_VARIANTS = 100;

    /** Comparison keys of the SKUs / barcodes typed on the bill being saved (see checkDuplicates()). */
    private array $reservedCodes = [];

    public function __construct(private SkuService $skus, private StockService $stock)
    {
    }

    /** Phase gates for product cards that are NOT conversions of a saved expense line. */
    private const ALLOW_NEW_SIMPLE_CARDS = true;    // Phase 4
    private const ALLOW_NEW_VARIABLE_CARDS = true;  // Phase 5

    // ------------------------------------------------------------------
    // Public API
    // ------------------------------------------------------------------

    public function create(Store $store, User $user, array $header, array $cards): Purchase
    {
        $cards = $this->validateCards($cards);

        $this->rejectSavedReferencesOnCreate($cards);

        return DB::transaction(function () use ($store, $user, $header, $cards) {
            $this->lockStoreIfCreatingProducts($store, $cards, []);
            $this->rejectGatedProductCards($cards, []);
            $this->checkDuplicates($store, $cards);
            $cards = $this->resolveExistingProducts($store, $user, $cards, collect());

            $purchase = $store->purchases()->create([
                'recorded_by' => $user->id,
                'supplier' => $header['supplier'] ?? null,
                'purchase_date' => $header['purchase_date'],
                'notes' => $header['notes'] ?? null,
                'subtotal' => 0,
                'gst_amount' => 0,
                'total' => 0,
            ]);

            foreach ($cards as $i => $card) {
                $this->saveNewCard($store, $purchase, $card, $i + 1);
            }

            $this->recalculateTotals($purchase);

            return $purchase->fresh('items');
        });
    }

    public function update(Store $store, Purchase $purchase, array $header, array $cards, ?User $user = null): Purchase
    {
        $cards = $this->validateCards($cards);

        return DB::transaction(function () use ($store, $purchase, $header, $cards, $user) {
            // Serialise edits of the same bill (also the double-submit guard).
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $this->ensureItemsUnlocked($purchase);

            $saved = $purchase->items()->get()->keyBy('id');

            $this->checkSubmittedIds($cards, $saved);
            $this->lockStoreIfCreatingProducts($store, $cards, $saved);
            $this->lockStockRowsInOrder($store, $cards, $saved);
            $this->rejectGatedProductCards($cards, $saved);
            $this->checkDuplicates($store, $cards);
            $cards = $this->resolveExistingProducts($store, $user, $cards, $saved);

            $purchase->update([
                'supplier' => $header['supplier'] ?? null,
                'purchase_date' => $header['purchase_date'],
                'notes' => $header['notes'] ?? null,
            ]);

            $keptIds = [];
            foreach ($cards as $i => $card) {
                $groupNo = $i + 1;
                $keptIds = array_merge($keptIds, $this->saveCardOnUpdate($store, $purchase, $card, $saved, $groupNo));
            }

            // Saved expense lines that were not submitted are removed.
            // (Saved product lines can't reach this point: checkSubmittedIds rejects their removal.)
            $purchase->items()
                ->where('item_type', PurchaseItem::TYPE_EXPENSE)
                ->whereNotIn('id', $keptIds ?: [0])
                ->delete();

            $this->recalculateTotals($purchase);

            return $purchase->fresh('items');
        });
    }

    /**
     * @throws RuntimeException when the purchase contains product lines (deletion deferred).
     */
    public function delete(Purchase $purchase): void
    {
        DB::transaction(function () use ($purchase) {
            $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasProductItems()) {
                throw new RuntimeException("Purchases with product items can't be deleted yet.");
            }

            $locked->delete(); // purchase_items cascade
        });
    }

    /**
     * Give a legacy purchase (saved before line items existed) its single expense line.
     * Idempotent: does nothing when the purchase already has items.
     */
    public function ensureItems(Purchase $purchase): bool
    {
        return DB::transaction(function () use ($purchase) {
            $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            return $this->ensureItemsUnlocked($locked);
        });
    }

    /**
     * Line maths shared by every item type. $qty null: an expense line without a quantity - its cost is the line amount
     * (product lines always have a quantity).
     */
    public static function lineTotals(?int $qty, float $cost, float $gstPercent): array
    {
        $subtotal = round($qty === null ? $cost : $qty * $cost, 2);
        $gst = round($subtotal * $gstPercent / 100, 2);

        return ['subtotal' => $subtotal, 'gst_amount' => $gst, 'total' => round($subtotal + $gst, 2)];
    }

    // ------------------------------------------------------------------
    // Validation
    // ------------------------------------------------------------------

    /** Per-card field validation; errors are keyed items.{i}.field. Returns cleaned cards. */
    private function validateCards(array $cards): array
    {
        $errors = [];
        $clean = [];

        foreach (array_values($cards) as $i => $card) {
            $card = is_array($card) ? $card : [];
            $mode = $card['mode'] ?? null;

            // P1: `bail` on every number field, plus the finite check right after `numeric`: a JSON 1e400 arrives as INF,
            // which the min / max rules can't compare (an HTTP 500); it is refused as "must be an integer" / "must be a number"
            $rules = ['id' => 'bail|nullable|integer|min:1'];
            $finite = FiniteNumber::rule();
            $money = fn (string $presence) => ['bail', $presence, 'numeric', $finite, 'min:0', 'max:9999999999.99'];
            $qty = fn (string $presence) => "bail|$presence|integer|min:1|max:1000000";
            $gst = ['bail', 'nullable', 'numeric', $finite, 'min:0', 'max:100'];
            // Product price limits: a selling price written to a product at most ₹10,00,000; a new card's cost becomes the
            // product's / variant's cost price, so at most its column's ₹9,99,99,999.99 (existing cards: see below)
            $selling = fn (string $presence) => ProductPriceLimits::sellingRules($presence, ProductPriceLimits::SELLING_PRICE_TOO_LARGE);
            $productCost = fn (string $presence) => ProductPriceLimits::costRules($presence, ProductPriceLimits::PURCHASE_NEW_COST_TOO_LARGE);
            $messages = [];

            switch ($mode) {
                case self::MODE_EXPENSE:
                    // Qty is optional on an expense line (no product, no stock); left empty it is saved as NULL - see below
                    $rules += ['name' => 'required|string|max:255', 'qty' => $qty('nullable'), 'cost' => $money('required'), 'gst_percent' => $gst];
                    break;
                case self::MODE_NEW_SIMPLE:
                    $rules += [
                        'name' => 'required|string|max:255', 'qty' => $qty('required'), 'cost' => $productCost('required'), 'gst_percent' => $gst,
                        'category_id' => 'nullable|integer', 'sku' => 'nullable|string|max:100', 'barcode' => 'nullable|string|max:100',
                        'selling_price' => $selling('required'),
                        'allow_duplicate_name' => 'nullable|boolean',
                    ];
                    $messages = ['cost.max' => ProductPriceLimits::PURCHASE_NEW_COST_TOO_LARGE, 'selling_price.max' => ProductPriceLimits::SELLING_PRICE_TOO_LARGE];
                    break;
                case self::MODE_NEW_VARIABLE:
                    $rules += [
                        'name' => 'required|string|max:255', 'gst_percent' => $gst, 'category_id' => 'nullable|integer',
                        'allow_duplicate_name' => 'nullable|boolean',
                        'attributes' => 'required|array|min:1|max:5',
                        'attributes.*.name' => 'required|string|max:50',
                        'attributes.*.values' => 'required|array|min:1|max:50',
                        'attributes.*.values.*' => 'nullable|string|max:50', // blanks are dropped by normalizeVariableCard()
                        'variants' => 'required|array|min:1|max:' . self::MAX_VARIANTS,
                        'variants.*.attributes' => 'required|array',
                        'variants.*.qty' => 'bail|nullable|integer|min:0|max:1000000',
                        'variants.*.cost' => $productCost('nullable'),
                        'variants.*.selling_price' => $selling('nullable'),
                        'variants.*.sku' => 'nullable|string|max:100',
                        'variants.*.barcode' => 'nullable|string|max:100',
                    ];
                    $messages = ['variants.*.cost.max' => ProductPriceLimits::PURCHASE_NEW_COST_TOO_LARGE, 'variants.*.selling_price.max' => ProductPriceLimits::SELLING_PRICE_TOO_LARGE];
                    break;
                case self::MODE_EXISTING_SIMPLE:
                    $rules = [
                        'id' => 'prohibited', // only brand-new cards; saved lines come back as saved_product
                        'product_id' => 'bail|required|integer|min:1',
                        'qty' => $qty('required'), 'cost' => $money('required'), 'gst_percent' => $gst,
                        'update_cost_price' => 'nullable|boolean',
                        'selling_price' => $selling('nullable'),
                    ];
                    $messages = ['selling_price.max' => ProductPriceLimits::SELLING_PRICE_TOO_LARGE];
                    break;
                case self::MODE_EXISTING_VARIABLE:
                    $rules = [
                        'id' => 'prohibited',
                        'product_id' => 'bail|required|integer|min:1',
                        'gst_percent' => $gst,
                        'variants' => 'required|array|min:1|max:' . self::MAX_EXISTING_VARIANT_ROWS,
                        'variants.*.variant_id' => 'bail|required|integer|min:1',
                        'variants.*.qty' => 'bail|nullable|integer|min:0|max:1000000',
                        'variants.*.cost' => $money('nullable'),
                        'variants.*.update_cost_price' => 'nullable|boolean',
                        'variants.*.selling_price' => $selling('nullable'),
                    ];
                    $messages = ['variants.*.selling_price.max' => ProductPriceLimits::SELLING_PRICE_TOO_LARGE];
                    break;
                case self::MODE_SAVED_PRODUCT:
                    $rules += [
                        'qty' => $qty('nullable'), 'cost' => $money('nullable'), 'gst_percent' => $gst,
                        'lines' => 'nullable|array|max:' . self::MAX_EXISTING_VARIANT_ROWS,
                        'lines.*.id' => 'bail|required|integer|min:1',
                        'lines.*.qty' => $qty('required'),
                        'lines.*.cost' => $money('required'),
                    ];
                    break;
                default:
                    $errors["items.$i.mode"] = ['Invalid item type.'];
                    continue 2;
            }

            $v = Validator::make($card, $rules, $messages + [
                'id.prohibited' => 'Existing products can only be added as new items.',
                'product_id.required' => 'Select a product.',
            ]);
            if ($v->fails()) {
                foreach ($v->errors()->messages() as $field => $msgs) {
                    $errors["items.$i.$field"] = $msgs;
                }
                continue;
            }

            if ($mode === self::MODE_EXPENSE && trim((string) ($card['qty'] ?? '')) === '') {
                // No quantity entered: it stays empty (saved as NULL) and the line amount is the cost (lineTotals()).
                // '' / spaces only get here when the service is called directly (the request middleware makes them null).
                $card['qty'] = null;
            }

            if ($mode === self::MODE_NEW_VARIABLE) {
                $card = $this->normalizeVariableCard($card, $i, $errors);
            }

            if (in_array($mode, [self::MODE_NEW_SIMPLE, self::MODE_NEW_VARIABLE], true)) {
                // Strict: only a real true / 1 confirms a separate product with an already-used name.
                $card['allow_duplicate_name'] = filter_var($card['allow_duplicate_name'] ?? false, FILTER_VALIDATE_BOOLEAN);
            }

            if ($mode === self::MODE_EXISTING_SIMPLE) {
                // Cost price update is ON unless explicitly turned off. Blank selling price = keep current.
                $card['update_cost_price'] = !array_key_exists('update_cost_price', $card) || $card['update_cost_price'] === null
                    || filter_var($card['update_cost_price'], FILTER_VALIDATE_BOOLEAN);
                if ($card['update_cost_price'] && ProductPriceLimits::costTooLarge($card['cost'])) {
                    // ticked, the cost is also written to the product's cost price: its column's limit applies
                    $errors["items.$i.cost"] = [ProductPriceLimits::PURCHASE_UPDATE_COST_TOO_LARGE];
                }
                $card['selling_price'] = isset($card['selling_price']) && $card['selling_price'] !== ''
                    ? round((float) $card['selling_price'], 2)
                    : null;
            }

            if ($mode === self::MODE_EXISTING_VARIABLE) {
                $card = $this->normalizeExistingVariableCard($card, $i, $errors);
            }

            $clean[$i] = $card;
        }

        if (!$errors) {
            // P2: the calculated amounts must fit their DECIMAL(12,2) columns - checked here, before the transaction, on
            // exactly the line amounts the writers will store (lineTotals()) and their sums (the bill)
            $errors = PurchaseAmountLimits::refusal($this->lineAmounts($clean));
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * P2: every line the cleaned cards will write, keyed by the error key of its quantity field, with its amounts from
     * lineTotals() - the same qty / cost / GST each writer passes: one line per expense / new simple / existing simple
     * card (items.N.qty), per variant row with a quantity (items.N.variants.ROW.qty, the submitted row index) and per
     * saved product line (items.N.lines.L.qty, or items.N.qty for a saved simple line).
     */
    private function lineAmounts(array $cards): array
    {
        $lines = [];
        foreach ($cards as $i => $card) {
            $gst = (float) ($card['gst_percent'] ?? 0);
            switch ($card['mode']) {
                case self::MODE_NEW_VARIABLE:
                case self::MODE_EXISTING_VARIABLE:
                    foreach ($card['variants'] as $row) { // rows with a quantity only (normalised)
                        $lines["items.$i.variants.{$row['row']}.qty"] = self::lineTotals((int) $row['qty'], (float) $row['cost'], $gst);
                    }
                    break;
                case self::MODE_SAVED_PRODUCT:
                    if (!empty($card['lines'])) {
                        foreach ($card['lines'] as $l => $line) {
                            $lines["items.$i.lines.$l.qty"] = self::lineTotals((int) $line['qty'], (float) $line['cost'], $gst);
                        }
                    } else {
                        $lines["items.$i.qty"] = self::lineTotals((int) ($card['qty'] ?? 0), (float) ($card['cost'] ?? 0), $gst);
                    }
                    break;
                default: // expense (its qty may be empty: null), new simple, existing simple
                    $lines["items.$i.qty"] = self::lineTotals(isset($card['qty']) ? (int) $card['qty'] : null, (float) $card['cost'], $gst);
            }
        }

        return $lines;
    }

    /**
     * Normalises attributes/values, checks every variant row is a real, unique combination,
     * keeps only rows with qty > 0 and requires cost + selling price on them.
     */
    private function normalizeVariableCard(array $card, int $i, array &$errors): array
    {
        $attrs = [];
        $seenNames = [];
        foreach ($card['attributes'] as $a => $attr) {
            $name = trim($attr['name']);
            $key = mb_strtolower($name);
            if ($name === '' || isset($seenNames[$key])) {
                $errors["items.$i.attributes.$a.name"] = ['Attribute names must be filled in and unique.'];
                continue;
            }
            $seenNames[$key] = true;

            $values = [];
            foreach ($attr['values'] as $value) {
                $value = trim((string) $value);
                if ($value !== '' && !isset($values[mb_strtolower($value)])) {
                    $values[mb_strtolower($value)] = $value; // keep first spelling
                }
            }
            if (!$values) {
                $errors["items.$i.attributes.$a.values"] = ['Add at least one value.'];
                continue;
            }
            $attrs[] = ['name' => $name, 'values' => $values];
        }

        $combos = 1;
        foreach ($attrs as $attr) {
            $combos *= count($attr['values']);
        }
        if ($combos > self::MAX_VARIANTS) {
            $errors["items.$i.attributes"] = ['Too many combinations (' . $combos . '). The maximum is ' . self::MAX_VARIANTS . ' variants per product.'];
        }
        if (isset($errors["items.$i.attributes"]) || array_filter(array_keys($errors), fn ($k) => str_starts_with($k, "items.$i.attributes"))) {
            return $card;
        }

        $variants = [];
        $seenCombos = [];
        foreach ($card['variants'] as $r => $row) {
            $qty = (int) ($row['qty'] ?? 0);
            if ($qty <= 0) {
                continue; // blank / zero quantity rows are skipped by design
            }

            // Map the row's attributes onto the declared attributes (case-insensitive), in declared order.
            $given = [];
            foreach ((array) $row['attributes'] as $k => $v) {
                $given[mb_strtolower(trim((string) $k))] = mb_strtolower(trim((string) $v));
            }
            $canonical = [];
            $valid = count($given) === count($attrs);
            foreach ($attrs as $attr) {
                $k = mb_strtolower($attr['name']);
                if (!$valid || !isset($given[$k], $attr['values'][$given[$k]])) {
                    $valid = false;
                    break;
                }
                $canonical[$attr['name']] = $attr['values'][$given[$k]];
            }
            if (!$valid) {
                $errors["items.$i.variants.$r.attributes"] = ['This variant does not match the attributes above. Please regenerate the variants.'];
                continue;
            }

            $comboKey = mb_strtolower(json_encode($canonical, JSON_UNESCAPED_UNICODE));
            if (isset($seenCombos[$comboKey])) {
                $errors["items.$i.variants.$r.attributes"] = ['Duplicate variant.'];
                continue;
            }
            $seenCombos[$comboKey] = true;

            if (!isset($row['cost']) || $row['cost'] === '') {
                $errors["items.$i.variants.$r.cost"] = ['Cost is required for variants with a quantity.'];
            }
            if (!isset($row['selling_price']) || $row['selling_price'] === '') {
                $errors["items.$i.variants.$r.selling_price"] = ['Selling price is required for variants with a quantity.'];
            }

            $variants[] = [
                'row' => $r,
                'attributes' => $canonical,
                'qty' => $qty,
                'cost' => (float) ($row['cost'] ?? 0),
                'selling_price' => (float) ($row['selling_price'] ?? 0),
                'sku' => trim((string) ($row['sku'] ?? '')),
                'barcode' => trim((string) ($row['barcode'] ?? '')),
            ];
        }

        if (!$variants && !array_filter(array_keys($errors), fn ($k) => str_starts_with($k, "items.$i.variants"))) {
            $errors["items.$i.variants"] = ['Enter a quantity for at least one variant.'];
        }

        $card['attributes'] = $attrs;
        $card['variants'] = $variants;

        return $card;
    }

    /**
     * Existing variable product card: keeps only rows with qty > 0 (blank / zero rows are skipped),
     * requires a cost on them, rejects a variant listed twice, and needs at least one row with qty.
     * Rows keep their submitted index (`row`) so errors point at the right grid row.
     */
    private function normalizeExistingVariableCard(array $card, int $i, array &$errors): array
    {
        $rows = [];
        $seen = [];
        foreach ($card['variants'] as $r => $row) {
            $variantId = (int) $row['variant_id'];
            if (isset($seen[$variantId])) {
                $errors["items.$i.variants.$r.variant_id"] = ['This variant is listed more than once.'];
                continue;
            }
            $seen[$variantId] = true;

            $qty = (int) ($row['qty'] ?? 0);
            if ($qty <= 0) {
                continue; // blank / zero quantity rows are skipped by design
            }
            if (!isset($row['cost']) || $row['cost'] === '') {
                $errors["items.$i.variants.$r.cost"] = ['Cost is required for variants with a quantity.'];
                continue;
            }
            $updateCost = !array_key_exists('update_cost_price', $row) || $row['update_cost_price'] === null
                || filter_var($row['update_cost_price'], FILTER_VALIDATE_BOOLEAN);
            if ($updateCost && ProductPriceLimits::costTooLarge($row['cost'])) {
                // ticked, the cost is also written to the variant's cost price: its column's limit applies
                $errors["items.$i.variants.$r.cost"] = [ProductPriceLimits::PURCHASE_UPDATE_COST_TOO_LARGE];
                continue;
            }

            $rows[] = [
                'row' => $r,
                'variant_id' => $variantId,
                'qty' => $qty,
                'cost' => (float) $row['cost'],
                'update_cost_price' => $updateCost,
                'selling_price' => isset($row['selling_price']) && $row['selling_price'] !== '' ? round((float) $row['selling_price'], 2) : null,
            ];
        }

        if (!$rows && !array_filter(array_keys($errors), fn ($k) => str_starts_with($k, "items.$i.variants"))) {
            $errors["items.$i.variants"] = ['Enter a quantity for at least one variant.'];
        }

        $card['variants'] = $rows;

        return $card;
    }

    /** Ids must belong to this purchase, appear once, match the saved type, and saved product lines can't be removed. */
    private function checkSubmittedIds(array $cards, $saved): void
    {
        $errors = [];
        $seen = [];

        $claim = function (int $id, string $key) use (&$seen, &$errors, $saved): ?PurchaseItem {
            if (!$saved->has($id)) {
                $errors[$key] = ['This item does not belong to this purchase. Please reload the page.'];
                return null;
            }
            if (isset($seen[$id])) {
                $errors[$key] = ['This item was submitted twice.'];
                return null;
            }
            $seen[$id] = true;
            return $saved->get($id);
        };

        foreach ($cards as $i => $card) {
            $mode = $card['mode'];

            if ($mode === self::MODE_SAVED_PRODUCT) {
                if (!empty($card['lines'])) {
                    $groupNo = null;
                    foreach ($card['lines'] as $l => $line) {
                        $item = $claim((int) $line['id'], "items.$i.lines.$l.id");
                        if (!$item) continue;
                        if (!$item->isVariantLine() || ($groupNo !== null && $item->group_no !== $groupNo)) {
                            $errors["items.$i.lines.$l.id"] = ['This line does not belong to this product. Please reload the page.'];
                        }
                        $groupNo = $item->group_no;
                    }
                } elseif (!empty($card['id'])) {
                    $item = $claim((int) $card['id'], "items.$i.id");
                    if ($item && !in_array($item->item_type, [PurchaseItem::TYPE_NEW_SIMPLE, PurchaseItem::TYPE_EXISTING_SIMPLE], true)) {
                        $errors["items.$i.id"] = ['This item is not a saved simple product line. Please reload the page.'];
                    }
                    if ($item && (!isset($card['qty']) || !isset($card['cost']))) {
                        $errors["items.$i.qty"] = ['Quantity and cost are required.'];
                    }
                } else {
                    $errors["items.$i.id"] = ['Missing saved item reference. Please reload the page.'];
                }
                continue;
            }

            if (!empty($card['id'])) {
                $item = $claim((int) $card['id'], "items.$i.id");
                if ($item && $item->item_type !== PurchaseItem::TYPE_EXPENSE) {
                    // Expense edit or Expense -> Product conversion of a line that is no longer an expense:
                    // a stale or repeated submission. Never create a second product.
                    $errors["items.$i.id"] = ['This item has already been saved as a product. Please reload the purchase.'];
                }
            }
        }

        // Saved product lines must all still be present (removal is blocked for now).
        foreach ($saved as $id => $item) {
            if ($item->isProduct() && !isset($seen[$id])) {
                $errors['items'] = ["Product items can't be removed from a purchase yet (\"{$item->item_name}\")."];
                break;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** A brand-new purchase has no saved lines, so ids / saved_product cards are invalid there. */
    private function rejectSavedReferencesOnCreate(array $cards): void
    {
        $errors = [];
        foreach ($cards as $i => $card) {
            if (!empty($card['id']) || $card['mode'] === self::MODE_SAVED_PRODUCT) {
                $errors["items.$i.id"] = ['A new purchase cannot reference saved items.'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Phase gates: which product types may be created from a brand-new card (no saved line behind it). */
    private function rejectGatedProductCards(array $cards, $saved): void
    {
        $errors = [];
        foreach ($cards as $i => $card) {
            if (!empty($card['id'])) {
                continue; // conversion of a saved expense line: always allowed
            }
            if ($card['mode'] === self::MODE_NEW_SIMPLE && !self::ALLOW_NEW_SIMPLE_CARDS) {
                $errors["items.$i.mode"] = ['Creating a simple product from a new item is not available yet.'];
            }
            if ($card['mode'] === self::MODE_NEW_VARIABLE && !self::ALLOW_NEW_VARIABLE_CARDS) {
                $errors["items.$i.mode"] = ['Creating a variable product from a new item is not available yet.'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Lock the store row while products are being created, so duplicate checks can't race. */
    /**
     * Bill edit (Issue #5): lock every product, then every variant, whose stock this edit may change - the
     * bill's saved product lines and its existing-product cards - each in ascending id order, before any
     * stock moves. That is the lock order of every stock flow (orders, product edits, Adjust Stock); a saved
     * variant line used to lock its variant first and then its product, line by line. Rows of other stores
     * are not locked here (resolveExistingProducts() still rejects them); rows already held are re-locked
     * there without waiting.
     */
    private function lockStockRowsInOrder(Store $store, array $cards, $saved): void
    {
        $productIds = [];
        $variantIds = [];
        foreach ($saved as $item) {
            if ($item->isProduct() && $item->product_id) {
                $productIds[] = (int) $item->product_id;
                if ($item->variant_id) {
                    $variantIds[] = (int) $item->variant_id;
                }
            }
        }
        foreach ($cards as $card) {
            if (in_array($card['mode'], [self::MODE_EXISTING_SIMPLE, self::MODE_EXISTING_VARIABLE], true) && !empty($card['product_id'])) {
                $productIds[] = (int) $card['product_id'];
            }
            if ($card['mode'] === self::MODE_EXISTING_VARIABLE) {
                foreach ((array) ($card['variants'] ?? []) as $row) {
                    if (!empty($row['variant_id'])) {
                        $variantIds[] = (int) $row['variant_id'];
                    }
                }
            }
        }

        $productIds = array_values(array_unique($productIds));
        $variantIds = array_values(array_unique($variantIds));
        sort($productIds);
        sort($variantIds);

        if ($productIds) {
            Product::withTrashed()->where('store_id', $store->id)->whereIn('id', $productIds)
                ->orderBy('id')->lockForUpdate()->get(['id']);
        }
        if ($variantIds) {
            ProductVariant::where('store_id', $store->id)->whereIn('id', $variantIds)
                ->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    private function lockStoreIfCreatingProducts(Store $store, array $cards, $saved): void
    {
        foreach ($cards as $card) {
            if (in_array($card['mode'], [self::MODE_NEW_SIMPLE, self::MODE_NEW_VARIABLE], true)) {
                // Store Lock A2: the store's catalog lock row (the SKU lock); the store row only if that row is missing
                if (!StoreLock::tryHold($store, StoreLock::CATALOG)) {
                    Store::whereKey($store->id)->lockForUpdate()->first();
                }
                return;
            }
        }
    }

    /** Duplicate product names, SKUs and barcodes: against this store's products/variants and within the bill. */
    private function checkDuplicates(Store $store, array $cards): void
    {
        $errors = [];
        $names = [];
        $codes = [];

        foreach ($cards as $i => $card) {
            if (!in_array($card['mode'], [self::MODE_NEW_SIMPLE, self::MODE_NEW_VARIABLE], true)) {
                continue;
            }

            // Category must belong to this store.
            if (!empty($card['category_id']) && !$store->categories()->whereKey($card['category_id'])->exists()) {
                $errors["items.$i.category_id"] = ['The selected category is invalid.'];
            }

            // Product names are labels, not identifiers: a name that is already used (in the store or
            // earlier on this bill) is allowed, but only when the card explicitly confirms creating a
            // separate product (allow_duplicate_name). Without it nothing is created silently.
            $name = trim($card['name']);
            $key = mb_strtolower($name);
            if (empty($card['allow_duplicate_name'])) {
                if (isset($names[$key])) {
                    $errors["items.$i.name"] = ["Duplicate product name in this bill: \"$name\" (items " . ($names[$key] + 1) . ' and ' . ($i + 1) . '). Confirm "Create as a separate product" to keep both, or use one item.'];
                } elseif (Product::where('store_id', $store->id)->whereRaw('LOWER(TRIM(name)) = ?', [$key])->exists()) {
                    $errors["items.$i.name"] = ["A product named \"$name\" already exists in this store. Choose \"Use Existing Product Instead\", confirm \"Create as a separate product\", or use a different name."];
                }
            }
            $names[$key] ??= $i;

            $fieldCodes = [];
            if ($card['mode'] === self::MODE_NEW_SIMPLE) {
                $fieldCodes["items.$i.sku"] = $card['sku'] ?? '';
                $fieldCodes["items.$i.barcode"] = $card['barcode'] ?? '';
            } else {
                foreach ($card['variants'] as $variant) {
                    $fieldCodes["items.$i.variants.{$variant['row']}.sku"] = $variant['sku'];
                    $fieldCodes["items.$i.variants.{$variant['row']}.barcode"] = $variant['barcode'];
                }
            }

            foreach ($fieldCodes as $field => $code) {
                $code = trim((string) $code);
                if ($code === '') continue;
                $codeKey = mb_strtolower($code);

                if (isset($codes[$codeKey])) {
                    $errors[$field] = ["\"$code\" is used more than once in this bill."];
                } elseif ($this->codeExists($store, $codeKey)) {
                    $errors[$field] = ["\"$code\" is already used as a SKU or barcode in this store."];
                }
                $codes[$codeKey] = true;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // Codes typed on this bill: a generated SKU must not take one of them either.
        $this->reservedCodes = array_keys($codes);
    }

    /**
     * Existing-product cards (simple: Phase 6a, variable: Phase 6b). The product must be of THIS
     * store and of the card's type; every variant must belong to that product (and store). Product
     * and variant rows are locked for the rest of the transaction. A product may appear only once
     * in the bill (including the bill's saved product lines), which also rules out duplicate
     * variants, and any selling price change needs products.update.
     * Returns the cards with the locked Product as `_product` (and variants as `_variants`).
     */
    private function resolveExistingProducts(Store $store, ?User $user, array $cards, $saved): array
    {
        $existingModes = [self::MODE_EXISTING_SIMPLE => 'simple', self::MODE_EXISTING_VARIABLE => 'variable'];
        $ids = [];
        $variantIds = [];
        foreach ($cards as $card) {
            if (isset($existingModes[$card['mode']])) {
                $ids[] = (int) $card['product_id'];
            }
            if ($card['mode'] === self::MODE_EXISTING_VARIABLE) {
                $variantIds = array_merge($variantIds, array_column($card['variants'], 'variant_id'));
            }
        }
        if (!$ids) {
            return $cards;
        }

        $products = Product::where('store_id', $store->id)->whereIn('id', array_unique($ids))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $variants = $variantIds
            ? ProductVariant::where('store_id', $store->id)->whereIn('id', array_unique($variantIds))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id')
            : collect();

        // Products already on this bill as saved product lines.
        $onBill = [];
        foreach ($saved as $item) {
            if ($item->product_id && $item->isProduct()) {
                $onBill[$item->product_id] = $item->group_no;
            }
        }

        $canChangeSellingPrice = $user && $user->hasPermission($store, 'products.update');
        $noPermission = ["You don't have permission to change selling prices. Leave it blank to keep the current price."];
        $errors = [];
        $seen = [];

        foreach ($cards as $i => $card) {
            if (!isset($existingModes[$card['mode']])) {
                continue;
            }
            $id = (int) $card['product_id'];
            $product = $products->get($id);

            if (!$product) {
                // Unknown id or another store's product: same message, nothing about the other store is revealed.
                $errors["items.$i.product_id"] = ['The selected product is not available in this store.'];
                continue;
            }
            if ($product->type !== $existingModes[$card['mode']]) {
                $errors["items.$i.product_id"] = [$product->type === 'variable'
                    ? 'This is a variable product. Please pick it again so its variants are shown.'
                    : 'This is a simple product. Please pick it again.'];
                continue;
            }
            if (isset($seen[$id]) || isset($onBill[$id])) {
                $errors["items.$i.product_id"] = ["\"{$product->name}\" is already in this bill. Change the quantity on that item instead."];
                continue;
            }
            $seen[$id] = true;

            if ($card['mode'] === self::MODE_EXISTING_SIMPLE) {
                if ($card['selling_price'] !== null && !$canChangeSellingPrice) {
                    $errors["items.$i.selling_price"] = $noPermission;
                    continue;
                }
                $cards[$i]['_product'] = $product;
                continue;
            }

            $own = [];
            foreach ($card['variants'] as $row) {
                $variant = $variants->get($row['variant_id']);
                if (!$variant || (int) $variant->product_id !== $product->id) {
                    // Unknown, another store's, or another product's variant (tampered or stale form)
                    $errors["items.$i.variants.{$row['row']}.variant_id"] = ['This variant does not belong to the selected product. Please pick the product again.'];
                    continue;
                }
                if ($row['selling_price'] !== null && !$canChangeSellingPrice) {
                    $errors["items.$i.variants.{$row['row']}.selling_price"] = $noPermission;
                    continue;
                }
                $own[$row['variant_id']] = $variant;
            }
            $cards[$i]['_product'] = $product;
            $cards[$i]['_variants'] = $own;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $cards;
    }

    /** A code may not clash with any SKU or barcode (products.lookup matches either column). */
    private function codeExists(Store $store, string $codeKey): bool
    {
        $match = fn ($q) => $q->whereRaw('LOWER(TRIM(sku)) = ?', [$codeKey])->orWhereRaw('LOWER(TRIM(barcode)) = ?', [$codeKey]);

        return Product::withTrashed()->where('store_id', $store->id)->where($match)->exists() // archived products keep their codes
            || ProductVariant::where('store_id', $store->id)->where($match)->exists();
    }

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    private function saveNewCard(Store $store, Purchase $purchase, array $card, int $groupNo, ?PurchaseItem $reuse = null): array
    {
        return match ($card['mode']) {
            self::MODE_EXPENSE => [$this->saveExpenseLine($purchase, $card, $groupNo, $reuse)->id],
            self::MODE_NEW_SIMPLE => [$this->createSimpleProduct($store, $purchase, $card, $groupNo, $reuse)->id],
            self::MODE_NEW_VARIABLE => $this->createVariableProduct($store, $purchase, $card, $groupNo, $reuse),
            self::MODE_EXISTING_SIMPLE => [$this->addToExistingSimpleProduct($purchase, $card, $groupNo)->id],
            self::MODE_EXISTING_VARIABLE => $this->addToExistingVariants($purchase, $card, $groupNo),
        };
    }

    /**
     * Adds stock to existing variants: per purchased variant ONE atomic UPDATE
     * (stock_qty = stock_qty + qty, plus cost_price / price when requested) and one bill line.
     * The parent product only gets last_restocked_at; its stock_qty, tax_rate, status and every
     * other product / variant detail stay as they are. No variants are created.
     *
     * @return int[] item ids
     */
    private function addToExistingVariants(Purchase $purchase, array $card, int $groupNo): array
    {
        /** @var Product $product */
        $product = $card['_product'];
        $gst = (float) ($card['gst_percent'] ?? 0);

        $ids = [];
        foreach ($card['variants'] as $n => $row) {
            /** @var ProductVariant $variant locked by resolveExistingProducts() */
            $variant = $card['_variants'][$row['variant_id']];
            $qty = $row['qty'];
            $cost = $row['cost'];

            $changes = [];
            if ($row['update_cost_price']) {
                $changes['cost_price'] = $cost;
            }
            if ($row['selling_price'] !== null) {
                $changes['price'] = $row['selling_price'];
            }
            ProductVariant::whereKey($variant->id)->increment('stock_qty', $qty, $changes);
            // Stock history: $variant was locked by resolveExistingProducts(), so its stock_qty is the value before
            $this->stock->record($variant, (int) $variant->stock_qty, (int) $variant->stock_qty + $qty, StockService::PURCHASE, ['purchase' => $purchase]);

            $attributes = is_array($variant->getAttribute('attributes')) ? $variant->getAttribute('attributes') : [];
            $ids[] = $purchase->items()->create([
                'store_id' => $purchase->store_id,
                'group_no' => $groupNo,
                'sort_order' => $n + 1,
                'item_type' => PurchaseItem::TYPE_EXISTING_VARIABLE,
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'item_name' => $product->name,
                'variant_label' => self::variantLabel($attributes),
                'qty' => $qty,
                'cost' => $cost,
                'gst_percent' => $gst,
                'stock_applied' => $qty,
                'previous_cost_price' => $variant->cost_price,
                'cost_price_updated' => $row['update_cost_price'],
                'previous_selling_price' => $variant->price,
                'new_selling_price' => $row['selling_price'],
            ] + self::lineTotals($qty, $cost, $gst))->id;
        }

        Product::whereKey($product->id)->update(['last_restocked_at' => now()]);

        return $ids;
    }

    /**
     * Adds stock to an existing simple product in ONE atomic UPDATE (stock_qty = stock_qty + qty,
     * plus cost_price / selling_price when requested). tax_rate, status and everything else stay as
     * they are. The line always keeps the actual purchase cost and GST, plus the prices before.
     */
    private function addToExistingSimpleProduct(Purchase $purchase, array $card, int $groupNo): PurchaseItem
    {
        /** @var Product $product locked by resolveExistingProducts() */
        $product = $card['_product'];
        $qty = (int) $card['qty'];
        $cost = (float) $card['cost'];
        $gst = (float) ($card['gst_percent'] ?? 0);
        $updateCost = (bool) $card['update_cost_price'];
        $newSelling = $card['selling_price'];

        $changes = ['last_restocked_at' => now()];
        if ($updateCost) {
            $changes['cost_price'] = $cost;
        }
        if ($newSelling !== null) {
            $changes['selling_price'] = $newSelling;
        }
        Product::whereKey($product->id)->increment('stock_qty', $qty, $changes);
        // Stock history: $product was locked by resolveExistingProducts(), so its stock_qty is the value before
        $this->stock->record($product, (int) $product->stock_qty, (int) $product->stock_qty + $qty, StockService::PURCHASE, ['purchase' => $purchase]);

        return $purchase->items()->create([
            'store_id' => $purchase->store_id,
            'group_no' => $groupNo,
            'sort_order' => 1,
            'item_type' => PurchaseItem::TYPE_EXISTING_SIMPLE,
            'product_id' => $product->id,
            'variant_id' => null,
            'item_name' => $product->name,
            'variant_label' => null,
            'qty' => $qty,
            'cost' => $cost,
            'gst_percent' => $gst,
            'stock_applied' => $qty,
            'previous_cost_price' => $product->cost_price,
            'cost_price_updated' => $updateCost,
            'previous_selling_price' => $product->selling_price,
            'new_selling_price' => $newSelling,
        ] + self::lineTotals($qty, $cost, $gst));
    }

    /** @return int[] ids of the item rows this card now owns */
    private function saveCardOnUpdate(Store $store, Purchase $purchase, array $card, $saved, int $groupNo): array
    {
        $existing = !empty($card['id']) ? $saved->get((int) $card['id']) : null;

        if ($card['mode'] === self::MODE_SAVED_PRODUCT) {
            return $this->updateSavedProductLines($purchase, $card, $saved, $groupNo);
        }

        // Expense edit, new card, or Expense -> Product conversion (reuses the saved row).
        return $this->saveNewCard($store, $purchase, $card, $groupNo, $existing);
    }

    private function saveExpenseLine(Purchase $purchase, array $card, int $groupNo, ?PurchaseItem $reuse): PurchaseItem
    {
        $qty = isset($card['qty']) ? (int) $card['qty'] : null; // empty: saved as NULL, the line amount is the cost
        $cost = (float) $card['cost'];
        $gst = (float) ($card['gst_percent'] ?? 0);

        $data = [
            'group_no' => $groupNo,
            'sort_order' => 1,
            'item_type' => PurchaseItem::TYPE_EXPENSE,
            'product_id' => null,
            'variant_id' => null,
            'item_name' => trim($card['name']),
            'variant_label' => null,
            'qty' => $qty,
            'cost' => $cost,
            'gst_percent' => $gst,
            'stock_applied' => 0,
        ] + self::lineTotals($qty, $cost, $gst);

        if ($reuse) {
            $reuse->update($data);
            return $reuse;
        }

        return $purchase->items()->create($data + ['store_id' => $purchase->store_id]);
    }

    private function createSimpleProduct(Store $store, Purchase $purchase, array $card, int $groupNo, ?PurchaseItem $reuse): PurchaseItem
    {
        $qty = (int) $card['qty'];
        $cost = (float) $card['cost'];
        $gst = (float) ($card['gst_percent'] ?? 0);
        $name = trim($card['name']);
        $sku = trim((string) ($card['sku'] ?? ''));
        $barcode = trim((string) ($card['barcode'] ?? ''));

        $product = $store->products()->create([
            'name' => $name,
            'sku' => $sku !== '' ? $sku : $this->skus->generate($store, $this->reservedCodes),
            'barcode' => $barcode !== '' ? $barcode : null,
            'type' => 'simple',
            'category_id' => !empty($card['category_id']) ? (int) $card['category_id'] : null,
            'description' => null,
            'cost_price' => $cost,
            'tax_rate' => $gst,
            'selling_price' => (float) $card['selling_price'],
            'stock_qty' => $qty,
            'low_stock_threshold' => self::LOW_STOCK_THRESHOLD,
            'status' => 'active',
            'last_restocked_at' => now(),
        ]);
        $this->stock->record($product, 0, $qty, StockService::PURCHASE, ['purchase' => $purchase]);

        $data = [
            'group_no' => $groupNo,
            'sort_order' => 1,
            'item_type' => PurchaseItem::TYPE_NEW_SIMPLE,
            'product_id' => $product->id,
            'variant_id' => null,
            'item_name' => $name,
            'variant_label' => null,
            'qty' => $qty,
            'cost' => $cost,
            'gst_percent' => $gst,
            'stock_applied' => $qty,
        ] + self::lineTotals($qty, $cost, $gst);

        if ($reuse) {
            $reuse->update($data);
            return $reuse;
        }

        return $purchase->items()->create($data + ['store_id' => $purchase->store_id]);
    }

    /** @return int[] item ids */
    private function createVariableProduct(Store $store, Purchase $purchase, array $card, int $groupNo, ?PurchaseItem $reuse): array
    {
        $gst = (float) ($card['gst_percent'] ?? 0);
        $name = trim($card['name']);

        $product = $store->products()->create([
            'name' => $name,
            'sku' => $this->skus->generate($store, $this->reservedCodes),
            'barcode' => null,
            'type' => 'variable',
            'category_id' => !empty($card['category_id']) ? (int) $card['category_id'] : null,
            'description' => null,
            'cost_price' => null,
            'tax_rate' => $gst,
            'selling_price' => null,
            'stock_qty' => 0,
            'low_stock_threshold' => self::LOW_STOCK_THRESHOLD,
            'status' => 'active',
            'last_restocked_at' => now(),
        ]);

        $ids = [];
        foreach ($card['variants'] as $n => $row) {
            $variant = ProductVariant::create([
                'product_id' => $product->id,
                'store_id' => $store->id,
                'sku' => $row['sku'] !== '' ? $row['sku'] : null,
                'barcode' => $row['barcode'] !== '' ? $row['barcode'] : null,
                'attributes' => $row['attributes'],
                'price' => $row['selling_price'],
                'cost_price' => $row['cost'],
                'stock_qty' => $row['qty'],
                'low_stock_threshold' => self::LOW_STOCK_THRESHOLD,
                'is_default' => $n === 0,
            ]);
            $this->stock->record($variant, 0, (int) $row['qty'], StockService::PURCHASE, ['purchase' => $purchase]);

            $data = [
                'group_no' => $groupNo,
                'sort_order' => $n + 1,
                'item_type' => PurchaseItem::TYPE_NEW_VARIABLE,
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'item_name' => $name,
                'variant_label' => self::variantLabel($row['attributes']),
                'qty' => $row['qty'],
                'cost' => $row['cost'],
                'gst_percent' => $gst,
                'stock_applied' => $row['qty'],
            ] + self::lineTotals($row['qty'], $row['cost'], $gst);

            if ($n === 0 && $reuse) {
                $reuse->update($data); // the converted expense row becomes the first variant's line
                $ids[] = $reuse->id;
            } else {
                $ids[] = $purchase->items()->create($data + ['store_id' => $purchase->store_id])->id;
            }
        }

        return $ids;
    }

    /**
     * Saved product lines: only qty (>= 1), cost and GST change. Product details are never touched;
     * stock moves by (new qty - stock already applied). Negative stock is allowed.
     *
     * @return int[] item ids
     */
    private function updateSavedProductLines(Purchase $purchase, array $card, $saved, int $groupNo): array
    {
        $gst = (float) ($card['gst_percent'] ?? 0);
        $lines = !empty($card['lines'])
            ? $card['lines']
            : [['id' => $card['id'], 'qty' => $card['qty'], 'cost' => $card['cost']]];

        $ids = [];
        foreach ($lines as $line) {
            /** @var PurchaseItem $item */
            $item = $saved->get((int) $line['id']);
            $qty = (int) $line['qty'];
            $cost = (float) $line['cost'];

            $this->applyStockDelta($purchase, $item, $qty - $item->stock_applied);

            $item->update([
                'group_no' => $groupNo,
                'qty' => $qty,
                'cost' => $cost,
                'gst_percent' => $gst,
                'stock_applied' => $qty,
            ] + self::lineTotals($qty, $cost, $gst));

            $ids[] = $item->id;
        }

        return $ids;
    }

    /**
     * Atomic SQL increment/decrement (via StockService::applyChange, which also records it in the stock history).
     * Skipped if the product/variant has since been deleted. Archived products are included (D3): a saved line of an
     * archived product used to update stock_applied while its stock stayed unchanged (Product::whereKey() hides
     * archived rows); now the stock moves with the line, like order reversals already do for archived products.
     */
    private function applyStockDelta(Purchase $purchase, PurchaseItem $item, int $delta): void
    {
        if ($delta === 0 || !$item->product_id) {
            return;
        }

        if ($item->isVariantLine()) {
            if (!$item->variant_id) return;
            $this->stock->applyChange(ProductVariant::class, $item->variant_id, $delta, StockService::PURCHASE_EDIT, ['purchase' => $purchase]);
        } else {
            $this->stock->applyChange(Product::class, $item->product_id, $delta, StockService::PURCHASE_EDIT, ['purchase' => $purchase]);
        }

        if ($delta > 0) {
            Product::withTrashed()->whereKey($item->product_id)->update(['last_restocked_at' => now()]);
        }
    }

    private function recalculateTotals(Purchase $purchase): void
    {
        $sums = $purchase->items()->reorder()
            ->selectRaw('COALESCE(SUM(subtotal),0) s, COALESCE(SUM(gst_amount),0) g, COALESCE(SUM(total),0) t')
            ->first();

        // P2 backstop: validateCards() already refused an over-capacity bill; any other path is refused here, cleanly
        // (the transaction rolls back) instead of MySQL's out-of-range error
        if (PurchaseAmountLimits::amountsTooLarge(['subtotal' => $sums->s, 'gst_amount' => $sums->g, 'total' => $sums->t])) {
            throw ValidationException::withMessages([PurchaseAmountLimits::BILL_KEY => PurchaseAmountLimits::BILL_TOO_LARGE]);
        }

        $purchase->update(['subtotal' => $sums->s, 'gst_amount' => $sums->g, 'total' => $sums->t]);
    }

    /** Caller must hold the purchase row lock. */
    private function ensureItemsUnlocked(Purchase $purchase): bool
    {
        if ($purchase->items()->exists()) {
            return false;
        }

        $qty = max(1, (int) ($purchase->qty ?? 1));
        $subtotal = round((float) $purchase->total - (float) $purchase->gst_amount, 2);

        $purchase->items()->create([
            'store_id' => $purchase->store_id,
            'group_no' => 1,
            'sort_order' => 1,
            'item_type' => PurchaseItem::TYPE_EXPENSE,
            'item_name' => $purchase->product_name ?: 'Purchase',
            'qty' => $qty,
            'cost' => $purchase->cost ?? round($subtotal / $qty, 2),
            'gst_percent' => $purchase->gst_percent ?? 0,
            'subtotal' => $subtotal,
            'gst_amount' => $purchase->gst_amount,
            'total' => $purchase->total,
            'stock_applied' => 0,
        ]);

        // Header totals are kept as they were; only the subtotal is filled in.
        $purchase->update(['subtotal' => $subtotal]);

        return true;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** "Color: Red, Size: S" built straight from the JSON (does not use ProductVariant::getAttributeLabel()). */
    public static function variantLabel(array $attributes): string
    {
        return collect($attributes)->map(fn ($v, $k) => "$k: $v")->implode(', ');
    }

    /** Distinct attribute names/values already used in this store's variants (text only, for autocomplete). */
    public function attributeSuggestions(Store $store): array
    {
        $out = [];
        ProductVariant::where('store_id', $store->id)->pluck('attributes')->each(function ($attrs) use (&$out) {
            $attrs = is_array($attrs) ? $attrs : (json_decode((string) $attrs, true) ?: []);
            foreach ($attrs as $name => $value) {
                $out[$name][(string) $value] = true;
            }
        });

        return collect($out)->map(fn ($values, $name) => ['name' => $name, 'values' => array_keys($values)])->values()->all();
    }
}
