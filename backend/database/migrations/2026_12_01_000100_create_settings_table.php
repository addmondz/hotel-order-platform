<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->text('value');
        });
        // Existing installs priced in sen keep MYR; new installs default to rupiah.
        $hasData = DB::table('product_units')->exists() || DB::table('orders')->exists();
        DB::table('settings')->insert([
            ['key' => 'currency', 'value' => $hasData ? 'MYR' : 'IDR'],
            ['key' => 'language', 'value' => 'id'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
