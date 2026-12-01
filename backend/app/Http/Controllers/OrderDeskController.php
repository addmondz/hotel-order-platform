<?php

namespace App\Http\Controllers;

use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\ProductCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderDeskController extends Controller
{
    private function input(Request $request): array
    {
        $body = $request->getContent();
        abort_unless($request->isJson() && str_starts_with(ltrim($body), '{'), 400, 'A JSON object is required.');
        try {
            json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(400, 'Invalid JSON.');
        }

        return $request->json()->all();
    }

    private function field(mixed $value, string $label, int $max, bool $required = false): string
    {
        if ($value === null && ! $required) {
            return '';
        }
        abort_unless(is_string($value), 400, __(':label must be text.', ['label' => __($label)]));
        $value = trim($value);
        abort_if(($required && $value === '') || mb_strlen($value) > $max, 400, $required
            ? __(':label must be between 1 and :max characters.', ['label' => __($label), 'max' => $max])
            : __(':label must be at most :max characters.', ['label' => __($label), 'max' => $max]));

        return $value;
    }

    /** Body fields answer 400 like the other body checks; URL ids and query parameters answer 422. */
    private function positiveId(mixed $value, string $label = 'ID', int $status = 400): int
    {
        abort_unless((is_int($value) || is_string($value)) && preg_match('/^\d{1,15}$/D', (string) $value) && (int) $value > 0, $status, __(':label must be a positive integer.', ['label' => __($label)]));

        return (int) $value;
    }

    private function scaled(mixed $value, int $places, int $maximum, string $label, bool $positive = false): int
    {
        abort_unless((is_int($value) || is_float($value) || is_string($value)) && preg_match('/^\d{1,8}(?:\.\d{1,'.$places.'})?$/D', (string) $value), 400, __(':label must have up to :places decimal places.', ['label' => __($label), 'places' => $places]));
        $parts = explode('.', (string) $value, 2);
        $result = (int) $parts[0] * (10 ** $places) + (int) str_pad($parts[1] ?? '', $places, '0');
        abort_if($result > $maximum || ($positive && $result === 0), 400, __(':label is out of range.', ['label' => __($label)]));

        return $result;
    }

    private function cents(mixed $value, ?int $keep = null): int
    {
        return Money::parse($value, 'Price', keep: $keep);
    }

    private function customer(int $id): object
    {
        return DB::table('customers')->find($id) ?? abort(404, 'Customer not found.');
    }

    private function customerData(array $input): array
    {
        return [
            'name' => $this->field($input['name'] ?? null, 'Customer name', 150, true),
            'phone' => $this->field($input['phone'] ?? null, 'Phone', 50),
            'notes' => $this->field($input['notes'] ?? null, 'Notes', 2000),
            'code' => mb_strtoupper($this->field($input['code'] ?? null, 'Customer code', 16)),
            'address' => $this->field($input['address'] ?? null, 'Address', 500),
        ];
    }

    /**
     * Save a customer. An empty code becomes PLG-0013 (id padded to 4), the
     * fallback printed on invoices; codes are unique regardless of case.
     */
    private function saveCustomer(array $data, ?int $id = null): int
    {
        try {
            return DB::transaction(function () use ($data, $id) {
                if ($data['code'] !== '') {
                    abort_if(DB::table('customers')->whereRaw('UPPER(code) = ?', [$data['code']])->where('id', '!=', $id ?? 0)->exists(), 409, __('This customer code is already in use.'));
                } else {
                    $data['code'] = null;
                }
                if ($id === null) {
                    $id = DB::table('customers')->insertGetId($data);
                } else {
                    DB::table('customers')->where('id', $id)->update($data);
                }
                if ($data['code'] === null) {
                    DB::table('customers')->where('id', $id)->update(['code' => sprintf('PLG-%04d', $id)]);
                }

                return $id;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, __('This customer code is already in use.'));
        }
    }

    public function listCustomers(Request $request)
    {
        $query = DB::table('customers')->orderBy('name')->orderBy('id');
        if (($term = $this->searchTerm($request)) !== '') {
            $like = $this->like($term);
            $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(phone) LIKE ?', [$like])->orWhereRaw('LOWER(notes) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(code, \'\')) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(address, \'\')) LIKE ?', [$like]));
        }
        $page = $this->pageParams($request);

        return response()->json($page ? $this->page($query, $page, fn ($rows) => $rows->all(), ['all' => DB::table('customers')->count()]) : $query->get());
    }

    public function createCustomer(Request $request)
    {
        $id = $this->saveCustomer($this->customerData($this->input($request)));

        return response()->json($this->customer($id), 201);
    }

    public function updateCustomer(Request $request, string $id)
    {
        $id = $this->positiveId($id, status: 422);
        $this->customer($id);
        $this->saveCustomer($this->customerData($this->input($request)), $id);

        return response()->json($this->customer($id));
    }

    private function productPayload(object $record, iterable $units): array
    {
        $rows = [];
        foreach ($units as $unit) {
            $rows[] = ['unit' => $unit->unit, 'price' => Money::out($unit->price), 'stock' => $unit->stock === null ? null : $unit->stock / 1000];
        }

        return [
            'id' => (int) $record->id, 'name' => $record->name,
            'sku' => $record->sku ?? '', 'legacySku' => ($record->legacy_sku ?? '') === '' ? null : $record->legacy_sku,
            'active' => (bool) $record->active, 'units' => $rows,
        ];
    }

    public function listProducts(Request $request)
    {
        $query = DB::table('products')->orderBy('name')->orderBy('id');
        if (($term = $this->searchTerm($request)) !== '') {
            $like = $this->like($term);
            $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(sku, \'\')) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(legacy_sku, \'\')) LIKE ?', [$like]));
        }
        $active = $request->query('active');
        abort_unless($active === null || $active === 'true' || $active === 'false' || $active === 'all', 422, __('active must be true, false or all.'));
        $counts = null;
        if (($page = $this->pageParams($request)) !== null) {
            $counted = clone $query;
            $counts = [
                'all' => (clone $counted)->count(),
                'active' => (clone $counted)->where('active', true)->count(),
                'inactive' => (clone $counted)->where('active', false)->count(),
            ];
        }
        if ($active === 'true' || $active === 'false') {
            $query->where('active', $active === 'true');
        }
        $map = function ($products) {
            $units = DB::table('product_units')->whereIn('product_id', $products->pluck('id'))->orderBy('id')->get()->groupBy('product_id');

            return $products->map(fn ($product) => $this->productPayload($product, $units->get($product->id, [])))->all();
        };

        return response()->json($page ? $this->page($query, $page, $map, ['counts' => $counts]) : $map($query->get()));
    }

    public function createProduct(Request $request)
    {
        return response()->json($this->writeProduct($this->input($request)), 201);
    }

    public function updateProduct(Request $request, string $id)
    {
        return response()->json($this->writeProduct($this->input($request), $this->positiveId($id, status: 422)));
    }

    private function writeProduct(array $input, ?int $id = null): array
    {
        $units = $input['units'] ?? [];
        abort_unless(is_array($units) && array_is_list($units) && count($units) >= 1 && count($units) <= 20, 400, 'A product needs 1–20 selling units.');
        abort_if(array_key_exists('active', $input) && ! is_bool($input['active']), 400, 'Active must be true or false.');
        $newProduct = [
            'name' => $this->field($input['name'] ?? null, 'Product name', 150, true),
            'sku' => $this->field($input['sku'] ?? null, 'SKU', 64),
            'active' => $input['active'] ?? true,
        ];
        if ($newProduct['sku'] === '') {
            // An empty code gets the next free one for the name's first letter (B0065).
            $newProduct['sku'] = ProductCode::next($newProduct['name']);
        }
        $newUnits = [];
        $current = $id === null ? collect() : DB::table('product_units')->where('product_id', $id)->pluck('price', 'unit');
        foreach ($units as $unit) {
            abort_unless(is_array($unit), 400, 'Invalid product unit.');
            $key = mb_strtolower($this->field($unit['unit'] ?? null, 'Unit', 32, true));
            abort_if(array_key_exists($key, $newUnits), 400, 'Selling units must be unique.');
            $stock = $unit['stock'] ?? null;
            $newUnits[$key] = [
                'unit' => $key,
                'price' => $this->cents($unit['price'] ?? null, isset($current[$key]) ? (int) $current[$key] : null),
                'stock' => $stock === null || $stock === '' ? null : $this->scaled($stock, 3, 10_000_000, 'Stock'),
            ];
        }

        try {
            return DB::transaction(function () use ($id, $newProduct, $newUnits) {
                if ($id !== null) {
                    abort_unless(DB::table('products')->where('id', $id)->lockForUpdate()->first(), 404, 'Product not found.');
                }

                if ($newProduct['sku'] !== null) {
                    abort_if(DB::table('products')->whereRaw('LOWER(sku) = ?', [mb_strtolower($newProduct['sku'])])->where('id', '!=', $id ?? 0)->exists(), 409, 'This SKU is already in use.');
                }
                if ($id === null) {
                    $id = DB::table('products')->insertGetId($newProduct);
                } else {
                    DB::table('products')->where('id', $id)->update($newProduct);
                }
                $oldUnits = DB::table('product_units')->where('product_id', $id)->get();
                foreach ($oldUnits as $oldUnit) {
                    if (array_key_exists($oldUnit->unit, $newUnits)) {
                        continue;
                    }
                    abort_if(DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                        ->where('orders.status', 'open')->where('order_items.product_id', $id)
                        ->where('order_items.unit', $oldUnit->unit)->exists(), 409,
                        __('This unit is used on an open order. Close or edit that order before removing the unit.'));
                    DB::table('product_units')->where('id', $oldUnit->id)->delete();
                }
                foreach ($newUnits as $record) {
                    DB::table('product_units')->updateOrInsert(
                        ['product_id' => $id, 'unit' => $record['unit']], ['price' => $record['price'], 'stock' => $record['stock']]
                    );
                }

                return $this->productPayload(DB::table('products')->find($id), DB::table('product_units')->where('product_id', $id)->orderBy('id')->get());
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This SKU or selling unit is already in use.');
        }
    }

    public function listPrices(Request $request)
    {
        $customer = $this->positiveId($request->query('customerId'), 'Customer ID', 422);
        $this->customer($customer);
        $query = DB::table('customer_prices as prices')->join('product_units as units', 'units.id', '=', 'prices.product_unit_id')
            ->join('products', 'products.id', '=', 'units.product_id')
            ->where('prices.customer_id', $customer)
            ->orderBy('products.name')->orderBy('units.product_id')->orderBy('units.unit')
            ->select(['prices.customer_id', 'units.product_id', 'products.name as product_name', 'units.unit', 'units.price as base_price', 'prices.price']);
        $map = fn ($rows) => $rows->map(fn ($r) => [
            'customerId' => (int) $r->customer_id, 'productId' => (int) $r->product_id, 'productName' => $r->product_name,
            'unit' => $r->unit, 'price' => Money::out($r->price), 'basePrice' => Money::out($r->base_price),
        ])->all();
        $page = $this->pageParams($request);

        return response()->json($page ? $this->page($query, $page, $map) : $map($query->get()));
    }

    private function priceKey(array $input): array
    {
        return [
            $this->positiveId($input['customerId'] ?? null, 'Customer ID'),
            $this->positiveId($input['productId'] ?? null, 'Product ID'),
            mb_strtolower($this->field($input['unit'] ?? null, 'Unit', 32, true)),
        ];
    }

    public function savePrice(Request $request)
    {
        $input = $this->input($request);
        [$customer, $product, $unit] = $this->priceKey($input);
        $existing = DB::table('customer_prices as prices')->join('product_units as units', 'units.id', '=', 'prices.product_unit_id')
            ->where('prices.customer_id', $customer)->where('units.product_id', $product)->where('units.unit', $unit)->value('prices.price');
        $price = $this->cents($input['price'] ?? null, $existing === null ? null : (int) $existing);
        DB::transaction(function () use ($customer, $product, $unit, $price) {
            abort_unless(DB::table('products')->where('id', $product)->lockForUpdate()->first(), 404, 'Product not found.');
            $this->customer($customer);
            $productUnit = DB::table('product_units')->where('product_id', $product)->where('unit', $unit)->first();
            abort_unless($productUnit, 404, 'Product unit not found.');
            DB::table('customer_prices')->updateOrInsert(
                ['customer_id' => $customer, 'product_unit_id' => $productUnit->id], ['price' => $price]
            );
        }, 3);

        return response()->json(['customerId' => $customer, 'productId' => $product, 'unit' => $unit, 'price' => Money::out($price)]);
    }

    public function deletePrice(Request $request)
    {
        [$customer, $product, $unit] = $this->priceKey($request->getContent() === '' ? $request->query() : $this->input($request));
        DB::transaction(function () use ($customer, $product, $unit) {
            if (! DB::table('products')->where('id', $product)->lockForUpdate()->first()) {
                return;
            }
            $productUnit = DB::table('product_units')->where('product_id', $product)->where('unit', $unit)->first();
            if ($productUnit) {
                DB::table('customer_prices')->where('customer_id', $customer)->where('product_unit_id', $productUnit->id)->delete();
            }
        }, 3);

        return response()->json(['ok' => true]);
    }

    private function ordersQuery()
    {
        return DB::table('orders')
            ->join('users as creator', 'creator.id', '=', 'orders.created_by')
            ->join('users as editor', 'editor.id', '=', 'orders.updated_by')
            ->leftJoin('users as issuer', 'issuer.id', '=', 'orders.issued_by')
            ->leftJoin('users as voider', 'voider.id', '=', 'orders.voided_by')
            ->select(['orders.*', 'creator.username as created_username', 'editor.username as updated_username', 'issuer.username as issued_username', 'voider.username as voided_username'])
            ->selectSub(self::paidCentsQuery(), 'paid_cents')
            ->selectSub(self::revisedAtQuery(), 'revised_at');
    }

    /** Time of the latest edit of the outer `orders` row. */
    public static function revisedAtQuery()
    {
        return DB::table('order_events')->selectRaw('MAX(happened_at)')->whereColumn('order_events.order_id', 'orders.id')->where('order_events.action', 'edited');
    }

    /** Sum of recorded invoice payments (in cents) for the outer `orders` row. */
    public static function paidCentsQuery()
    {
        return DB::table('invoice_payments')->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('invoice_payments.order_id', 'orders.id')->whereNull('invoice_payments.voided_at');
    }

    /** Payment fields shared by staff and portal order payloads. */
    public static function paymentFields(object $record): array
    {
        $paid = (int) ($record->paid_cents ?? 0);
        $invoiced = $record->status === 'invoiced';

        return [
            'paidTotal' => Money::out($paid),
            'balance' => $invoiced ? Money::out(max(0, (int) $record->total - $paid)) : null,
            'overpaid' => $invoiced ? Money::out(max(0, $paid - (int) $record->total)) : null,
            // Set when the invoice was edited after it was issued ("Revised on ..." on the invoice).
            'revisedAt' => $invoiced && ! empty($record->revised_at) && $record->issued_at !== null && $record->revised_at >= $record->issued_at
                ? CarbonImmutable::parse($record->revised_at, 'UTC')->toISOString() : null,
            'paymentStatus' => $invoiced ? ((int) $record->total - $paid <= 0 ? 'paid' : ($paid > 0 ? 'partially_paid' : 'unpaid')) : null,
        ];
    }

    private function isoDate(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function orderPayload(object $record, bool $includeItems): array
    {
        $result = [
            'id' => (int) $record->id,
            'customerId' => (int) $record->customer_id,
            'customerName' => $record->customer_name,
            'customerPhone' => $record->customer_phone,
            'customerCode' => self::customerCode($record),
            'customerAddress' => $record->customer_address ?? null,
            'status' => $record->status,
            'source' => $record->source,
            'notes' => $record->notes,
            'total' => Money::out($record->total),
            'invoiceNumber' => $record->invoice_number,
            'issuedAt' => $this->isoDate($record->issued_at),
            'createdAt' => $this->isoDate($record->created_at),
            'updatedAt' => $this->isoDate($record->updated_at),
            'revision' => (int) $record->revision,
            'createdBy' => $record->created_username,
            'updatedBy' => $record->updated_username,
            'issuedBy' => $record->issued_username,
            'voidedAt' => $this->isoDate($record->voided_at ?? null),
            'voidedBy' => $record->voided_username ?? null,
            'voidReason' => $record->void_reason ?? null,
        ] + self::paymentFields($record);
        if ($includeItems) {
            $result['items'] = DB::table('order_items')->where('order_id', $record->id)->orderBy('position')->get()->map(fn ($line) => [
                'productId' => (int) $line->product_id,
                'productName' => $line->product_name,
                'productSku' => $line->product_sku ?? null,
                'unit' => $line->unit,
                'quantity' => $line->quantity / 1000,
                'unitPrice' => Money::out($line->unit_price),
                'lineTotal' => Money::out($line->line_total),
            ])->all();
        }

        return $result;
    }

    /** Customer code snapshot on the order, or the PLG-0013 fallback. */
    public static function customerCode(object $record): string
    {
        return ($record->customer_code ?? '') !== '' ? $record->customer_code : sprintf('PLG-%04d', $record->customer_id);
    }

    private function order(int $id, bool $includeItems = true): array
    {
        $record = $this->ordersQuery()->where('orders.id', $id)->first() ?? abort(404, 'Order not found.');

        return $this->orderPayload($record, $includeItems);
    }

    public function listOrders(Request $request)
    {
        $query = $this->ordersQuery();
        $this->rejectListParams($request);
        $scope = $request->query('scope', 'orders');
        abort_unless(in_array($scope, ['orders', 'invoices'], true), 422, __('scope must be orders or invoices.'));
        $sort = $request->query('sort', 'newest');
        abort_unless(in_array($sort, ['newest', 'oldest'], true), 422, __('sort must be newest or oldest.'));
        $direction = $sort === 'oldest' ? 'asc' : 'desc';
        if ($request->query->has('customerId')) {
            $query->where('orders.customer_id', $this->positiveId($request->query('customerId'), 'Customer ID', 422));
        }
        if ($scope === 'invoices') {
            $query->where('orders.status', 'invoiced')->orderBy('orders.issued_at', $direction);
        }
        $query->orderBy('orders.id', $direction);
        $this->whereOrderState($query, $request->query('status', 'all'));
        if (($from = $this->utcBound($request->query('from'), false)) !== null) {
            $query->where('orders.created_at', '>=', $from);
        }
        if (($to = $this->utcBound($request->query('to'), true)) !== null) {
            $query->where('orders.created_at', '<', $to);
        }
        if (($term = $this->searchTerm($request)) !== '') {
            $like = $this->like($term);
            $id = $this->orderIdFromTerm($term);
            $query->where(function ($q) use ($like, $id) {
                $q->whereRaw('LOWER(orders.customer_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(orders.customer_phone) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(orders.invoice_number, \'\')) LIKE ?', [$like])
                    // Product codes printed on the order, including old codes kept on invoiced lines.
                    ->orWhereExists(fn ($items) => $items->selectRaw('1')->from('order_items')->whereColumn('order_items.order_id', 'orders.id')
                        ->whereRaw('LOWER(COALESCE(order_items.product_sku, \'\')) LIKE ?', [$like]));
                if ($id !== null) {
                    $q->orWhere('orders.id', $id);
                }
            });
        }
        $map = fn ($rows) => $rows->map(fn ($record) => $this->orderPayload($record, false))->all();
        $page = $this->pageParams($request);

        return response()->json($page ? $this->page($query, $page, $map) : $map($query->get()));
    }

    /** Server-side counts and totals for the tiles, chips and navigation badges. */
    public function orderSummary()
    {
        $paid = self::PAID_SQL;
        $due = "CASE WHEN orders.status = 'invoiced' AND orders.total > $paid THEN orders.total - $paid ELSE 0 END";
        $monthStart = now(BusinessTime::zone())->startOfMonth()->utc()->toDateTimeString();
        $monthEnd = now(BusinessTime::zone())->startOfMonth()->addMonth()->utc()->toDateTimeString();
        $row = DB::table('orders')->selectRaw(implode(', ', [
            'COUNT(*) as all_count',
            "SUM(CASE WHEN orders.status = 'open' THEN 1 ELSE 0 END) as open_count",
            "SUM(CASE WHEN orders.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count",
            "SUM(CASE WHEN orders.status = 'invoiced' THEN 1 ELSE 0 END) as invoice_count",
            "SUM(CASE WHEN orders.status = 'invoiced' AND $paid = 0 AND $paid < orders.total THEN 1 ELSE 0 END) as unpaid_count",
            "SUM(CASE WHEN orders.status = 'invoiced' AND $paid > 0 AND $paid < orders.total THEN 1 ELSE 0 END) as partial_count",
            "SUM(CASE WHEN orders.status = 'invoiced' AND $paid >= orders.total THEN 1 ELSE 0 END) as paid_count",
            "SUM($due) as due_total",
            "SUM(CASE WHEN orders.status <> 'cancelled' AND orders.created_at >= ? AND orders.created_at < ? THEN orders.total ELSE 0 END) as month_total",
        ]), [$monthStart, $monthEnd])->first();
        $n = fn ($v) => (int) ($v ?? 0);

        return response()->json([
            'orders' => [
                'counts' => ['all' => $n($row->all_count), 'open' => $n($row->open_count), 'partial' => $n($row->partial_count), 'invoiced' => $n($row->unpaid_count), 'paid' => $n($row->paid_count), 'cancelled' => $n($row->cancelled_count)],
                'open' => $n($row->open_count),
                'due' => Money::out($n($row->due_total)),
                'month' => Money::out($n($row->month_total)),
            ],
            'invoices' => [
                'counts' => ['all' => $n($row->invoice_count), 'due' => $n($row->unpaid_count), 'partial' => $n($row->partial_count), 'paid' => $n($row->paid_count)],
                'total' => $n($row->invoice_count),
                'unpaid' => $n($row->unpaid_count) + $n($row->partial_count),
                'due' => Money::out($n($row->due_total)),
            ],
        ]);
    }

    public function showOrder(string $id)
    {
        return response()->json($this->order($this->positiveId($id, status: 422)));
    }

    public function orderHistory(string $id)
    {
        $id = $this->positiveId($id, status: 422);
        $this->order($id, false);
        $events = DB::table('order_events')->join('users', 'users.id', '=', 'order_events.user_id')
            ->where('order_id', $id)->orderByDesc('order_events.id')->get(['username', 'action', 'happened_at', 'details']);

        return response()->json($events->map(fn ($log) => [
            'username' => $log->username, 'action' => $log->action, 'happenedAt' => $this->isoDate($log->happened_at),
            'changes' => $log->details === null ? null : $this->presentChanges(json_decode($log->details, true) ?: []),
        ]));
    }

    /** Optimistic locking. Order edits must send the revision they started from; status changes may. */
    private function expectRevision(array $input, object $order, bool $required = false): void
    {
        abort_if($required && ! isset($input['revision']), 400, __('Order version is required. Reload the order and try again.'));
        if (isset($input['revision'])) {
            abort_if($this->positiveId($input['revision'], 'Order version') !== (int) $order->revision, 409, 'Another employee changed this order. Reload it before using your changes.');
        }
    }

    private function orderEvent(int $order, int $user, string $action, string $at, ?array $details = null): void
    {
        DB::table('order_events')->insert([
            'order_id' => $order, 'user_id' => $user, 'action' => $action, 'happened_at' => $at,
            'details' => $details === null ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** Line as recorded in the history: stored integers, so later currency switches don't change it. */
    private static function historyLine(array|object $line): array
    {
        $line = (array) $line;

        return ['product' => $line['product_name'], 'unit' => $line['unit'], 'quantity' => (int) $line['quantity'], 'unitPrice' => (int) $line['unit_price'], 'lineTotal' => (int) $line['line_total']];
    }

    /**
     * What an edit changed, with before and after values. Who and when are the
     * event's user and time. Amounts are stored integers (hundredths).
     */
    private function editChanges(object $old, array $oldLines, array $order, array $newLines): array
    {
        $changes = [];
        if ((int) $old->customer_id !== (int) $order['customer_id']) {
            $changes['customer'] = ['before' => $old->customer_name, 'after' => $order['customer_name']];
        }
        if ((string) $old->notes !== (string) $order['notes']) {
            $changes['notes'] = ['before' => $old->notes, 'after' => $order['notes']];
        }
        if ((int) $old->total !== (int) $order['total']) {
            $changes['total'] = ['before' => (int) $old->total, 'after' => (int) $order['total']];
        }
        $before = array_map([self::class, 'historyLine'], $oldLines);
        $after = array_map([self::class, 'historyLine'], $newLines);
        if ($before !== $after) {
            $changes['items'] = ['before' => $before, 'after' => $after];
        }
        if ($old->status === 'invoiced') {
            $changes['invoiceNumber'] = $old->invoice_number;
        }

        return $changes;
    }

    /** History changes for the API: amounts in major units. */
    private function presentChanges(array $changes): array
    {
        if (isset($changes['total'])) {
            $changes['total'] = array_map(fn ($v) => Money::out($v), $changes['total']);
        }
        if (isset($changes['amount']) && is_int($changes['amount'])) {
            $changes['amount'] = Money::out($changes['amount']);
        }
        foreach (['before', 'after'] as $side) {
            if (isset($changes['items'][$side])) {
                $changes['items'][$side] = array_map(fn ($l) => ['product' => $l['product'], 'unit' => $l['unit'], 'quantity' => $l['quantity'] / 1000,
                    'unitPrice' => Money::out($l['unitPrice']), 'lineTotal' => Money::out($l['lineTotal'])], $changes['items'][$side]);
            }
        }

        return $changes;
    }

    public function createOrder(Request $request)
    {
        return response()->json($this->writeOrder($this->input($request), (int) $request->user()->id), 201);
    }

    public function updateOrder(Request $request, string $id)
    {
        $orderId = $this->positiveId($id, status: 422);
        $this->assertEditable(DB::table('orders')->where('id', $orderId)->first(['status']) ?? abort(404, __('Order not found.')));

        return response()->json($this->writeOrder($this->input($request), (int) $request->user()->id, $orderId));
    }

    /**
     * Staff can edit open and invoiced orders (unpaid, partly paid or paid); the
     * total, balance and payment status are recalculated from the new lines.
     * Cancelled orders stay closed. Hotel accounts have no edit endpoint.
     */
    private function assertEditable(object $order): void
    {
        abort_if($order->status === 'cancelled', 409, __('This order has been cancelled and can’t be edited.'));
        abort_unless(in_array($order->status, ['open', 'invoiced'], true), 409, __('Only open or invoiced orders can be edited.'));
    }

    /**
     * Apply hotel scope and catalog pricing before using the shared order writer.
     */
    public function createHotelOrder(Request $request): int
    {
        $hotelId = $request->user()?->customer_id;
        abort_unless($hotelId, 403, 'A hotel account is required.');
        $input = $this->input($request);
        $input['customerId'] = $hotelId;

        return $this->writeOrder($input, $request->user()->id, source: 'portal')['id'];
    }

    private function writeOrder(array $input, int $userId, ?int $orderId = null, string $source = 'staff'): array
    {
        $customerId = $this->positiveId($input['customerId'] ?? null, 'Customer ID');
        $notes = $this->field($input['notes'] ?? null, 'Notes', 4000);
        $items = $input['items'] ?? [];
        abort_unless(is_array($items) && array_is_list($items) && count($items) >= 1 && count($items) <= 150, 400, 'An order needs 1–150 items.');
        $validated = [];
        foreach ($items as $item) {
            abort_unless(is_array($item), 400, 'Invalid order item.');
            $validated[] = [
                'product_id' => $this->positiveId($item['productId'] ?? null, 'Product ID'),
                'unit' => mb_strtolower($this->field($item['unit'] ?? null, 'Unit', 32, true)),
                'quantity' => $this->scaled($item['quantity'] ?? null, 3, 10_000_000, 'Quantity', true),
                'unit_price' => $source === 'staff' && isset($item['unitPrice']) ? $item['unitPrice'] : null,
            ];
        }

        return DB::transaction(function () use ($input, $customerId, $notes, $validated, $userId, $orderId, $source) {
            $old = null;
            if ($orderId !== null) {
                $old = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first() ?? abort(404, 'Order not found.');
                $this->assertEditable($old); // re-checked under the row lock
                $this->expectRevision($input, $old, required: true);
                abort_if($old->source === 'portal' && (int) $old->customer_id !== $customerId, 409, 'A hotel-submitted order cannot be moved to a different hotel.');
                // Payments belong to the hotel that paid them: an order with payments can't change hotel.
                abort_if((int) $old->customer_id !== $customerId && DB::table('invoice_payments')->where('order_id', $orderId)->whereNull('voided_at')->exists(), 409,
                    __('This order has payments recorded, so it can’t be moved to a different hotel.'));
            }
            // Serialize catalog changes with every order write that uses the affected products.
            $productIds = array_values(array_unique(array_column($validated, 'product_id')));
            $products = DB::table('products')->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $customer = $this->customer($customerId);
            $oldUnits = [];
            $oldLines = [];
            $oldTotals = [];
            $oldSnapshots = [];
            if ($old) {
                $oldLines = DB::table('order_items')->where('order_id', $orderId)->orderBy('position')->get()->all();
                foreach ($oldLines as $line) {
                    $oldUnits[$line->product_id][$line->unit] = (int) $line->unit_price;
                    $oldTotals[$line->product_id][$line->unit][$line->quantity.'@'.$line->unit_price] = (int) $line->line_total;
                    $oldSnapshots[$line->product_id][$line->unit][$line->quantity.'@'.$line->unit_price] = [$line->product_name, $line->product_sku];
                }
            }
            $catalog = [];
            foreach (DB::table('product_units as units')->leftJoin('customer_prices as prices', function ($join) use ($customerId) {
                $join->on('units.id', '=', 'prices.product_unit_id')->where('prices.customer_id', $customerId);
            })->whereIn('units.product_id', $productIds)
                ->get(['units.product_id', 'units.unit', 'units.price', 'prices.price as customer_price']) as $row) {
                $catalog[$row->product_id][$row->unit] = $row;
            }
            $lines = [];
            $total = 0;
            foreach ($validated as $position => $line) {
                $p = $line['product_id'];
                $u = $line['unit'];
                $unit = $catalog[$p][$u] ?? null;
                $product = $products->get($p);
                abort_unless($unit && $product && ($product->active || isset($oldUnits[$p][$u])), 400, 'Product or selling unit is unavailable.');
                $line['unit_price'] = $line['unit_price'] === null
                    ? (int) ($unit->customer_price ?? $unit->price)
                    : $this->cents($line['unit_price'], $oldUnits[$p][$u] ?? null);
                // An unchanged line keeps its stored total, so re-saving never re-rounds it.
                $same = $line['quantity'].'@'.$line['unit_price'];
                $line['line_total'] = $oldTotals[$p][$u][$same] ?? Money::lineTotal($line['quantity'], $line['unit_price']);
                // Unchanged lines keep the name and code they were saved (and maybe invoiced) with;
                // new or changed lines take the current product values.
                [$line['product_name'], $line['product_sku']] = $oldSnapshots[$p][$u][$same] ?? [$product->name, $product->sku];
                abort_if($line['line_total'] > Money::maxTotal(), 422, __('Total is too large. A line or order total can be at most :max.', ['max' => Money::format(Money::maxTotal())]));
                $line['position'] = $position;
                $total += $line['line_total'];
                $lines[] = $line;
            }
            $at = now('UTC')->toDateTimeString();
            $order = [
                'customer_id' => $customerId, 'customer_name' => $customer->name, 'customer_phone' => $customer->phone,
                'notes' => $notes, 'total' => $total, 'updated_at' => $at, 'updated_by' => $userId,
                'customer_code' => $customer->code ?? null, 'customer_address' => ($customer->address ?? '') === '' ? null : $customer->address,
            ];
            abort_if($total > Money::maxTotal(), 422, __('Total is too large. A line or order total can be at most :max.', ['max' => Money::format(Money::maxTotal())]));
            if ($old) {
                $order['revision'] = (int) $old->revision + 1;
                DB::table('orders')->where('id', $orderId)->update($order);
                DB::table('order_items')->where('order_id', $orderId)->delete();
            } else {
                $orderId = DB::table('orders')->insertGetId($order + [
                    'created_at' => $at, 'created_by' => $userId, 'source' => $source,
                    'portal_notes' => $source === 'portal' && $notes !== '' ? $notes : null,
                ]);
            }
            DB::table('order_items')->insert(array_map(fn ($line) => $line + ['order_id' => $orderId], $lines));
            $this->orderEvent($orderId, $userId, $old ? 'edited' : 'created', $at, $old ? $this->editChanges($old, $oldLines, $order, $lines) : null);

            return $this->order($orderId);
        }, 3);
    }

    public function invoiceOrder(Request $request, string $id)
    {
        return response()->json($this->changeOrderStatus($request, $this->positiveId($id, status: 422), 'invoiced'));
    }

    public function cancelOrder(Request $request, string $id)
    {
        return response()->json($this->changeOrderStatus($request, $this->positiveId($id, status: 422), 'cancelled'));
    }

    /**
     * Voids an issued invoice: the order becomes cancelled, keeps its invoice number
     * (numbers are never reused) and stops counting in balances and statements.
     * Payments must be voided first, so a hotel's money is never silently dropped.
     */
    public function voidInvoice(Request $request, string $id)
    {
        $orderId = $this->positiveId($id, status: 422);
        $input = $this->input($request);
        // Same answer as a payment void: a missing or blank reason is a 422 on the reason field.
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Enter why this invoice is being voided.')]);
        }
        if (mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => __(':label must be at most :max characters.', ['label' => __('Reason'), 'max' => 255])]);
        }
        $userId = (int) $request->user()->id;

        return response()->json(DB::transaction(function () use ($input, $orderId, $reason, $userId) {
            $order = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first() ?? abort(404, __('Order not found.'));
            abort_unless($order->status === 'invoiced', 409, __('Only issued invoices can be voided.'));
            $this->expectRevision($input, $order, required: true);
            abort_if(DB::table('invoice_payments')->where('order_id', $orderId)->whereNull('voided_at')->exists(), 409,
                __('This invoice has payments. Void the payments first, then void the invoice.'));
            $at = now('UTC')->toDateTimeString();
            DB::table('orders')->where('id', $orderId)->update([
                'status' => 'cancelled', 'voided_at' => $at, 'voided_by' => $userId, 'void_reason' => $reason,
                'updated_at' => $at, 'updated_by' => $userId, 'revision' => (int) $order->revision + 1,
            ]);
            $this->orderEvent($orderId, $userId, 'voided', $at, ['reason' => $reason, 'invoiceNumber' => $order->invoice_number]);

            return $this->order($orderId);
        }, 3));
    }

    /** History entry for payment changes (recorded / voided), written by PaymentController. */
    public static function paymentEvent(int $order, int $user, string $action, string $at, array $details): void
    {
        DB::table('order_events')->insert([
            'order_id' => $order, 'user_id' => $user, 'action' => $action, 'happened_at' => $at,
            'details' => json_encode($details, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function changeOrderStatus(Request $request, int $id, string $status): array
    {
        $input = $request->getContent() === '' ? [] : $this->input($request);
        $userId = (int) $request->user()->id;

        return DB::transaction(function () use ($input, $userId, $id, $status) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first() ?? abort(404, 'Order not found.');
            if ($order->status === $status) {
                return $this->order($id);
            }
            abort_unless($order->status === 'open', 409, 'Only open orders can change status.');
            $this->expectRevision($input, $order);
            $at = now('UTC')->toDateTimeString();
            $updates = [
                'status' => $status, 'updated_at' => $at, 'updated_by' => $userId, 'revision' => (int) $order->revision + 1,
            ];
            if ($status === 'invoiced') {
                $updates += ['invoice_number' => sprintf('INV-%06d', $id), 'issued_at' => $at, 'issued_by' => $userId];
            }
            DB::table('orders')->where('id', $id)->update($updates);
            $this->orderEvent($id, $userId, $status, $at);

            return $this->order($id);
        }, 3);
    }
}
