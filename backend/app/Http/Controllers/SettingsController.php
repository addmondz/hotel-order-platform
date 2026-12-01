<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Support\BusinessTime;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Business-wide settings. Every signed-in account can read them; only staff can change them. */
class SettingsController extends Controller
{
    /** Seller details printed on invoices: setting key => [API field, max length]. */
    private const BUSINESS = ['business_name', 'business_phone', 'business_address'];

    /**
     * Seller details from the business's own nota (Edmond's SKT reference, 1 Dec 2026), used
     * until Settings > Business is saved. A saved value, even an empty one, always wins.
     */
    public const BUSINESS_DEFAULTS = ['business_name' => 'SKT', 'business_phone' => '3062424 / 082371366667', 'business_address' => ''];

    private const BUSINESS_FIELDS = ['businessName' => ['business_name', 'Business name', 120], 'businessPhone' => ['business_phone', 'Business phone', 80], 'businessAddress' => ['business_address', 'Business address', 300]];

    private function payload(): array
    {
        $values = DB::table('settings')->whereIn('key', ['language', ...self::BUSINESS])->pluck('value', 'key');
        $language = $values['language'] ?? null;

        return [
            'currency' => Money::currency(),
            'currencies' => array_keys(Money::CURRENCIES),
            'language' => in_array($language, SetLocale::LOCALES, true) ? $language : 'id',
            'languages' => SetLocale::LOCALES,
            'timezone' => BusinessTime::zone(),
            'timezoneLabel' => BusinessTime::label(),
            'timezones' => BusinessTime::ZONES,
            // Seller block on the printed invoice (Settings > Business).
            'businessName' => (string) ($values['business_name'] ?? self::BUSINESS_DEFAULTS['business_name']),
            'businessPhone' => (string) ($values['business_phone'] ?? self::BUSINESS_DEFAULTS['business_phone']),
            'businessAddress' => (string) ($values['business_address'] ?? self::BUSINESS_DEFAULTS['business_address']),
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
        if (array_key_exists('timezone', $input)) {
            abort_unless(is_string($input['timezone']) && array_key_exists($input['timezone'], BusinessTime::ZONES), 400, __('Choose a supported time zone.'));
            DB::table('settings')->updateOrInsert(['key' => 'timezone'], ['value' => $input['timezone']]);
            BusinessTime::forget();
        }
        foreach (self::BUSINESS_FIELDS as $field => [$key, $label, $max]) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field] ?? '';
            abort_unless(is_string($value), 400, __(':label must be text.', ['label' => __($label)]));
            $value = trim(preg_replace('/[ \t]+/', ' ', str_replace("\r", '', $value)));
            abort_if(mb_strlen($value) > $max, 400, __(':label must be at most :max characters.', ['label' => __($label), 'max' => $max]));
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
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
