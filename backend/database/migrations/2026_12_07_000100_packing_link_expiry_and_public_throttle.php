<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 9b: packing links expire (14 days after the link is created or renewed, and as soon
 * as the order is completed, refunded or cancelled) and the public pages get their own
 * atomic rate-limit counters.
 *
 * orders.share_expires_at is backfilled for every order that has a token: open orders get
 * 14 days from now (so no live link dies at deploy), closed orders (completed, refunded,
 * cancelled) expire now. public_throttle holds one row per limiter bucket; it is written with
 * a single atomic upsert so parallel requests and workers share one exact counter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dateTime('share_expires_at')->nullable();
        });
        Schema::create('public_throttle', function (Blueprint $table) {
            $table->string('bucket', 64)->primary();
            $table->unsignedInteger('hits');
            $table->unsignedInteger('expires_at')->index();
        });

        $now = now('UTC');
        DB::table('orders')->whereNotNull('share_token')->whereIn('status', ['completed', 'refunded', 'cancelled'])
            ->update(['share_expires_at' => $now->toDateTimeString()]);
        DB::table('orders')->whereNotNull('share_token')->whereNull('share_expires_at')
            ->update(['share_expires_at' => $now->copy()->addDays(14)->toDateTimeString()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('public_throttle');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('share_expires_at');
        });
    }
};
