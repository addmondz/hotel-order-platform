<?php

namespace App\Http\Controllers;

use App\Support\Money;
use App\Support\OrderFlow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class HotelPortalController extends Controller
{
    private function hotelId(Request $request): int
    {
        $id = $request->user()?->customer_id;
        abort_unless($id, 403, 'A hotel account is required.');

        return (int) $id;
    }

    public function catalog(Request $request): JsonResponse
    {
        $hotelId = $this->hotelId($request);
        $hotel = DB::table('customers')->where('id', $hotelId)->first(['id', 'name']);
        abort_unless($hotel, 404, 'Hotel not found.');
        $products = DB::table('products')->where('products.active', true)
            ->whereExists(fn ($q) => $q->from('product_units as units')->whereColumn('units.product_id', 'products.id'))
            ->orderBy('products.name')->orderBy('products.id')->select(['products.id', 'products.name', 'products.sku', 'products.legacy_sku']);
        if (($term = $this->searchTerm($request)) !== '') {
            $like = $this->like($term);
            $products->where(fn ($q) => $q->whereRaw('LOWER(products.name) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(products.sku, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(products.legacy_sku, \'\')) LIKE ?', [$like]));
        }
        // Hotels never see prices while ordering: staff price each order before invoicing.
        $map = function (Collection $page) {
            $units = DB::table('product_units as units')
                ->whereIn('units.product_id', $page->pluck('id'))->orderBy('units.id')
                ->get(['units.product_id', 'units.unit'])
                ->groupBy('product_id');

            return $page->map(fn ($product) => [
                'id' => (int) $product->id, 'name' => $product->name, 'sku' => $product->sku ?? '',
                'legacySku' => ($product->legacy_sku ?? '') === '' ? null : $product->legacy_sku,
                'units' => $units->get($product->id, collect())->map(fn ($unit) => ['unit' => $unit->unit])->values()->all(),
            ])->all();
        };
        $hotelPayload = ['hotel' => ['id' => $hotelId, 'name' => $hotel->name]];
        if (($page = $this->pageParams($request)) !== null) {
            $result = $this->page($products, $page, $map);

            return $this->json($hotelPayload + ['products' => $result['items']] + $result);
        }

        return $this->json($hotelPayload + ['products' => $map($products->get())]);
    }

    public function index(Request $request): JsonResponse
    {
        $hotelId = $this->hotelId($request);

        $page = $this->pageParams($request);
        $status = $request->query('status', 'all');

        return $this->json(DB::transaction(function () use ($hotelId, $page, $status) {
            $query = $this->query($hotelId)->orderByDesc('id');
            $this->whereOrderState($query, $status);
            $map = function (Collection $orders) {
                $items = DB::table('order_items')->whereIn('order_id', $orders->pluck('id'))->orderBy('position')
                    ->get(['order_id', 'position', 'product_id', 'product_name', 'product_sku', 'unit', 'quantity', 'unit_price', 'line_total', 'packed_at'])
                    ->groupBy('order_id');

                return $orders->map(fn ($order) => $this->payload($order, $items->get($order->id, collect())))->all();
            };

            return $page ? $this->page($query, $page, $map) : $map($query->get());
        }));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->json($this->find($this->hotelId($request), $id));
    }

    public function store(Request $request, OrderDeskController $writer): JsonResponse
    {
        $hotelId = $this->hotelId($request);
        $orderId = $writer->createHotelOrder($request);

        return $this->json($this->find($hotelId, $orderId), 201);
    }

    /** The hotel edits its order (any time until refunded or cancelled); it goes back to pending. */
    public function update(Request $request, string $id, OrderDeskController $writer): JsonResponse
    {
        $hotelId = $this->hotelId($request);
        abort_unless(preg_match('/^\d{1,15}$/D', $id) && (int) $id > 0, 422, __(':label must be a positive integer.', ['label' => __('ID')]));
        $orderId = $writer->updateHotelOrder($request, (int) $id);

        return $this->json($this->find($hotelId, $orderId));
    }

    private function query(int $hotelId): Builder
    {
        return DB::table('orders')->where('customer_id', $hotelId)
            ->select(['id', 'customer_id', 'customer_name', 'customer_phone', 'customer_code', 'customer_address', 'status', 'source', 'portal_notes', 'total', 'invoice_number', 'issued_at', 'created_at', 'updated_at', 'voided_at', 'revision', 'share_token', 'shipped_at'])
            ->selectSub(OrderDeskController::paidCentsQuery(), 'paid_cents')
            ->selectSub(OrderDeskController::revisedAtQuery(), 'revised_at');
    }

    private function find(int $hotelId, string|int $id): array
    {
        return DB::transaction(function () use ($hotelId, $id) {
            $order = $this->query($hotelId)->where('id', $id)->first();
            abort_unless($order, 404, 'Order not found.');
            $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('position')
                ->get(['position', 'product_id', 'product_name', 'product_sku', 'unit', 'quantity', 'unit_price', 'line_total', 'packed_at']);
            $payload = $this->payload($order, $items);
            // Payments for the printed invoice (date, amount, reference only; receipts stay staff-only).
            $payload['payments'] = OrderFlow::billed($order->status) ? DB::table('invoice_payments')->where('order_id', $order->id)->whereNull('voided_at')->orderBy('paid_on')->orderBy('id')
                ->get(['amount', 'paid_on', 'reference'])->map(fn ($p) => ['amount' => Money::out($p->amount), 'paidOn' => $p->paid_on, 'reference' => $p->reference])->all() : [];

            return $payload;
        });
    }

    private function isoDate(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function payload(object $order, Collection $items): array
    {
        // Prices show once the invoice is sent; a pending order (new, or edited and waiting for prices) shows none.
        $priced = $order->status !== 'pending';

        return [
            'id' => (int) $order->id,
            'customerId' => (int) $order->customer_id,
            'customerName' => $order->customer_name,
            'customerPhone' => $order->customer_phone ?? null,
            'customerCode' => OrderDeskController::customerCode($order),
            'customerAddress' => $order->customer_address ?? null,
            'status' => $order->status,
            'source' => $order->source,
            'notes' => $order->portal_notes,
            'total' => $priced ? Money::out($order->total) : null,
            'invoiceNumber' => $order->invoice_number,
            'issuedAt' => $this->isoDate($order->issued_at),
            'createdAt' => $this->isoDate($order->created_at),
            'updatedAt' => $this->isoDate($order->updated_at),
            'voidedAt' => $this->isoDate($order->voided_at ?? null),
            'shippedAt' => $this->isoDate($order->shipped_at ?? null),
            'revision' => (int) $order->revision,
            'shareToken' => $order->share_token,
            'editable' => in_array($order->status, OrderFlow::EDITABLE, true),
        ] + OrderDeskController::paymentFields($order) + [
            'items' => $items->map(fn ($line) => [
                'position' => (int) $line->position,
                'productId' => (int) $line->product_id,
                'productName' => $line->product_name,
                'productSku' => $line->product_sku ?? null,
                'unit' => $line->unit,
                'quantity' => $line->quantity / 1000,
                'unitPrice' => $priced && $line->unit_price !== null ? Money::out($line->unit_price) : null,
                'lineTotal' => $priced && $line->line_total !== null ? Money::out($line->line_total) : null,
                'packed' => $line->packed_at !== null,
            ])->all(),
        ];
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store']);
    }
}
