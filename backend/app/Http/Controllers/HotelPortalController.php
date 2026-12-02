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
        // "Sering dipesan": the 24 products this hotel ordered most in the last 180 days.
        $frequent = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.customer_id', $hotelId)->where('orders.status', '!=', 'cancelled')
            ->where('orders.created_at', '>=', now('UTC')->subDays(180)->toDateTimeString())
            ->groupBy('order_items.product_id')->orderByRaw('COUNT(*) DESC')->orderBy('order_items.product_id')->limit(24)
            ->pluck('order_items.product_id')->map(fn ($id) => (int) $id)->all();
        if (in_array($request->query('frequent'), ['1', 'true'], true)) {
            $products->whereIn('products.id', $frequent);
        }
        // Hotels never see prices while ordering: staff price each order before invoicing.
        $map = function (Collection $page) use ($frequent) {
            $units = DB::table('product_units as units')
                ->whereIn('units.product_id', $page->pluck('id'))->orderBy('units.id')
                ->get(['units.product_id', 'units.unit'])
                ->groupBy('product_id');

            return $page->map(fn ($product) => [
                'id' => (int) $product->id, 'name' => $product->name, 'sku' => $product->sku ?? '',
                'legacySku' => ($product->legacy_sku ?? '') === '' ? null : $product->legacy_sku,
                'units' => $units->get($product->id, collect())->map(fn ($unit) => ['unit' => $unit->unit])->values()->all(),
                'frequent' => in_array((int) $product->id, $frequent, true),
            ])->all();
        };
        $hotelPayload = ['hotel' => ['id' => $hotelId, 'name' => $hotel->name], 'frequentCount' => count($frequent)];
        if (($page = $this->pageParams($request)) !== null) {
            $result = $this->page($products, $page, $map);

            return $this->json($hotelPayload + ['products' => $result['items']] + $result);
        }

        return $this->json($hotelPayload + ['products' => $map($products->get())]);
    }

    /** Order groups the hotel sees (Menunggu, Diproses, Dikirim, Selesai, Dibatalkan) and the statuses in each. */
    public const GROUPS = [
        'pending' => ['pending'],
        'processing' => ['invoiced', 'packed'],
        'shipped' => ['shipped', 'partial_paid'],
        'completed' => ['completed', 'refunded'],
        'cancelled' => ['cancelled'],
    ];

    /** Statuses whose invoice the hotel can open (Tagihan Saya). */
    private const INVOICE_STATUSES = [...OrderFlow::BILLED, 'refunded'];

    public function index(Request $request): JsonResponse
    {
        $hotelId = $this->hotelId($request);

        $page = $this->pageParams($request);
        $status = $request->query('status', 'all');
        $group = $request->query('group', 'all');
        abort_unless(is_string($group) && ($group === 'all' || isset(self::GROUPS[$group])), 422, __('Unknown status filter.'));

        return $this->json(DB::transaction(function () use ($hotelId, $page, $status, $group) {
            $query = $this->query($hotelId)->orderByDesc('id');
            $this->whereOrderState($query, $status);
            if ($group !== 'all') {
                $query->whereIn('orders.status', self::GROUPS[$group]);
            }
            $map = function (Collection $orders) {
                $items = DB::table('order_items')->whereIn('order_id', $orders->pluck('id'))->orderBy('position')
                    ->get(['order_id', 'position', 'product_id', 'product_name', 'product_sku', 'unit', 'quantity', 'packed_at'])
                    ->groupBy('order_id');

                return $orders->map(fn ($order) => $this->payload($order, $items->get($order->id, collect())))->all();
            };
            $result = $page ? $this->page($query, $page, $map) : $map($query->get());
            if ($page) {
                $result['counts'] = $this->groupCounts($hotelId);
            }

            return $result;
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

    /** The hotel edits its order while it is in OrderFlow::HOTEL_EDITABLE; it goes back to pending. */
    public function update(Request $request, string $id, OrderDeskController $writer): JsonResponse
    {
        $hotelId = $this->hotelId($request);
        abort_unless(preg_match('/^\d{1,15}$/D', $id) && (int) $id > 0, 422, __(':label must be a positive integer.', ['label' => __('ID')]));
        $orderId = $writer->updateHotelOrder($request, (int) $id);

        return $this->json($this->find($hotelId, $orderId));
    }

    /** "Akun" page: order and invoice counts and the amount still owed, in one call. */
    public function summary(Request $request): JsonResponse
    {
        $hotelId = $this->hotelId($request);
        $paid = self::PAID_SQL;
        $billed = OrderFlow::billedSql();
        $row = DB::table('orders')->where('customer_id', $hotelId)->selectRaw(implode(', ', [
            "SUM(CASE WHEN $billed AND $paid = 0 AND $paid < orders.total THEN 1 ELSE 0 END) as unpaid",
            "SUM(CASE WHEN $billed AND $paid > 0 AND $paid < orders.total THEN 1 ELSE 0 END) as partial",
            "SUM(CASE WHEN $billed AND $paid >= orders.total THEN 1 ELSE 0 END) as paid",
            "SUM(CASE WHEN $billed AND orders.total > $paid THEN orders.total - $paid ELSE 0 END) as outstanding",
            'MIN(orders.created_at) as since',
        ]))->first();
        $n = fn ($v) => (int) ($v ?? 0);
        $hotel = DB::table('customers')->where('id', $hotelId)->first(['id', 'name', 'address', 'code']);

        return $this->json([
            'hotel' => ['id' => $hotelId, 'name' => $hotel?->name, 'address' => ($hotel->address ?? '') === '' ? null : $hotel->address, 'code' => $hotel->code ?? null],
            'orders' => $this->groupCounts($hotelId),
            'invoices' => ['unpaid' => $n($row->unpaid), 'partial' => $n($row->partial), 'paid' => $n($row->paid)],
            'outstanding' => Money::out($n($row->outstanding)),
            'outstandingCount' => $n($row->unpaid) + $n($row->partial),
            'since' => $this->isoDate($row->since),
        ]);
    }

    /** "Tagihan Saya": the hotel's invoices (no line items), newest first. */
    public function invoices(Request $request): JsonResponse
    {
        $hotelId = $this->hotelId($request);
        $page = $this->pageParams($request);
        $state = $request->query('state', 'all');

        return $this->json(DB::transaction(function () use ($hotelId, $page, $state) {
            $query = $this->query($hotelId)->whereNotNull('orders.invoice_number')->whereIn('orders.status', self::INVOICE_STATUSES)
                ->orderByDesc('orders.issued_at')->orderByDesc('orders.id');
            $this->whereOrderState($query, $state);
            $map = fn (Collection $orders) => $orders->map(fn ($order) => $this->invoicePayload($order))->all();
            $result = $page ? $this->page($query, $page, $map) : $map($query->get());
            if ($page) {
                $result['counts'] = $this->invoiceCounts($hotelId);
            }

            return $result;
        }));
    }

    /** One invoice with its priced lines and the payments received. */
    public function invoice(Request $request, string $id): JsonResponse
    {
        $hotelId = $this->hotelId($request);

        return $this->json(DB::transaction(function () use ($hotelId, $id) {
            $order = $this->query($hotelId)->where('orders.id', $id)->whereNotNull('orders.invoice_number')
                ->whereIn('orders.status', self::INVOICE_STATUSES)->first();
            abort_unless($order, 404, __('Order not found.'));
            $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('position')
                ->get(['position', 'product_id', 'product_name', 'product_sku', 'unit', 'quantity', 'unit_price', 'line_total']);
            $payments = DB::table('invoice_payments')->where('order_id', $order->id)->whereNull('voided_at')->orderBy('paid_on')->orderBy('id')
                ->get(['amount', 'paid_on', 'reference']);

            return $this->invoicePayload($order) + [
                'customerCode' => OrderDeskController::customerCode($order),
                'customerAddress' => $order->customer_address ?? null,
                'customerPhone' => $order->customer_phone ?? null,
                'notes' => $order->portal_notes,
                'createdAt' => $this->isoDate($order->created_at),
                'voidedAt' => null,
                'items' => $items->map(fn ($line) => [
                    'position' => (int) $line->position,
                    'productId' => (int) $line->product_id,
                    'productName' => $line->product_name,
                    'productSku' => $line->product_sku ?? null,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity / 1000,
                    'unitPrice' => $line->unit_price === null ? null : Money::out($line->unit_price),
                    'lineTotal' => $line->line_total === null ? null : Money::out($line->line_total),
                ])->all(),
                'payments' => $payments->map(fn ($p) => ['amount' => Money::out($p->amount), 'paidOn' => $p->paid_on, 'reference' => $p->reference])->all(),
            ];
        }));
    }

    private function groupCounts(int $hotelId): array
    {
        $rows = DB::table('orders')->where('customer_id', $hotelId)->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');
        $counts = ['all' => (int) $rows->sum()];
        foreach (self::GROUPS as $group => $statuses) {
            $counts[$group] = (int) collect($statuses)->sum(fn ($s) => (int) ($rows[$s] ?? 0));
        }

        return $counts;
    }

    private function invoiceCounts(int $hotelId): array
    {
        $paid = self::PAID_SQL;
        $billed = OrderFlow::billedSql();
        $row = DB::table('orders')->where('customer_id', $hotelId)->whereNotNull('invoice_number')->selectRaw(implode(', ', [
            "SUM(CASE WHEN orders.status IN ('".implode("','", self::INVOICE_STATUSES)."') THEN 1 ELSE 0 END) as all_count",
            "SUM(CASE WHEN $billed AND $paid = 0 AND $paid < orders.total THEN 1 ELSE 0 END) as due",
            "SUM(CASE WHEN $billed AND $paid > 0 AND $paid < orders.total THEN 1 ELSE 0 END) as partial",
            "SUM(CASE WHEN $billed AND $paid >= orders.total THEN 1 ELSE 0 END) as paid",
        ]))->first();

        return ['all' => (int) ($row->all_count ?? 0), 'due' => (int) ($row->due ?? 0), 'partial' => (int) ($row->partial ?? 0), 'paid' => (int) ($row->paid ?? 0)];
    }

    private function query(int $hotelId): Builder
    {
        return DB::table('orders')->where('customer_id', $hotelId)
            ->select(['id', 'customer_id', 'customer_name', 'customer_phone', 'customer_code', 'customer_address', 'status', 'source', 'portal_notes', 'total', 'invoice_number', 'issued_at', 'created_at', 'updated_at', 'voided_at', 'revision', 'shipped_at', 'delivery_date'])
            ->selectSub(OrderDeskController::paidCentsQuery(), 'paid_cents')
            ->selectSub(OrderDeskController::revisedAtQuery(), 'revised_at');
    }

    private function find(int $hotelId, string|int $id): array
    {
        return DB::transaction(function () use ($hotelId, $id) {
            $order = $this->query($hotelId)->where('id', $id)->first();
            abort_unless($order, 404, 'Order not found.');
            $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('position')
                ->get(['position', 'product_id', 'product_name', 'product_sku', 'unit', 'quantity', 'packed_at']);
            $events = DB::table('order_events')->where('order_id', $order->id)->orderBy('id')->get(['action', 'happened_at', 'details']);

            return $this->payload($order, $items) + [
                'customerAddress' => $order->customer_address ?? null,
                'timeline' => $this->timeline($order, $items, $events),
            ];
        });
    }

    /** Timeline steps for the hotel: created, confirmed (invoice sent), packing, shipped, completed. */
    private function timeline(object $order, Collection $items, Collection $events): array
    {
        $last = fn (array $actions) => $events->filter(fn ($e) => in_array($e->action, $actions, true))->last()?->happened_at;
        $firstPacked = $items->pluck('packed_at')->filter()->min();
        $invoicedAt = $order->issued_at === null ? null : ($last(['invoiced']) ?? $order->issued_at);

        return [
            ['key' => 'created', 'at' => $this->isoDate($order->created_at)],
            ['key' => 'invoiced', 'at' => $order->status === 'pending' || $order->status === 'cancelled' ? null : $this->isoDate($invoicedAt)],
            ['key' => 'packing', 'at' => $this->isoDate($firstPacked)],
            ['key' => 'shipped', 'at' => $this->isoDate($order->shipped_at ?? null)],
            ['key' => 'completed', 'at' => in_array($order->status, ['completed', 'refunded'], true) ? $this->isoDate($last(['completed', 'refunded']) ?? $order->updated_at) : null],
        ];
    }

    private function isoDate(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    /** Hotel order payload: never any amounts (prices live on the invoice screens only). */
    private function payload(object $order, Collection $items): array
    {
        $payment = OrderDeskController::paymentFields($order)['paymentStatus'];

        return [
            'id' => (int) $order->id,
            'customerId' => (int) $order->customer_id,
            'customerName' => $order->customer_name,
            'status' => $order->status,
            'group' => collect(self::GROUPS)->search(fn ($statuses) => in_array($order->status, $statuses, true)) ?: 'pending',
            'source' => $order->source,
            'notes' => $order->portal_notes,
            'invoiceNumber' => $order->status === 'cancelled' ? null : $order->invoice_number,
            'paymentStatus' => in_array($order->status, self::INVOICE_STATUSES, true) && $order->invoice_number !== null ? ($order->status === 'refunded' ? 'refunded' : $payment) : null,
            'issuedAt' => $this->isoDate($order->issued_at),
            'createdAt' => $this->isoDate($order->created_at),
            'updatedAt' => $this->isoDate($order->updated_at),
            'shippedAt' => $this->isoDate($order->shipped_at ?? null),
            'deliveryDate' => $order->delivery_date ?? null,
            'revision' => (int) $order->revision,
            'editable' => in_array($order->status, OrderFlow::HOTEL_EDITABLE, true),
            'packedCount' => $items->whereNotNull('packed_at')->count(),
            'items' => $items->map(fn ($line) => [
                'position' => (int) $line->position,
                'productId' => (int) $line->product_id,
                'productName' => $line->product_name,
                'productSku' => $line->product_sku ?? null,
                'unit' => $line->unit,
                'quantity' => $line->quantity / 1000,
                'packed' => $line->packed_at !== null,
            ])->all(),
        ];
    }

    /** Invoice summary for the hotel: number, dates, amounts and payment state. */
    private function invoicePayload(object $order): array
    {
        $fields = OrderDeskController::paymentFields($order);
        $refunded = $order->status === 'refunded';

        return [
            'id' => (int) $order->id,
            'invoiceNumber' => $order->invoice_number,
            'status' => $order->status,
            'customerName' => $order->customer_name,
            'issuedAt' => $this->isoDate($order->issued_at),
            'revisedAt' => $fields['revisedAt'],
            'total' => Money::out($order->total),
            'paidTotal' => $fields['paidTotal'],
            'balance' => $refunded ? Money::out(0) : $fields['balance'],
            'overpaid' => $refunded ? Money::out(0) : $fields['overpaid'],
            'paymentStatus' => $refunded ? 'refunded' : $fields['paymentStatus'],
        ];
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store']);
    }
}
