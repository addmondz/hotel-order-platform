<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff side of the public packing link (/o/{token}): read, create, rotate or revoke it.
 * The token lives on orders.share_token; revoking clears it, so the old link returns
 * the same 404 as an unknown one.
 */
class PackingLinkController extends Controller
{
    public function show(string $id): JsonResponse
    {
        return response()->json($this->payload($this->orderId($id)));
    }

    /** Create the link, or return the active one. */
    public function store(string $id): JsonResponse
    {
        $orderId = $this->orderId($id);
        $created = DB::transaction(function () use ($orderId) {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first(['share_token']);
            if ($order->share_token !== null) {
                return false;
            }
            DB::table('orders')->where('id', $orderId)->update(['share_token' => OrderDeskController::newShareToken()]);

            return true;
        });

        return response()->json($this->payload($orderId), $created ? 201 : 200);
    }

    /** Revoke the link; with ?rotate=1 a new token replaces it at once. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $orderId = $this->orderId($id);
        $rotate = in_array($request->query('rotate'), ['1', 'true'], true);
        DB::transaction(function () use ($orderId, $rotate) {
            DB::table('orders')->where('id', $orderId)->lockForUpdate()->first(['id']);
            DB::table('orders')->where('id', $orderId)->update(['share_token' => $rotate ? OrderDeskController::newShareToken() : null]);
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
        $token = DB::table('orders')->where('id', $orderId)->value('share_token');
        $items = DB::table('order_items')->where('order_id', $orderId)->get(['packed_at']);
        $updated = $items->pluck('packed_at')->filter()->max();

        return [
            'active' => $token !== null,
            'token' => $token,
            'path' => $token === null ? null : '/o/'.$token,
            'packed' => $items->whereNotNull('packed_at')->count(),
            'total' => $items->count(),
            'updatedAt' => $updated === null ? null : CarbonImmutable::parse($updated, 'UTC')->toISOString(),
        ];
    }
}
