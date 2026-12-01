<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SKU becomes the product identifier: unique (store_id, sku) indexes on products and on
 * product_variants (NULL variant SKUs are allowed any number of times). With the MySQL column
 * collation (utf8mb4_unicode_ci) the index compares case-insensitively and ignores trailing
 * spaces; the application additionally trims and checks product-vs-variant clashes, which no
 * single-table index can do (see App\Services\SkuService).
 *
 * Safety: existing data is checked FIRST with the application's rule (trimmed, case-insensitive,
 * across both tables). If any conflict or blank SKU is found the migration stops and lists them;
 * nothing is changed automatically.
 */
return new class extends Migration
{
    public function up(): void
    {
        $problems = [];

        $codes = DB::table('products')->whereNotNull('sku')->select('id', 'store_id', 'sku')->get()->map(fn ($r) => ['P', $r])
            ->concat(DB::table('product_variants')->whereNotNull('sku')->select('id', 'store_id', 'sku')->get()->map(fn ($r) => ['V', $r]));

        $groups = [];
        foreach ($codes as [$kind, $row]) {
            $label = ($kind === 'P' ? 'product #' : 'variant #') . $row->id;
            $key = mb_strtolower(trim((string) $row->sku));
            if ($key === '') {
                $problems[] = "store {$row->store_id}: {$label} has a blank SKU";
                continue;
            }
            $groups[$row->store_id . '|' . $key][] = $label . ' ("' . $row->sku . '")';
        }
        foreach ($groups as $group => $owners) {
            if (count($owners) > 1) {
                $problems[] = 'store ' . strstr($group, '|', true) . ': SKU used ' . count($owners) . ' times - ' . implode(', ', $owners);
            }
        }

        if ($problems) {
            throw new RuntimeException("Unique SKU indexes not added. Resolve these SKU conflicts first:\n- " . implode("\n- ", $problems));
        }

        Schema::table('products', function (Blueprint $table) {
            $table->unique(['store_id', 'sku'], 'products_store_id_sku_unique');
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unique(['store_id', 'sku'], 'product_variants_store_id_sku_unique');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropUnique('product_variants_store_id_sku_unique');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_store_id_sku_unique');
        });
    }
};
