<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Usernames from a name: "Hotel WTC" → hotelwtc, then hotelwtc2, hotelwtc3 … when taken. */
class UsernameSlug
{
    public const PATTERN = '/\A[a-z0-9][a-z0-9._-]{2,63}\z/';

    public static function base(string $name): string
    {
        $slug = preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($name))) ?? '';
        if (strlen($slug) < 3) {
            $slug = 'hotel'.$slug;
        }

        return substr($slug, 0, 56);
    }

    public static function available(string $name, ?int $ignoreUserId = null): string
    {
        $base = self::base($name);
        $taken = DB::table('users')->where('username', 'like', $base.'%')
            ->when($ignoreUserId, fn ($q) => $q->where('id', '!=', $ignoreUserId))
            ->pluck('username')->map(fn ($u) => Str::lower($u))->flip();
        $candidate = $base;
        for ($n = 2; isset($taken[$candidate]); $n++) {
            $candidate = $base.$n;
        }

        return $candidate;
    }
}
