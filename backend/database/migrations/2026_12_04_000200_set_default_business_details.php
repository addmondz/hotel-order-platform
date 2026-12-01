<?php

use App\Http\Controllers\SettingsController;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seller details from the business's own nota (SKT): name and phone line, no address.
 * Only fills settings that are missing or empty, so details someone already typed in
 * Settings > Business are kept. They stay editable there.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (SettingsController::BUSINESS_DEFAULTS as $key => $value) {
            if ($value === '') {
                continue;
            }
            $current = DB::table('settings')->where('key', $key)->value('value');
            if ($current === null || trim((string) $current) === '') {
                DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
            }
        }
    }

    public function down(): void
    {
        // Values may have been edited since; leave them.
    }
};
