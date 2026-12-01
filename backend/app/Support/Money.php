<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Business currency and integer money amounts (fixed scale of 1/100).
 */
class Money
{
    /** Decimals each currency shows and accepts: whole rupiah, ringgit with sen. */
    public const CURRENCIES = ['IDR' => 0, 'MYR' => 2];

    public const DEFAULT_CURRENCY = 'IDR';

    /**
     * Every amount is stored as an integer in hundredths of the major unit,
     * whatever the business currency is. Rp 1.250.000 is stored as 125000000
     * and RM 12.50 as 1250. Switching the currency only changes the symbol and
     * format; stored amounts are never rescaled or rounded.
     */
    public const SCALE = 100;

    /** Largest single price, in major units, for both currencies (Rp 999.999.999 / RM 999,999,999.99). */
    public const MAX_PRICE_MAJOR = 999_999_999;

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

    /** Decimals accepted on input in the given (or current) currency. */
    public static function places(?string $currency = null): int
    {
        return self::CURRENCIES[$currency ?? self::currency()];
    }

    /** Stored integer to the API number in major units (whole amounts stay integers). */
    public static function out(int|string|null $minor): int|float
    {
        $minor = (int) ($minor ?? 0);

        return $minor % self::SCALE === 0 ? intdiv($minor, self::SCALE) : $minor / self::SCALE;
    }

    /** Largest line or order total, in major units: Rp 999.999.999.999 (what the printed invoice fits). */
    public const MAX_TOTAL_MAJOR = 999_999_999_999;

    public static function maxTotal(): int
    {
        return self::MAX_TOTAL_MAJOR * self::SCALE;
    }

    /** "Rp 999.999.999.999" / "RM 999,999,999,999.00" for messages. */
    public static function format(int $minor): string
    {
        $value = $minor / self::SCALE;

        return self::places() === 0 ? 'Rp '.number_format($value, 0, ',', '.') : 'RM '.number_format($value, 2, '.', ',');
    }

    public static function maxPrice(): int
    {
        return self::MAX_PRICE_MAJOR * self::SCALE + self::SCALE - 1;
    }

    /**
     * Line total from a quantity in thousandths and a stored unit price.
     * Rupiah lines are rounded to whole rupiah; ringgit lines to the sen.
     */
    public static function lineTotal(int $quantityMilli, int $unitMinor): int
    {
        $total = intdiv($quantityMilli * $unitMinor + 500, 1000);
        if (self::places() === 0) {
            $total = intdiv($total + intdiv(self::SCALE, 2), self::SCALE) * self::SCALE;
        }

        return $total;
    }

    /**
     * Parse a non-negative amount in major units into the stored integer.
     * IDR accepts whole rupiah, MYR up to two decimals. When $keep is given and
     * the value equals it exactly (an unchanged amount saved under the other
     * currency), it is accepted as is so old records stay editable.
     */
    public static function parse(mixed $value, string $label, ?int $maximum = null, bool $positive = false, ?int $keep = null): int
    {
        $places = self::places();
        if (is_float($value)) {
            $value = (string) $value; // shortest round-trip form: 2.345 stays 2.345 and is rejected
        }
        $valid = (is_int($value) || is_string($value)) && preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', (string) $value);
        $result = null;
        if ($valid) {
            $parts = explode('.', (string) $value, 2);
            abort_if(strlen(ltrim($parts[0], '0')) > 13, 400, __(':label is out of range.', ['label' => __($label)]));
            $fraction = (int) str_pad($parts[1] ?? '', 2, '0');
            $result = (int) $parts[0] * self::SCALE + $fraction;
            $exact = $keep !== null && $result === $keep;
            if (! $exact && $places === 0 && $fraction !== 0) {
                $valid = false;
            }
        }
        $message = $places === 0
            ? __(':label must be a whole number of rupiah.', ['label' => __($label)])
            : __(':label must have up to :places decimal places.', ['label' => __($label), 'places' => $places]);
        abort_unless($valid, 400, $message);
        abort_if($result > ($maximum ?? self::maxPrice()) || ($positive && $result === 0), 400, __(':label is out of range.', ['label' => __($label)]));

        return $result;
    }

    /** Columns holding money (all in hundredths of the major unit). */
    public const COLUMNS = [
        'product_units' => ['price'],
        'customer_prices' => ['price'],
        'order_items' => ['unit_price', 'line_total'],
        'orders' => ['total'],
        'invoice_payments' => ['amount'],
    ];
}
