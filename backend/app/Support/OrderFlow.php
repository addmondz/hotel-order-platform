<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Order statuses, in flow order:
 *   pending → invoiced → packed → shipped → partial_paid → completed → refunded
 * plus cancelled (an order cancelled before invoicing, or a voided invoice).
 *
 * - pending: entered, or edited by the hotel; staff type the prices, then send the invoice.
 * - packed: set automatically when every line is ticked (share link); unticking returns to invoiced.
 * - shipped / partial_paid / completed: after shipping, the status follows the payments.
 * - refunded: set by staff; it no longer counts as owed.
 */
class OrderFlow
{
    public const STATUSES = ['pending', 'invoiced', 'packed', 'shipped', 'partial_paid', 'completed', 'refunded', 'cancelled'];

    /** Statuses with a live invoice: payments allowed, counted in balances and statements. */
    public const BILLED = ['invoiced', 'packed', 'shipped', 'partial_paid', 'completed'];

    /** Statuses after shipping, which follow the payments. */
    public const AFTER_SHIPPING = ['shipped', 'partial_paid', 'completed'];

    /** Packing ticks can change until the order ships. */
    public const PACKABLE = ['pending', 'invoiced', 'packed'];

    /** Orders staff can still edit (hotels use HOTEL_EDITABLE). */
    public const EDITABLE = ['pending', 'invoiced', 'packed', 'shipped', 'partial_paid', 'completed'];

    /**
     * Statuses a hotel can still edit (any edit sends the order back to pending).
     * Not editable: shipped, completed, refunded, cancelled.
     */
    public const HOTEL_EDITABLE = ['pending', 'invoiced', 'packed', 'partial_paid'];

    /** Orders that no longer need packing: their packing link stops working. */
    public const LINK_CLOSED = ['completed', 'refunded', 'cancelled'];

    /** A packing link lives this many days from its creation or renewal (new link, rotate, regenerate). */
    public const LINK_DAYS = 14;

    public static function linkExpiry(): string
    {
        return now('UTC')->addDays(self::LINK_DAYS)->toDateTimeString();
    }

    /** True while the link works: it has a token, the order is not closed and the expiry has not passed. */
    public static function linkActive(?string $token, string $status, ?string $expiresAt): bool
    {
        if ($token === null || in_array($status, self::LINK_CLOSED, true) || $expiresAt === null) {
            return false;
        }

        return CarbonImmutable::parse($expiresAt, 'UTC')->isFuture();
    }

    public static function billed(string $status): bool
    {
        return in_array($status, self::BILLED, true);
    }

    /** "orders.status IN (...)" for the billed statuses. */
    public static function billedSql(string $column = 'orders.status'): string
    {
        return $column." IN ('".implode("','", self::BILLED)."')";
    }

    public static function paidCents(int $orderId): int
    {
        return (int) DB::table('invoice_payments')->where('order_id', $orderId)->whereNull('voided_at')->sum('amount');
    }

    /**
     * After shipping, the status follows the payments: nothing paid = shipped,
     * part paid = partial_paid, all paid = completed. Call under the order row lock.
     */
    public static function settle(int $orderId, ?int $userId, string $at): ?string
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['status', 'total']);
        if (! $order || ! in_array($order->status, self::AFTER_SHIPPING, true)) {
            return null;
        }
        $paid = self::paidCents($orderId);
        $next = $paid >= (int) $order->total ? 'completed' : ($paid > 0 ? 'partial_paid' : 'shipped');

        return self::move($orderId, $order->status, $next, $userId, $at);
    }

    /**
     * Ticks decide between invoiced and packed: every line ticked = packed,
     * any line unticked = back to invoiced. Call under the order row lock.
     */
    public static function syncPacking(int $orderId, ?int $userId, string $at): ?string
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['status']);
        if (! $order || ! in_array($order->status, ['invoiced', 'packed'], true)) {
            return null;
        }
        $lines = DB::table('order_items')->where('order_id', $orderId);
        $all = (clone $lines)->count();
        $packed = (clone $lines)->whereNotNull('packed_at')->count();
        $next = $all > 0 && $packed === $all ? 'packed' : 'invoiced';

        return self::move($orderId, $order->status, $next, $userId, $at);
    }

    private static function move(int $orderId, string $from, string $to, ?int $userId, string $at): ?string
    {
        if ($from === $to) {
            return null;
        }
        DB::table('orders')->where('id', $orderId)->update(['status' => $to]);
        DB::table('order_events')->insert([
            'order_id' => $orderId, 'user_id' => $userId, 'action' => $to, 'happened_at' => $at,
            'details' => json_encode(['from' => $from, 'to' => $to, 'automatic' => true]),
        ]);

        return $to;
    }

    /** Next monthly invoice number, "SL 202512 0001"; the sequence restarts each month. Call inside a transaction. */
    public static function nextInvoiceNumber(): string
    {
        $period = now(BusinessTime::zone())->format('Ym');
        DB::table('invoice_sequences')->insertOrIgnore(['period' => $period, 'last_number' => 0]);
        $row = DB::table('invoice_sequences')->where('period', $period)->lockForUpdate()->first();
        $next = (int) $row->last_number + 1;
        DB::table('invoice_sequences')->where('period', $period)->update(['last_number' => $next]);

        return sprintf('SL %s %04d', $period, $next);
    }
}
