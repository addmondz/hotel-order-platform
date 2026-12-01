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
     * Switch the business currency. Display-only: amounts are stored in hundredths
     * of the major unit for both currencies, so nothing is rescaled or rounded.
     * Rp 125.000 shows as RM 125,000.00 and RM 10.50 as Rp 10,50.
     */
    private function changeCurrency(string $to): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'currency'], ['value' => $to]);
        Money::forget();
    }
}
