<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Business-wide settings. Every signed-in account can read them; only staff can change them. */
class SettingsController extends Controller
{
    private function payload(): array
    {
        $language = DB::table('settings')->where('key', 'language')->value('value');

        return [
            'currency' => Money::currency(),
            'currencies' => array_keys(Money::CURRENCIES),
            'language' => in_array($language, SetLocale::LOCALES, true) ? $language : 'id',
            'languages' => SetLocale::LOCALES,
        ];
    }

    public function show(): JsonResponse
    {
        return response()->json($this->payload(), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->json()->all();
        if (array_key_exists('currency', $input)) {
            $currency = $input['currency'];
            abort_unless(is_string($currency) && array_key_exists($currency, Money::CURRENCIES), 400, __('Choose IDR or MYR.'));
            $this->changeCurrency($currency);
        }
        if (array_key_exists('language', $input)) {
            abort_unless(in_array($input['language'], SetLocale::LOCALES, true), 400, __('Choose id or en.'));
            DB::table('settings')->updateOrInsert(['key' => 'language'], ['value' => $input['language']]);
        }

        return $this->show();
    }

    /**
     * Switch the business currency. Amounts keep their nominal value (no exchange
     * rate): RM 125.50 becomes Rp 126 and Rp 125.000 becomes RM 125,000.00.
     * Line totals, order totals and balances are recalculated so they stay consistent.
     */
    private function changeCurrency(string $to): void
    {
        DB::transaction(function () use ($to) {
            $from = DB::table('settings')->where('key', 'currency')->lockForUpdate()->value('value') ?? Money::DEFAULT_CURRENCY;
            if (! array_key_exists($from, Money::CURRENCIES)) {
                $from = Money::DEFAULT_CURRENCY;
            }
            if ($from !== $to) {
                $shift = Money::places($to) - Money::places($from);
                $scale = 10 ** abs($shift);
                // Integer division in both MySQL (DIV) and SQLite (integer /).
                $div = DB::connection()->getDriverName() === 'mysql' ? ' DIV ' : ' / ';
                $expr = fn (string $column) => $shift > 0 ? "$column * $scale" : "($column + ".intdiv($scale, 2).")$div$scale";
                foreach (['product_units' => 'price', 'customer_prices' => 'price', 'order_items' => 'unit_price', 'invoice_payments' => 'amount'] as $table => $column) {
                    DB::table($table)->update([$column => DB::raw($expr($column))]);
                }
                // Recalculate line and order totals from the rescaled prices.
                DB::table('order_items')->update(['line_total' => DB::raw("(quantity * unit_price + 500){$div}1000")]);
                DB::table('orders')->update(['total' => DB::raw('COALESCE((SELECT SUM(order_items.line_total) FROM order_items WHERE order_items.order_id = orders.id), 0)')]);
            }
            DB::table('settings')->updateOrInsert(['key' => 'currency'], ['value' => $to]);
        });
        Money::forget();
    }
}
