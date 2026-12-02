<?php

use App\Support\UsernameSlug;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Round 9: the order flow (pending → invoiced → packed → shipped → partial_paid →
 * completed → refunded), unpriced lines (staff type every price), packing ticks,
 * public share links, monthly invoice numbers (SL 202512 0001) and usernames
 * for every account.
 *
 * Existing statuses: open → pending; invoiced → completed when fully paid,
 * partial_paid when partly paid, otherwise invoiced; cancelled stays.
 * Old invoice numbers (INV-000081) are kept. orders.delivery_date is the optional
 * delivery date a hotel asks for on the confirm step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_price')->nullable()->change();
            $table->unsignedBigInteger('line_total')->nullable()->change();
            $table->dateTime('packed_at')->nullable();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('share_token', 16)->nullable()->unique();
            $table->dateTime('shipped_at')->nullable();
            // Optional delivery date the hotel asks for when confirming an order.
            $table->date('delivery_date')->nullable();
        });
        Schema::table('order_events', function (Blueprint $table) {
            // Ticks and status changes from a public share link have no signed-in user.
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
        Schema::create('invoice_sequences', function (Blueprint $table) {
            $table->string('period', 6)->primary();
            $table->unsignedInteger('last_number');
        });

        DB::table('orders')->whereNull('share_token')->orderBy('id')->select('id')->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                do {
                    $token = Str::random(8);
                } while (DB::table('orders')->where('share_token', $token)->exists());
                DB::table('orders')->where('id', $row->id)->update(['share_token' => $token]);
            }
        });

        $paid = '(SELECT COALESCE(SUM(p.amount), 0) FROM invoice_payments p WHERE p.order_id = orders.id AND p.voided_at IS NULL)';
        DB::table('orders')->where('status', 'open')->update(['status' => 'pending']);
        DB::table('orders')->where('status', 'invoiced')->whereRaw("$paid >= orders.total")->update(['status' => 'completed']);
        DB::table('orders')->where('status', 'invoiced')->whereRaw("$paid > 0")->update(['status' => 'partial_paid']);

        // Accounts whose username is an email address get a plain username; the address
        // moves to `email`, so signing in with it keeps working.
        foreach (DB::table('users')->where('username', 'like', '%@%')->orderBy('id')->get() as $user) {
            $base = $user->customer_id
                ? (string) DB::table('customers')->where('id', $user->customer_id)->value('name')
                : Str::before($user->username, '@');
            $username = UsernameSlug::available($base, $user->id);
            $email = $user->email;
            if ($email === null && ! DB::table('users')->where('email', $user->username)->exists()) {
                $email = $user->username;
            }
            DB::table('users')->where('id', $user->id)->update(['username' => $username, 'email' => $email]);
        }
    }

    public function down(): void
    {
        // Restoring the pre-r9 backup is the supported rollback; this keeps the schema usable.
        DB::table('orders')->where('status', 'pending')->update(['status' => 'open']);
        DB::table('orders')->whereIn('status', ['packed', 'shipped', 'partial_paid', 'completed', 'refunded'])->update(['status' => 'invoiced']);
        DB::table('order_items')->whereNull('unit_price')->update(['unit_price' => 0, 'line_total' => 0]);
        DB::table('order_events')->whereNull('user_id')->delete();
        Schema::dropIfExists('invoice_sequences');
        Schema::table('order_events', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['share_token']);
            $table->dropColumn(['share_token', 'shipped_at', 'delivery_date']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('packed_at');
            $table->unsignedBigInteger('unit_price')->nullable(false)->change();
            $table->unsignedBigInteger('line_total')->nullable(false)->change();
        });
    }
};
