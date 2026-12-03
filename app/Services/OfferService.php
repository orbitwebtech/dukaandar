<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\OfferTier;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Support\BusinessTime;
use App\Support\FiniteNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Offers Phase 1: the rules and saving of a store's offers. Four types:
 *  - percent_off: X% off the whole order, or off chosen products / categories; optional maximum discount and minimum order.
 *  - amount_off: ₹ off the whole order by order-value tiers ("₹500 off on ₹3,999 or more, ₹1,000 off on ₹5,999 or more"),
 *    or ₹ off each unit of chosen products / categories (optional minimum order).
 *  - buy_x_get_y: buy X of the chosen items (any product, products or categories), get Y of the same items or of other
 *    chosen items free or at a % off; optional repeat limit per order and minimum order.
 *  - order_reward: order-value tiers, each giving a chosen item at a special price (0 = free).
 * Only the settings of the chosen type are saved; the others are cleared. Products, variants and categories must belong to
 * the offer's store. An archived product (or, for a reward, a draft product) can't be added, but one already on the offer
 * may stay - an offer is never blocked from being edited by a product changed after it was saved.
 */
class OfferService
{
    public const MONEY_MAX = 10000000;   // ₹1,00,00,000 - every amount and minimum order value
    public const QTY_MAX = 1000;         // buy / get / reward quantities and repeats per order
    public const TIERS_MAX = 10;
    public const ITEMS_MAX = 500;        // products or categories in one selection
    public const PRIORITY_MAX = 1000;

    public const PRODUCT_UNAVAILABLE = 'A selected product is not available in this store.';
    public const CATEGORY_UNAVAILABLE = 'A selected category is not available in this store.';
    public const REWARD_UNAVAILABLE = 'The selected product is not available in this store.';
    public const TIER_DUPLICATE = 'Each tier needs a different minimum order value.';
    public const QUANTITY_DUPLICATE = 'Each tier needs a different quantity.';
    public const QUANTITY_SCOPE = 'Discounts by quantity are for percentage or fixed-amount offers on chosen products or categories.';

    private const SCOPES = ['order', 'products', 'categories'];
    private const GET_SCOPES = ['same', 'products', 'categories'];

    /**
     * The request's offer, validated for $store (and, when editing, $offer), as
     * ['offer' => columns, 'items' => [role => ['product' => ids, 'category' => ids]], 'tiers' => rows, lowest minimum first].
     * Throws a ValidationException (field errors) otherwise.
     */
    public function validated(Request $request, Store $store, ?Offer $offer = null): array
    {
        $type = $request->input('type');
        $scope = $request->input('applies_to');
        $getScope = $request->input('get_applies_to');

        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:500',
            'type' => ['required', 'string', Rule::in(Offer::TYPES)],
            'active' => 'nullable|boolean',
            'priority' => 'nullable|integer|min:0|max:' . self::PRIORITY_MAX,
            'starts_at' => 'nullable|date',
            'ends_at' => ['nullable', 'date', Rule::when($request->filled('starts_at'), 'after:starts_at')],
        ];

