<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Business currency and integer money amounts.
 *
 * Amounts are stored as integers in the currency's smallest display unit:
 * whole rupiah for IDR (0 decimals) and sen for MYR (2 decimals).
 */
class Money
{
    public const CURRENCIES = ['IDR' => 0, 'MYR' => 2];

    public const DEFAULT_CURRENCY = 'IDR';

    /** Largest single price, in major units (Rp 999.999.999 / RM 999,999.99). */
    private const MAX_PRICE_MAJOR = ['IDR' => 999_999_999, 'MYR' => 999_999];

    private const MEMO = 'orderdesk.currency';

    public static function currency(): string
    {
        $request = request();
        $memo = $request->attributes->get(self::MEMO);
        if (is_string($memo)) {
            return $memo;
        }
        $value = Schema::hasTable('settings') ? DB::table('settings')->where('key', 'currency')->value('value') : null;
        $currency = array_key_exists((string) $value, self::CURRENCIES) ? (string) $value : self::DEFAULT_CURRENCY;
        $request->attributes->set(self::MEMO, $currency);

        return $currency;
    }

    public static function forget(): void
    {
        request()->attributes->remove(self::MEMO);
    }

    public static function places(?string $currency = null): int
    {
        return self::CURRENCIES[$currency ?? self::currency()];
    }

    public static function factor(?string $currency = null): int
    {
        return 10 ** self::places($currency);
    }

    /** Stored integer to the API number (whole rupiah stay integers). */
    public static function out(int|string|null $minor): int|float
    {
        $minor = (int) ($minor ?? 0);
        $factor = self::factor();

        return $factor === 1 ? $minor : $minor / $factor;
    }

    public static function maxPrice(): int
    {
        $currency = self::currency();

        return self::MAX_PRICE_MAJOR[$currency] * self::factor($currency) + (self::factor($currency) - 1);
    }

    /** Parse a non-negative amount with at most the currency's decimals into the stored integer. */
    public static function parse(mixed $value, string $label, ?int $maximum = null, bool $positive = false): int
    {
        $places = self::places();
        $pattern = $places === 0 ? '/^\d{1,13}(?:\.0{1,2})?$/D' : '/^\d{1,13}(?:\.\d{1,'.$places.'})?$/D';
        if (is_float($value)) {
            $value = (string) $value; // shortest round-trip form: 2.345 stays 2.345 and is rejected
        }
        $message = $places === 0
            ? __(':label must be a whole number of rupiah.', ['label' => __($label)])
            : __(':label must have up to :places decimal places.', ['label' => __($label), 'places' => $places]);
        abort_unless((is_int($value) || is_string($value)) && preg_match($pattern, (string) $value), 400, $message);
        $parts = explode('.', (string) $value, 2);
        $whole = $parts[0];
        abort_if(strlen(ltrim($whole, '0')) > 13, 400, __(':label is out of range.', ['label' => __($label)]));
        $result = (int) $whole * (10 ** $places) + ($places ? (int) str_pad(substr($parts[1] ?? '', 0, $places), $places, '0') : 0);
        abort_if($result > ($maximum ?? self::maxPrice()) || ($positive && $result === 0), 400, __(':label is out of range.', ['label' => __($label)]));

        return $result;
    }

    /**
     * Columns holding money, rescaled when the business currency changes so
     * that the nominal amount stays the same (no exchange-rate conversion).
     */
    public const COLUMNS = [
        'product_units' => ['price'],
        'customer_prices' => ['price'],
        'order_items' => ['unit_price', 'line_total'],
        'orders' => ['total'],
        'invoice_payments' => ['amount'],
    ];
}
