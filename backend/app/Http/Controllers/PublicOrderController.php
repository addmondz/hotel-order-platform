<?php

namespace App\Http\Controllers;

use App\Support\OrderFlow;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Public order page (/o/{token}): anyone with the link sees the hotel name and the items
 * (quantity and unit, never prices) and can tick a line packed or untick it. When every
 * line is ticked an invoiced order becomes packed; unticking one returns it to invoiced.
 * The token is a random 8-character id, not the order number. Rate-limited per IP.
 * Staff create, share, rotate or revoke the link (PackingLinkController); an unknown or
 * revoked token gets the same 404. Only the hotel name, item names, codes, quantities and
 * units are exposed: no prices, phone, address, notes or staff names.
 */
class PublicOrderController extends Controller
{
    private const TOKEN = '/\A[A-Za-z0-9]{8,16}\z/';

    public function show(string $token): JsonResponse
    {
        $order = $this->find($token);

        return $this->json($this->payload($order));
    }

    public function pack(Request $request, string $token, string $position): JsonResponse
    {
        abort_unless(preg_match('/\A\d{1,3}\z/', $position), 404, __('Order not found.'));
        $input = $request->json()->all();
        if (! is_bool($input['packed'] ?? null)) {
            throw ValidationException::withMessages(['packed' => __('Packed must be true or false.')]);
        }
        $packed = $input['packed'];
        $productId = $input['productId'] ?? null;
        $unit = $input['unit'] ?? null;

        $order = DB::transaction(function () use ($token, $position, $packed, $productId, $unit) {
            $order = $this->find($token, lock: true);
            abort_unless(in_array($order->status, OrderFlow::PACKABLE, true), 409, __('This order has been shipped or closed, so packing can no longer change.'));
            $line = DB::table('order_items')->where('order_id', $order->id)->where('position', (int) $position)->first();
            // The page was opened before an edit changed this line: ask for a reload instead of ticking the wrong item.
            abort_unless($line && (int) $line->product_id === (int) $productId && $line->unit === $unit, 409,
                __('This order was just changed. Reload the page and try again.'));
            if (($line->packed_at !== null) !== $packed) {
                $at = now('UTC')->toDateTimeString();
                DB::table('order_items')->where('order_id', $order->id)->where('position', (int) $position)->update(['packed_at' => $packed ? $at : null]);
                OrderFlow::syncPacking((int) $order->id, null, $at);
            }

            return $this->find($token);
        }, 3);

        return $this->json($this->payload($order));
    }

    private function find(string $token, bool $lock = false): object
    {
        abort_unless(preg_match(self::TOKEN, $token), 404, __('Order not found.'));
        $query = DB::table('orders')->where('share_token', $token);
        $order = ($lock ? $query->lockForUpdate() : $query)->first(['id', 'customer_name', 'status', 'created_at', 'share_token']);
        // MySQL compares case-insensitively; the token must match exactly.
        abort_unless($order && hash_equals((string) $order->share_token, $token), 404, __('Order not found.'));

        return $order;
    }

    private function payload(object $order): array
    {
        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('position')
            ->get(['position', 'product_id', 'product_name', 'product_sku', 'unit', 'quantity', 'packed_at']);
        $updated = collect([$order->created_at, ...$items->pluck('packed_at')->filter()->all()])->max();

        return [
            'code' => sprintf('#%04d', $order->id),
            'hotel' => $order->customer_name,
            'orderDate' => $this->iso($order->created_at),
            'status' => $order->status,
            'packable' => in_array($order->status, OrderFlow::PACKABLE, true),
            'packedCount' => $items->whereNotNull('packed_at')->count(),
            'itemCount' => $items->count(),
            'updatedAt' => $this->iso($updated),
            'items' => $items->map(fn ($l) => [
                'position' => (int) $l->position, 'productId' => (int) $l->product_id, 'productName' => $l->product_name,
                'sku' => $l->product_sku ?? null, 'unit' => $l->unit, 'quantity' => $l->quantity / 1000, 'packed' => $l->packed_at !== null,
            ])->values()->all(),
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload, 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer']);
    }
}
