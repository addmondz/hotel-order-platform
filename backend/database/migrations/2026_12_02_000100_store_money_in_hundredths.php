<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store every amount in hundredths of the major unit, whatever the business
 * currency is, so that switching IDR <-> MYR never rewrites or rounds data.
 *
 * Before this migration rupiah were stored whole (exponent 0) and ringgit in
 * sen (exponent 2). Rupiah data is multiplied by 100; ringgit data is already
 * in hundredths. Price columns are widened to BIGINT first so large prices fit.
 */
return new class extends Migration
{
    private const MONEY = [
        'product_units' => ['price'],
        'customer_prices' => ['price'],
        'order_items' => ['unit_price', 'line_total'],
        'orders' => ['total'],
        'invoice_payments' => ['amount'],
    ];

    public function up(): void
    {
        Schema::table('product_units', fn (Blueprint $table) => $table->unsignedBigInteger('price')->change());
        Schema::table('customer_prices', fn (Blueprint $table) => $table->unsignedBigInteger('price')->change());
        Schema::table('order_items', fn (Blueprint $table) => $table->unsignedBigInteger('unit_price')->change());

        if (DB::table('settings')->where('key', 'money_scale')->exists()) {
            return;
        }
        DB::transaction(function () {
            $currency = DB::table('settings')->where('key', 'currency')->value('value') ?? 'IDR';
            if ($currency !== 'MYR') {
                foreach (self::MONEY as $table => $columns) {
                    DB::table($table)->update(array_combine($columns, array_map(fn ($c) => DB::raw("$c * 100"), $columns)));
                }
            }
            DB::table('settings')->insert(['key' => 'money_scale', 'value' => '100']);
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            if (! DB::table('settings')->where('key', 'money_scale')->exists()) {
                return;
            }
            $currency = DB::table('settings')->where('key', 'currency')->value('value') ?? 'IDR';
            if ($currency !== 'MYR') {
                $div = DB::connection()->getDriverName() === 'mysql' ? ' DIV ' : ' / ';
                foreach (self::MONEY as $table => $columns) {
                    DB::table($table)->update(array_combine($columns, array_map(fn ($c) => DB::raw("($c + 50){$div}100"), $columns)));
                }
            }
            DB::table('settings')->where('key', 'money_scale')->delete();
        });
    }
};
