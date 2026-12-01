<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voiding instead of deleting: a voided payment stays in the list (and the order
 * history) but no longer counts towards the paid total; a voided invoice becomes
 * a cancelled order that keeps its invoice number. request_key makes a repeated
 * payment submit (double click, retry after a timeout) record only once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invoice_payments', 'voided_at')) {
            Schema::table('invoice_payments', function (Blueprint $table) {
                $table->dateTime('voided_at')->nullable();
                $table->foreignId('voided_by')->nullable()->constrained('users');
                $table->string('void_reason', 255)->nullable();
                $table->string('request_key', 64)->nullable();
                $table->unique(['order_id', 'request_key']);
            });
        }
        if (! Schema::hasColumn('orders', 'voided_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dateTime('voided_at')->nullable();
                $table->foreignId('voided_by')->nullable()->constrained('users');
                $table->string('void_reason', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'request_key']);
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason', 'request_key']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
