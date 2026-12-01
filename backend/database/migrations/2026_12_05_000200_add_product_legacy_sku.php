<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the product code used before the letter+4 renumbering (2026_12_04_000100)
 * so old codes printed on earlier invoices stay searchable. The old code is taken
 * from the invoiced order lines, which kept their snapshot: the most recent line
 * whose code differs from the product's current code. Fills only empty values.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'legacy_sku')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('legacy_sku', 64)->nullable()->index();
            });
        }

        DB::transaction(function () {
            $products = DB::table('products')->whereNull('legacy_sku')->get(['id', 'sku']);
            foreach ($products as $product) {
                $old = DB::table('order_items')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->where('order_items.product_id', $product->id)
                    ->whereNotNull('orders.invoice_number')
                    ->whereNotNull('order_items.product_sku')
                    ->where('order_items.product_sku', '<>', '')
                    ->where('order_items.product_sku', '<>', (string) $product->sku)
                    ->orderByDesc('orders.issued_at')->orderByDesc('order_items.order_id')
                    ->value('order_items.product_sku');
                if ($old !== null) {
                    DB::table('products')->where('id', $product->id)->update(['legacy_sku' => $old]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['legacy_sku']);
            $table->dropColumn('legacy_sku');
        });
    }
};