        $tiered = ($type === 'amount_off' && $scope === 'order') || $type === 'order_reward';
        // P5 Quantity Tiers: "Discount by quantity" - only a percentage / fixed-amount offer on chosen products or categories
        $quantity = $request->boolean('quantity_tiers');
        if ($quantity && !(in_array($type, ['percent_off', 'amount_off'], true) && in_array($scope, ['products', 'categories'], true))) {
            throw ValidationException::withMessages(['quantity_tiers' => self::QUANTITY_SCOPE]);
        }
        if (in_array($type, ['percent_off', 'amount_off', 'buy_x_get_y'], true)) {
            $rules['applies_to'] = ['required', Rule::in(self::SCOPES)];
            $rules += $this->selectionRules('', $scope);
            if (!$tiered) {
                $rules['min_order_value'] = $this->money(false);
            }
        }
        if ($type === 'percent_off') {
            if (!$quantity) {
                $rules['discount_value'] = $this->percent();
            }
            $rules['max_discount'] = $this->money(false, 'gt:0');
        }
        if ($type === 'amount_off' && !$tiered && !$quantity) {
            $rules['discount_value'] = $this->money(true, 'gt:0');
        }
        if ($type === 'buy_x_get_y') {
            $rules['buy_qty'] = $this->qty(true);
            $rules['get_qty'] = $this->qty(true);
            $rules['get_applies_to'] = ['required', Rule::in(self::GET_SCOPES)];
            $rules['get_discount_percent'] = $this->percent();
            $rules['max_uses_per_order'] = $this->qty(false);
            $rules += $this->selectionRules('get_', $getScope);
        }
        if ($tiered) {
            $rules['tiers'] = ['bail', 'required', 'array', 'min:1', 'max:' . self::TIERS_MAX];
            $rules['tiers.*'] = 'array';
            if ($type === 'amount_off') {
                $rules['tiers.*.min_order_value'] = $this->money(true);
                $rules['tiers.*.discount_value'] = $this->money(true, 'gt:0');
            } else {
                $rules['tiers.*.min_order_value'] = $this->money(true, 'gt:0');
                $rules['tiers.*.reward_product_id'] = ['bail', 'required', 'integer'];
                $rules['tiers.*.reward_variant_id'] = ['nullable', 'integer'];
                $rules['tiers.*.reward_price'] = $this->money(true);
                $rules['tiers.*.reward_qty'] = $this->qty(true);
            }
            $rules['tiers.*.min_qty'] = 'prohibited'; // order-value tiers never take a quantity
        }
        if ($quantity) {
            $rules['tiers'] = ['bail', 'required', 'array', 'min:1', 'max:' . self::TIERS_MAX];
            $rules['tiers.*'] = 'array';
            $rules['tiers.*.min_qty'] = ['bail', 'required', 'integer', 'min:2', 'max:' . self::QTY_MAX];
            $rules['tiers.*.discount_value'] = $type === 'percent_off' ? $this->percent() : $this->money(true, 'gt:0');
            $rules['tiers.*.min_order_value'] = 'prohibited'; // quantity tiers never take an order value
        }

        $valid = $request->validate($rules, $this->messages(), $this->attributes($type));

        $errors = [];
        $items = [OfferItem::TARGET => ['product' => [], 'category' => []], OfferItem::GET => ['product' => [], 'category' => []]];
        if (isset($rules['applies_to']) && $scope !== 'order') {
            $items[OfferItem::TARGET] = $this->checkSelection($store, $offer, OfferItem::TARGET, '', $scope, $valid, $errors);
        }
        if ($type === 'buy_x_get_y' && $getScope !== 'same') {
            $items[OfferItem::GET] = $this->checkSelection($store, $offer, OfferItem::GET, 'get_', $getScope, $valid, $errors);
        }
        $tiers = $tiered ? $this->checkTiers($store, $offer, $type, $valid['tiers'], $errors)
            : ($quantity ? $this->quantityTiers($valid['tiers'], $errors) : []);

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $description = trim((string) ($valid['description'] ?? ''));

