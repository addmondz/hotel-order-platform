<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The business time zone (setting `timezone`, default Asia/Jakarta = WIB).
 * Used for "today", month boundaries, date filters and every printed date.
 */
class BusinessTime
{
    /** Allowed zones and their Indonesian/Malaysian labels. */
    public const ZONES = [
        'Asia/Jakarta' => 'WIB',
        'Asia/Makassar' => 'WITA',
        'Asia/Jayapura' => 'WIT',
        'Asia/Kuala_Lumpur' => 'MYT',
    ];

    public const DEFAULT = 'Asia/Jakarta';

    private const MEMO = 'orderdesk.timezone';

    public static function zone(): string
    {
        $request = request();
        $memo = $request->attributes->get(self::MEMO);
        if (is_string($memo)) {
            return $memo;
        }
        $value = Schema::hasTable('settings') ? DB::table('settings')->where('key', 'timezone')->value('value') : null;
        $zone = array_key_exists((string) $value, self::ZONES) ? (string) $value : self::DEFAULT;
        $request->attributes->set(self::MEMO, $zone);

        return $zone;
    }

    public static function forget(): void
    {
        request()->attributes->remove(self::MEMO);
    }

    public static function label(?string $zone = null): string
    {
        return self::ZONES[$zone ?? self::zone()];
    }
}
