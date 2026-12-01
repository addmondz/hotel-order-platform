<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Product codes in the format of the business's paper invoices: the first
 * letter of the product name in capitals plus four digits, e.g. B0065
 * "Bawang Goreng", D0224 "Daun Seledri". New products get the next free
 * number for their letter; codes stay unique and can be edited.
 */
class ProductCode
{
    public static function letter(string $name): string
    {
        $first = strtoupper(substr(Str::ascii(ltrim($name)), 0, 1));

        return preg_match('/^[A-Z]$/', $first) ? $first : 'X';
    }

    /** Next free code for the product name's letter (letter + 4 digits). */
    public static function next(string $name, array $taken = []): string
    {
        $letter = self::letter($name);
        $max = 0;
        $codes = DB::table('products')->whereRaw('UPPER(sku) LIKE ?', [$letter.'%'])->pluck('sku')->all();
        foreach (array_merge($codes, $taken) as $code) {
            if (preg_match('/^'.$letter.'(\d{4})$/i', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        $number = $max + 1;
        while ($number <= 9999) {
            $code = $letter.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
            if (! in_array($code, $taken, true) && ! DB::table('products')->whereRaw('UPPER(sku) = ?', [$code])->exists()) {
                return $code;
            }
            $number++;
        }
        // All 9999 numbers used for this letter: fall back to the first free gap.
        for ($number = 1; $number <= 9999; $number++) {
            $code = $letter.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
            if (! in_array($code, $taken, true) && ! DB::table('products')->whereRaw('UPPER(sku) = ?', [$code])->exists()) {
                return $code;
            }
        }
        abort(409, __('No free product code is left for the letter :letter.', ['letter' => $letter]));
    }
}
