<?php

use App\Support\ProductCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-off data change: every product code becomes the paper-invoice format,
 * the first letter of the product name in capitals plus four digits (B0065).
 * Numbers run per letter in product id order (oldest product first), so the
 * result is unique and repeatable; DemoSeeder::PRODUCTS uses the same rule.
 *
 * Order lines keep a snapshot of the code (order_items.product_sku). Lines of
 * orders that have not been invoiced yet (no invoice number, not invoiced)
 * take the new code; invoiced orders keep the code they were invoiced with,
 * so reprinted invoices match the paper copies already sent.
 *
 * down() does not restore the old codes: restore the pre-migration backup.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $products = DB::table('products')->orderBy('id')->get(['id', 'name']);
            $next = [];
            $codes = [];
            foreach ($products as $product) {
                $letter = ProductCode::letter((string) $product->name);
                $next[$letter] = ($next[$letter] ?? 0) + 1;
                if ($next[$letter] > 9999) {
                    throw new RuntimeException("More than 9999 products start with {$letter}.");
                }
                $codes[$product->id] = $letter.str_pad((string) $next[$letter], 4, '0', STR_PAD_LEFT);
            }
            // Two passes so the unique index never sees a duplicate mid-way.
            foreach ($codes as $id => $code) {
                DB::table('products')->where('id', $id)->update(['sku' => '~renumber-'.$id]);
            }
            foreach ($codes as $id => $code) {
                DB::table('products')->where('id', $id)->update(['sku' => $code]);
            }

            $openOrders = DB::table('orders')->where('status', '<>', 'invoiced')->whereNull('invoice_number')->select('id');
            foreach ($codes as $id => $code) {
                DB::table('order_items')->where('product_id', $id)->whereIn('order_id', $openOrders)->update(['product_sku' => $code]);
            }
        });
    }

    public function down(): void
    {
        // Old codes are not kept; restore the database backup taken before this migration.
    }
};
