<?php

namespace App\Http\Controllers;

use App\Support\OrderFlow;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff side of the public packing link (/o/{token}): read, create, rotate or revoke it.
 * The token lives on orders.share_token and works for 14 days from when it was created or
 * renewed (orders.share_expires_at), and only while the order is not completed, refunded or
 * cancelled. Revoking clears the token, so the old link returns the same 404 as an unknown one.
 */
class PackingLinkController extends Controller
{
    public function show(string $id): JsonResponse
    {
        return response()->json($this->payload($this->orderId($id)));
    }

    /** Create the link, or return the active one. An expired link is replaced by a new token with a fresh 14 days. */
    public function store(string $id): JsonResponse
    {
        $orderId = $this->orderId($id);
        $created = DB::transaction(function () use ($orderId) {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first(['status', 'share_token', 'share_expires_at']);
            abort_if(in_array($order->status, OrderFlow::LINK_CLOSED, true), 409, __('This order is closed, so it has no packing link.'));
            if (OrderFlow::linkActive($order->share_token, $order->status, $order->share_expires_at)) {
                return false;
            }
            DB::table('orders')->where('id', $orderId)->update(['share_token' => OrderDeskController::newShareToken(), 'share_expires_at' => OrderFlow::linkExpiry()]);

            return true;
        });

        return response()->json($this->payload($orderId), $created ? 201 : 200);
    }

    /** Revoke the link; with ?rotate=1 a new token with a fresh 14 days replaces it at once. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $orderId = $this->orderId($id);
        $rotate = in_array($request->query('rotate'), ['1', 'true'], true);
        DB::transaction(function () use ($orderId, $rotate) {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first(['status']);
            abort_if($rotate && in_array($order->status, OrderFlow::LINK_CLOSED, true), 409, __('This order is closed, so it has no packing link.'));
            DB::table('orders')->where('id', $orderId)->update($rotate
                ? ['share_token' => OrderDeskController::newShareToken(), 'share_expires_at' => OrderFlow::linkExpiry()]
                : ['share_token' => null, 'share_expires_at' => null]);
        });

        return response()->json($this->payload($orderId));
    }

    private function orderId(string $id): int
    {
        abort_unless(preg_match('/^\d{1,15}$/D', $id) && (int) $id > 0, 422, __(':label must be a positive integer.', ['label' => __('ID')]));
        $orderId = (int) $id;
        abort_unless(DB::table('orders')->where('id', $orderId)->exists(), 404, __('Order not found.'));

        return $orderId;
    }

    private function payload(int $orderId): array
    {
        $order = DB::table('orders')->where('id', $orderId)->first(['status', 'share_token', 'share_expires_at']);
        $items = DB::table('order_items')->where('order_id', $orderId)->get(['packed_at']);
        $updated = $items->pluck('packed_at')->filter()->max();
        $closed = in_array($order->status, OrderFlow::LINK_CLOSED, true);
        $active = OrderFlow::linkActive($order->share_token, $order->status, $order->share_expires_at);
        $expiresAt = $order->share_expires_at === null ? null : CarbonImmutable::parse($order->share_expires_at, 'UTC');

        return [
            'active' => $active,
            'closed' => $closed,
            'expired' => $order->share_token !== null && ! $closed && $expiresAt !== null && $expiresAt->isPast(),
            'token' => $active ? $order->share_token : null,
            'path' => $active ? '/o/'.$order->share_token : null,
            'expiresAt' => $active ? $expiresAt->toISOString() : null,
            'packed' => $items->whereNotNull('packed_at')->count(),
            'total' => $items->count(),
            'updatedAt' => $updated === null ? null : CarbonImmutable::parse($updated, 'UTC')->toISOString(),
        ];
    }
}