        return [
            'offer' => [
                'name' => trim($valid['name']),
                'description' => $description === '' ? null : $description,
                'type' => $type,
                'applies_to' => $tiered ? 'order' : $scope,
                'discount_value' => $quantity ? null : ($valid['discount_value'] ?? null), // quantity tiers carry the discounts
                'max_discount' => $valid['max_discount'] ?? null,
                'min_order_value' => $valid['min_order_value'] ?? null,
                'buy_qty' => $valid['buy_qty'] ?? null,
                'get_qty' => $valid['get_qty'] ?? null,
                'get_applies_to' => $valid['get_applies_to'] ?? null,
                'get_discount_percent' => $valid['get_discount_percent'] ?? null,
                'max_uses_per_order' => $valid['max_uses_per_order'] ?? null,
                // Orders M11: the times typed are the shop's (IST), stored as typed (App\Casts\BusinessDateTime)
                'starts_at' => empty($valid['starts_at']) ? null : BusinessTime::parse($valid['starts_at']),
                'ends_at' => empty($valid['ends_at']) ? null : BusinessTime::parse($valid['ends_at']),
                'active' => (bool) ($valid['active'] ?? true),
                'priority' => (int) ($valid['priority'] ?? 0),
            ],
            'items' => $items,
            'tiers' => $tiers,
        ];
    }

    /**
     * Creates the offer for $store, or replaces $offer's settings, tiers and selection with $data (from validated()) - in
     * one transaction, the edited offer's row locked first so two saves of it can't mix their tiers.
     */
    public function save(Store $store, array $data, ?Offer $offer = null): Offer
    {
        return DB::transaction(function () use ($store, $data, $offer) {
            if ($offer) {
                $offer = Offer::where('store_id', $store->id)->whereKey($offer->id)->lockForUpdate()->firstOrFail();
                $offer->update($data['offer']);
                OfferTier::where('offer_id', $offer->id)->delete();
                OfferItem::where('offer_id', $offer->id)->delete();
            } else {
                $offer = $store->offers()->create($data['offer']);
            }

            foreach ($data['tiers'] as $position => $tier) {
                OfferTier::create(['offer_id' => $offer->id, 'position' => $position] + $tier);
            }

            $now = now();
            $rows = [];
            foreach ($data['items'] as $role => $kinds) {
                foreach ($kinds['product'] as $id) {
                    $rows[] = ['offer_id' => $offer->id, 'role' => $role, 'product_id' => $id, 'category_id' => null, 'created_at' => $now, 'updated_at' => $now];
                }
                foreach ($kinds['category'] as $id) {
                    $rows[] = ['offer_id' => $offer->id, 'role' => $role, 'product_id' => null, 'category_id' => $id, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                OfferItem::insert($chunk);
            }

            return $offer;
        });
    }

    /** Deletes the offer with its tiers and selection (the database also cascades). */
    public function delete(Offer $offer): void
    {
        DB::transaction(function () use ($offer) {
            OfferTier::where('offer_id', $offer->id)->delete();
            OfferItem::where('offer_id', $offer->id)->delete();
            $offer->delete();
        });
    }

    /**
     * What needs the store's attention on a saved offer - the products, categories or reward items it relies on were
     * deleted, archived or changed since. Plain sentences for the offer list; empty when the offer is fine. Expects
     * targets.product / targets.category / getTargets.* / tiers.rewardProduct / tiers.rewardVariant loaded.
     */
    public function problems(Offer $offer): array
    {
        $problems = [];
        $selection = fn (string $scope, string $what) => $scope === 'products'
            ? "No {$what}products are selected (they may have been deleted)."
            : "No {$what}categories are selected (they may have been deleted).";

        if ($offer->type !== 'order_reward' && in_array($offer->applies_to, ['products', 'categories'], true) && $offer->targets->isEmpty()) {
            $problems[] = $selection($offer->applies_to, '');
        }
        if ($offer->type === 'buy_x_get_y' && in_array($offer->get_applies_to, ['products', 'categories'], true) && $offer->getTargets->isEmpty()) {
            $problems[] = $selection($offer->get_applies_to, 'discounted ');
        }
        foreach ($offer->targets->concat($offer->getTargets) as $item) {
            if ($item->product?->trashed()) {
                $problems[] = "{$item->product->name} has been archived.";
            }
        }
        if (($offer->type === 'amount_off' && $offer->applies_to === 'order' || $offer->type === 'order_reward') && $offer->tiers->isEmpty()) {
            $problems[] = 'No tiers are set.';
        }

        if ($offer->type === 'order_reward') {
            foreach ($offer->tiers as $tier) {
                $label = 'Tier ' . self::rupees($tier->min_order_value) . ':';
                $product = $tier->rewardProduct;
                if (!$product) {
                    $problems[] = "{$label} the reward product was deleted.";
                    continue;
                }
                if ($product->trashed()) {
                    $problems[] = "{$label} {$product->name} has been archived.";
                } elseif ($product->status !== 'active') {
                    $problems[] = "{$label} {$product->name} is a draft.";
                }
                if ($product->type === 'variable' && !$tier->rewardVariant) {
                    $problems[] = "{$label} choose a variant of {$product->name}.";
                    continue;
                }
                $price = $product->type === 'variable' ? (float) $tier->rewardVariant->price : (float) ($product->selling_price ?? 0);
                if (self::paise($tier->reward_price) > self::paise($price)) {
                    $problems[] = "{$label} the special price is more than {$product->name}'s price.";
                }
            }
        }

        return $problems;
    }

    /** ₹ with Indian digit grouping, paise only when there are any: ₹3,999 · ₹1,00,000 · ₹99.50. */
    public static function rupees(float|string|null $amount): string
    {
        $amount = round((float) $amount, 2);
        $whole = (int) floor(abs($amount));
        $paise = (int) round((abs($amount) - $whole) * 100);
        $digits = (string) $whole;
        if (strlen($digits) > 3) {
            $digits = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($digits, 0, -3)) . ',' . substr($digits, -3);
        }

        return ($amount < 0 ? '-₹' : '₹') . $digits . ($paise ? '.' . str_pad((string) $paise, 2, '0', STR_PAD_LEFT) : '');
    }

    // ------------------------------------------------------------------ rules

    private function money(bool $required, string $min = 'min:0'): array
    {
        return ['bail', $required ? 'required' : 'nullable', 'numeric', FiniteNumber::rule(), $min, 'max:' . self::MONEY_MAX, 'decimal:0,2'];
    }

    private function percent(): array
    {
        return ['bail', 'required', 'numeric', FiniteNumber::rule(), 'gt:0', 'max:100', 'decimal:0,2'];
    }

    private function qty(bool $required): array
    {
        return ['bail', $required ? 'required' : 'nullable', 'integer', 'min:1', 'max:' . self::QTY_MAX];
    }

    /** The product or category list a scope needs ("{prefix}product_ids" / "{prefix}category_ids"). */
    private function selectionRules(string $prefix, ?string $scope): array
    {
        $field = match ($scope) {
            'products' => "{$prefix}product_ids",
            'categories' => "{$prefix}category_ids",
            default => null,
        };

        return $field ? [$field => ['bail', 'required', 'array', 'max:' . self::ITEMS_MAX], "{$field}.*" => 'integer'] : [];
    }

    private function messages(): array
    {
        $messages = [
            'ends_at.after' => 'The end must be after the start.',
            'tiers.required' => 'Add at least one tier.',
            'tiers.min' => 'Add at least one tier.',
            'tiers.max' => 'An offer can have at most ' . self::TIERS_MAX . ' tiers.',
            'tiers.*.reward_product_id.required' => 'Choose a product.',
            'tiers.*.min_qty.min' => 'A quantity tier starts at 2 items or more.',
            'tiers.*.min_qty.max' => 'A quantity tier can start at most at ' . self::QTY_MAX . ' items.',
            'tiers.*.min_qty.prohibited' => 'An order-value tier has no quantity.',
            'tiers.*.min_order_value.prohibited' => 'A quantity tier has no minimum order value.',
        ];
        foreach (['', 'get_'] as $prefix) {
            $messages["{$prefix}product_ids.required"] = 'Choose at least one product.';
            $messages["{$prefix}category_ids.required"] = 'Choose at least one category.';
            $messages["{$prefix}product_ids.max"] = 'You can choose at most ' . self::ITEMS_MAX . ' products.';
            $messages["{$prefix}category_ids.max"] = 'You can choose at most ' . self::ITEMS_MAX . ' categories.';
        }

        return $messages;
    }

    private function attributes(?string $type): array
    {
        return [
            'applies_to' => 'applies to',
            'discount_value' => $type === 'percent_off' ? 'percentage' : 'discount',
            'max_discount' => 'maximum discount',
            'min_order_value' => 'minimum order value',
            'buy_qty' => 'buy quantity',
            'get_qty' => 'get quantity',
            'get_applies_to' => 'discounted items',
            'get_discount_percent' => 'discount on the discounted items',
            'max_uses_per_order' => 'times per order',
            'starts_at' => 'start',
            'ends_at' => 'end',
            'product_ids' => 'products',
            'category_ids' => 'categories',
            'get_product_ids' => 'products',
            'get_category_ids' => 'categories',
            'tiers.*.min_order_value' => 'minimum order value',
            'tiers.*.min_qty' => 'quantity',
            'tiers.*.discount_value' => $type === 'percent_off' ? 'percentage' : 'discount',
            'tiers.*.reward_product_id' => 'product',
            'tiers.*.reward_variant_id' => 'variant',
            'tiers.*.reward_price' => 'special price',
            'tiers.*.reward_qty' => 'quantity',
        ];
    }

    // ------------------------------------------------------------------ store checks

    /**
     * The chosen products or categories (each once, ascending): they must be this store's; an archived product only if the
     * offer already has it in this role. Returns ['product' => ids, 'category' => ids]; errors under the list's field.
     */
    private function checkSelection(Store $store, ?Offer $offer, string $role, string $prefix, string $scope, array $valid, array &$errors): array
    {
        $kind = $scope === 'products' ? 'product' : 'category';
        $field = "{$prefix}{$kind}_ids";
        $ids = array_values(array_unique(array_map('intval', $valid[$field] ?? [])));
        sort($ids);

        if ($kind === 'category') {
            $found = Category::where('store_id', $store->id)->whereIn('id', $ids)->pluck('id')->all();
            if (count($found) !== count($ids)) {
                $errors[$field] = self::CATEGORY_UNAVAILABLE;
            }

            return ['product' => [], 'category' => $ids];
        }

        $products = Product::withTrashed()->where('store_id', $store->id)->whereIn('id', $ids)->get(['id', 'name', 'deleted_at'])->keyBy('id');
        if ($products->count() !== count($ids)) {
            $errors[$field] = self::PRODUCT_UNAVAILABLE;
        } else {
            $saved = $offer ? OfferItem::where('offer_id', $offer->id)->where('role', $role)->whereNotNull('product_id')->pluck('product_id')->all() : [];
            $archived = $products->first(fn (Product $p) => $p->trashed() && !in_array($p->id, $saved));
            if ($archived) {
                $errors[$field] = "{$archived->name} has been archived and can't be added to an offer.";
            }
        }

        return ['product' => $ids, 'category' => []];
    }

    /**
     * The tiers, lowest minimum first, as offer_tiers columns. Each minimum only once. A fixed amount can't be more than its
     * tier's minimum (when it has one). A reward: this store's product - Active, not archived (unless already a reward on
     * this offer) - with a variant of it when it is variable (none when simple), at a special price no higher than the
     * item's own price. Errors under tiers.{as submitted}.*.
     */
    private function checkTiers(Store $store, ?Offer $offer, string $type, array $tiers, array &$errors): array
    {
        $seen = [];
        foreach ($tiers as $i => $tier) {
            $key = self::paise($tier['min_order_value']);
            if (isset($seen[$key])) {
                $errors["tiers.{$i}.min_order_value"] = self::TIER_DUPLICATE;
            }
            $seen[$key] = true;
        }

        $rows = [];
        if ($type === 'amount_off') {
            foreach ($tiers as $i => $tier) {
                $min = (float) $tier['min_order_value'];
                if ($min > 0 && self::paise($tier['discount_value']) > self::paise($min)) {
                    $errors["tiers.{$i}.discount_value"] = "The discount can't be more than this tier's minimum order value (" . self::rupees($min) . ').';
                }
                $rows[] = ['min_order_value' => $tier['min_order_value'], 'discount_value' => $tier['discount_value']];
            }
        } else {
            $products = Product::withTrashed()->where('store_id', $store->id)
                ->whereIn('id', array_map('intval', array_column($tiers, 'reward_product_id')))->get()->keyBy('id');
            $variantIds = array_filter(array_map('intval', array_column($tiers, 'reward_variant_id')));
            $variants = $variantIds ? ProductVariant::whereIn('id', $variantIds)->get()->keyBy('id') : collect();
            $saved = $offer ? OfferTier::where('offer_id', $offer->id)->whereNotNull('reward_product_id')->pluck('reward_product_id')->all() : [];

            foreach ($tiers as $i => $tier) {
                $product = $products->get((int) $tier['reward_product_id']);
                $variantId = !empty($tier['reward_variant_id']) ? (int) $tier['reward_variant_id'] : null;
                $rows[] = ['min_order_value' => $tier['min_order_value'], 'reward_product_id' => $product?->id, 'reward_variant_id' => $variantId,
                    'reward_price' => $tier['reward_price'], 'reward_qty' => (int) $tier['reward_qty']];

                if ($error = $this->rewardError($product, $variantId ? $variants->get($variantId) : null, $variantId, $tier['reward_price'], in_array($product?->id, $saved))) {
                    $errors["tiers.{$i}.{$error[0]}"] = $error[1];
                }
            }
        }

        usort($rows, fn ($a, $b) => self::paise($a['min_order_value']) <=> self::paise($b['min_order_value']));

        return $rows;
    }

    /**
     * P5 Quantity Tiers: the quantity tiers as offer_tiers columns, lowest quantity first; each quantity only once (errors
     * under tiers.{as submitted}.min_qty). A higher tier may give less than a lower one (Q-T11).
     */
    private function quantityTiers(array $tiers, array &$errors): array
    {
        $seen = [];
        $rows = [];
        foreach ($tiers as $i => $tier) {
            $qty = (int) $tier['min_qty'];
            if (isset($seen[$qty])) {
                $errors["tiers.{$i}.min_qty"] = self::QUANTITY_DUPLICATE;
            }
            $seen[$qty] = true;
            $rows[] = ['min_order_value' => null, 'min_qty' => $qty, 'discount_value' => $tier['discount_value']];
        }
        usort($rows, fn ($a, $b) => $a['min_qty'] <=> $b['min_qty']);

        return $rows;
    }

    /** [field, message] for a reward item that can't be used, or null. */
    private function rewardError(?Product $product, ?ProductVariant $variant, ?int $variantId, $price, bool $alreadyOnOffer): ?array
    {
        if (!$product) {
            return ['reward_product_id', self::REWARD_UNAVAILABLE];
        }
        if ($product->trashed() && !$alreadyOnOffer) {
            return ['reward_product_id', "{$product->name} has been archived and can't be added to an offer."];
        }
        if ($product->status !== 'active' && !$alreadyOnOffer) {
            return ['reward_product_id', "{$product->name} is a draft product. Make it Active before using it as a reward."];
        }
        if ($product->type === 'variable' && !$variantId) {
            return ['reward_variant_id', "Choose a variant of {$product->name}."];
        }
        if ($variantId && (!$variant || (int) $variant->product_id !== (int) $product->id)) {
            return ['reward_variant_id', "The selected variant does not belong to {$product->name}."];
        }

        $itemPrice = $variant ? (float) $variant->price : (float) ($product->selling_price ?? 0);
        if (self::paise($price) > self::paise($itemPrice)) {
            return ['reward_price', "The special price can't be more than the item's price (" . self::rupees($itemPrice) . ').'];
        }

        return null;
    }

    private static function paise(float|string|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
