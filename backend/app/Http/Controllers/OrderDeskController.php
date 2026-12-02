<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\OrderFlow;
use App\Support\ProductCode;
use App\Support\UsernameSlug;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    /**
     * New customer. With a username (and password) the hotel's login is created in the
     * same step; email and phone are optional. The username must be free.
     */
    public function createCustomer(Request $request)
    {
        $input = $this->input($request);
        $data = $this->customerData($input);
        $account = null;
        if (array_key_exists('username', $input) && $input['username'] !== null && $input['username'] !== '') {
            $account = HotelPortalAccountController::accountInput($input);
            abort_if($account['password'] === null, 422, __('Set a password of at least 12 characters for a new hotel account.'));
        }
        try {
            $id = DB::transaction(function () use ($data, $account) {
                $id = $this->saveCustomer($data);
                if ($account) {
                    abort_if(DB::table('users')->whereRaw('LOWER(username) = ?', [$account['username']])->exists(), 422, __('That username is already in use.'));
                    abort_if($account['email'] !== null && DB::table('users')->whereRaw('LOWER(email) = ?', [$account['email']])->exists(), 422, __('That email address is already in use.'));
                    $user = new User;
                    $user->customer_id = $id;
                    $user->username = $account['username'];
                    $user->email = $account['email'];
                    $user->password = $account['password'];
                    $user->save();
                }

                return $id;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => __('That username is already in use.')]);
        }

        return response()->json((array) $this->customer($id) + ['account' => $account ? ['username' => $account['username'], 'email' => $account['email']] : null], 201);
    }

    /** Free username for a customer name: hotelwtc, or hotelwtc2 … when taken. */
    public function suggestUsername(Request $request)
    {
        $name = $request->query('name', '');
        abort_unless(is_string($name), 422, __('The :name parameter must be a single value.', ['name' => 'name']));
        $wanted = $request->query('username');
        $available = null;
        if (is_string($wanted) && $wanted !== '') {
            $wanted = Str::lower(trim($wanted));
            $available = (bool) preg_match(UsernameSlug::PATTERN, $wanted) && ! DB::table('users')->whereRaw('LOWER(username) = ?', [$wanted])->exists();
        }

        return response()->json(['username' => UsernameSlug::available(mb_substr($name, 0, 150)), 'available' => $available]);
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
                        ->where('orders.status', 'pending')->where('order_items.product_id', $id)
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
        $invoiced = OrderFlow::billed((string) $record->status);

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
            'shippedAt' => $this->isoDate($record->shipped_at ?? null),
            'shareToken' => OrderFlow::linkActive($record->share_token ?? null, $record->status, $record->share_expires_at ?? null) ? $record->share_token : null,
            'deliveryDate' => $record->delivery_date ?? null,
            'unpricedCount' => (int) DB::table('order_items')->where('order_id', $record->id)->whereNull('unit_price')->count(),
        ] + self::paymentFields($record);
        if ($includeItems) {
            $result['items'] = DB::table('order_items')->where('order_id', $record->id)->orderBy('position')->get()->map(fn ($line) => [
                'position' => (int) $line->position,
                'productId' => (int) $line->product_id,
                'productName' => $line->product_name,
                'productSku' => $line->product_sku ?? null,
                'unit' => $line->unit,
                'quantity' => $line->quantity / 1000,
                'unitPrice' => $line->unit_price === null ? null : Money::out($line->unit_price),
                'lineTotal' => $line->line_total === null ? null : Money::out($line->line_total),
                'packed' => $line->packed_at !== null,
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
            $query->whereNotNull('orders.invoice_number')->whereIn('orders.status', [...OrderFlow::BILLED, 'refunded'])->orderBy('orders.issued_at', $direction);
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
        $billed = OrderFlow::billedSql();
        $due = "CASE WHEN $billed AND orders.total > $paid THEN orders.total - $paid ELSE 0 END";
        $monthStart = now(BusinessTime::zone())->startOfMonth()->utc()->toDateTimeString();
        $monthEnd = now(BusinessTime::zone())->startOfMonth()->addMonth()->utc()->toDateTimeString();
        $columns = ['COUNT(*) as all_count'];
        foreach (OrderFlow::STATUSES as $status) {
            $columns[] = "SUM(CASE WHEN orders.status = '$status' THEN 1 ELSE 0 END) as {$status}_count";
        }
        $row = DB::table('orders')->selectRaw(implode(', ', [
            ...$columns,
            "SUM(CASE WHEN $billed THEN 1 ELSE 0 END) as invoice_count",
            "SUM(CASE WHEN $billed AND $paid = 0 AND $paid < orders.total THEN 1 ELSE 0 END) as unpaid_count",
            "SUM(CASE WHEN $billed AND $paid > 0 AND $paid < orders.total THEN 1 ELSE 0 END) as partial_count",
            "SUM(CASE WHEN $billed AND $paid >= orders.total THEN 1 ELSE 0 END) as paid_count",
            "SUM($due) as due_total",
            "SUM(CASE WHEN orders.status NOT IN ('cancelled', 'refunded') AND orders.created_at >= ? AND orders.created_at < ? THEN orders.total ELSE 0 END) as month_total",
        ]), [$monthStart, $monthEnd])->first();
        $n = fn ($v) => (int) ($v ?? 0);
        $counts = ['all' => $n($row->all_count)];
        foreach (OrderFlow::STATUSES as $status) {
            $counts[$status] = $n($row->{$status.'_count'});
        }

        return response()->json([
            'orders' => [
                'counts' => $counts,
                'pending' => $counts['pending'],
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
        $events = DB::table('order_events')->leftJoin('users', 'users.id', '=', 'order_events.user_id')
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

        return ['product' => $line['product_name'], 'unit' => $line['unit'], 'quantity' => (int) $line['quantity'], 'unitPrice' => $line['unit_price'] === null ? null : (int) $line['unit_price'], 'lineTotal' => $line['line_total'] === null ? null : (int) $line['line_total']];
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
        if ($old->invoice_number !== null) {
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
                    'unitPrice' => $l['unitPrice'] === null ? null : Money::out($l['unitPrice']), 'lineTotal' => $l['lineTotal'] === null ? null : Money::out($l['lineTotal'])], $changes['items'][$side]);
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
     * Staff can edit an order until it is refunded or cancelled. A hotel can edit while
     * the status is in OrderFlow::HOTEL_EDITABLE (not shipped, completed, refunded or cancelled);
     * a hotel edit sends it back to pending (staff re-price changed lines and send the invoice again).
     */
    private function assertEditable(object $order, bool $byHotel = false): void
    {
        if ($byHotel) {
            abort_unless(in_array($order->status, OrderFlow::HOTEL_EDITABLE, true), 422, __('This order can no longer be edited.'));

            return;
        }
        abort_if($order->status === 'cancelled', 409, __('This order has been cancelled and can’t be edited.'));
        abort_unless(in_array($order->status, OrderFlow::EDITABLE, true), 409, __('Refunded orders can’t be edited.'));
    }

    /** A hotel's new order: no prices (staff type them before sending the invoice). */
    public function createHotelOrder(Request $request): int
    {
        $hotelId = $request->user()?->customer_id;
        abort_unless($hotelId, 403, 'A hotel account is required.');
        $input = $this->input($request);
        $input['customerId'] = $hotelId;

        return $this->writeOrder($input, $request->user()->id, source: 'portal')['id'];
    }

    /** A hotel edits its own order: it goes back to pending and changed lines lose their price. */
    public function updateHotelOrder(Request $request, int $orderId): int
    {
        $hotelId = $request->user()?->customer_id;
        abort_unless($hotelId, 403, 'A hotel account is required.');
        $order = DB::table('orders')->where('id', $orderId)->where('customer_id', $hotelId)->first(['status']) ?? abort(404, __('Order not found.'));
        $this->assertEditable($order, byHotel: true);
        $input = $this->input($request);
        $input['customerId'] = $hotelId;

        return $this->writeOrder($input, $request->user()->id, $orderId, source: 'portal', byHotel: true)['id'];
    }

    private function writeOrder(array $input, int $userId, ?int $orderId = null, string $source = 'staff', bool $byHotel = false): array
    {
        $customerId = $this->positiveId($input['customerId'] ?? null, 'Customer ID');
        $notes = $this->field($input['notes'] ?? null, 'Notes', 4000);
        $items = $input['items'] ?? [];
        abort_unless(is_array($items) && array_is_list($items) && count($items) >= 1 && count($items) <= 150, 400, 'An order needs 1–150 items.');
        $staff = $source === 'staff' || ($orderId !== null && ! $byHotel);
        $validated = [];
        foreach ($items as $item) {
            abort_unless(is_array($item), 400, 'Invalid order item.');
            $validated[] = [
                'product_id' => $this->positiveId($item['productId'] ?? null, 'Product ID'),
                'unit' => mb_strtolower($this->field($item['unit'] ?? null, 'Unit', 32, true)),
                'quantity' => $this->scaled($item['quantity'] ?? null, 3, 10_000_000, 'Quantity', true),
                // Only staff price lines, and never from the catalogue: a blank price stays blank.
                'unit_price' => $staff && isset($item['unitPrice']) && $item['unitPrice'] !== '' ? $item['unitPrice'] : null,
            ];
        }

        return DB::transaction(function () use ($input, $customerId, $notes, $validated, $userId, $orderId, $source, $byHotel) {
            $old = null;
            if ($orderId !== null) {
                $old = DB::table('orders')->where('id', $orderId)->lockForUpdate()->first() ?? abort(404, 'Order not found.');
                $this->assertEditable($old, byHotel: $byHotel); // re-checked under the row lock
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
            $oldSame = [];
            if ($old) {
                $oldLines = DB::table('order_items')->where('order_id', $orderId)->orderBy('position')->get()->all();
                foreach ($oldLines as $line) {
                    $oldUnits[$line->product_id][$line->unit] = $line->unit_price === null ? null : (int) $line->unit_price;
                    $oldTotals[$line->product_id][$line->unit][$line->quantity.'@'.$line->unit_price] = $line->line_total === null ? null : (int) $line->line_total;
                    $oldSnapshots[$line->product_id][$line->unit][$line->quantity.'@'.$line->unit_price] = [$line->product_name, $line->product_sku];
                    // Same product, unit and quantity: the line is unchanged (it keeps its tick, and its price on a hotel edit).
                    $oldSame[$line->product_id][$line->unit][$line->quantity][] = $line;
                }
            }
            $catalog = [];
            foreach (DB::table('product_units')->whereIn('product_id', $productIds)->get(['product_id', 'unit']) as $row) {
                $catalog[$row->product_id][$row->unit] = true;
            }
            $lines = [];
            $total = 0;
            foreach ($validated as $position => $line) {
                $p = $line['product_id'];
                $u = $line['unit'];
                $product = $products->get($p);
                $known = isset($catalog[$p][$u]) || array_key_exists($u, $oldUnits[$p] ?? []);
                abort_unless($known && $product && ($product->active || array_key_exists($u, $oldUnits[$p] ?? [])), 400, 'Product or selling unit is unavailable.');
                $match = isset($oldSame[$p][$u][$line['quantity']]) ? array_shift($oldSame[$p][$u][$line['quantity']]) : null;
                if ($byHotel) {
                    $line['unit_price'] = $match?->unit_price === null ? null : (int) $match->unit_price;
                } elseif ($line['unit_price'] !== null) {
                    $line['unit_price'] = $this->cents($line['unit_price'], array_key_exists($u, $oldUnits[$p] ?? []) ? $oldUnits[$p][$u] : null);
                }
                $line['packed_at'] = $match?->packed_at;
                if ($line['unit_price'] === null) {
                    $line['line_total'] = null;
                    [$line['product_name'], $line['product_sku']] = $match ? [$match->product_name, $match->product_sku] : [$product->name, $product->sku];
                } else {
                    // An unchanged line keeps its stored total, so re-saving never re-rounds it.
                    $same = $line['quantity'].'@'.$line['unit_price'];
                    $line['line_total'] = $oldTotals[$p][$u][$same] ?? Money::lineTotal($line['quantity'], $line['unit_price']);
                    // Unchanged lines keep the name and code they were saved (and maybe invoiced) with;
                    // new or changed lines take the current product values.
                    [$line['product_name'], $line['product_sku']] = $oldSnapshots[$p][$u][$same] ?? [$product->name, $product->sku];
                    abort_if($line['line_total'] > Money::maxTotal(), 422, __('Total is too large. A line or order total can be at most :max.', ['max' => Money::format(Money::maxTotal())]));
                    $total += $line['line_total'];
                }
                $line['position'] = $position;
                $lines[] = $line;
            }
            $at = now('UTC')->toDateTimeString();
            $order = [
                'customer_id' => $customerId, 'customer_name' => $customer->name, 'customer_phone' => $customer->phone,
                'notes' => $byHotel ? $old->notes : $notes, 'total' => $total, 'updated_at' => $at, 'updated_by' => $userId,
                'customer_code' => $customer->code ?? null, 'customer_address' => ($customer->address ?? '') === '' ? null : $customer->address,
            ];
            if ($byHotel) {
                $order['portal_notes'] = $notes !== '' ? $notes : null;
                if (array_key_exists('deliveryDate', $input)) {
                    $order['delivery_date'] = $this->deliveryDate($input['deliveryDate'], $old->delivery_date ?? null);
                }
            }
            abort_if($total > Money::maxTotal(), 422, __('Total is too large. A line or order total can be at most :max.', ['max' => Money::format(Money::maxTotal())]));
            if ($old) {
                $changes = $this->editChanges($old, $oldLines, $order, $lines);
                if ($byHotel && (string) ($old->portal_notes ?? '') !== (string) ($order['portal_notes'] ?? '')) {
                    $changes['notes'] = ['before' => $old->portal_notes, 'after' => $order['portal_notes']];
                }
                if ($byHotel && array_key_exists('delivery_date', $order) && (string) ($old->delivery_date ?? '') !== (string) ($order['delivery_date'] ?? '')) {
                    $changes['deliveryDate'] = ['before' => $old->delivery_date, 'after' => $order['delivery_date']];
                }
                $itemsChanged = isset($changes['items']) || isset($changes['notes']) || isset($changes['customer']) || isset($changes['total']) || isset($changes['deliveryDate']);
                if ($byHotel && ! $itemsChanged) {
                    return $this->order($orderId); // nothing changed: the status stays
                }
                $order['revision'] = (int) $old->revision + 1;
                if ($itemsChanged && $old->status !== 'pending') {
                    // Any edit (hotel or staff) sends the order back to pending: staff check the prices
                    // and send the invoice again (it keeps its number and is marked revised).
                    $order['status'] = 'pending';
                    $changes['status'] = ['before' => $old->status, 'after' => 'pending'];
                }
                DB::table('orders')->where('id', $orderId)->update($order);
                DB::table('order_items')->where('order_id', $orderId)->delete();
                DB::table('order_items')->insert(array_map(fn ($line) => $line + ['order_id' => $orderId], $lines));
                $this->orderEvent($orderId, $userId, 'edited', $at, $changes);
            } else {
                $orderId = DB::table('orders')->insertGetId($order + [
                    'created_at' => $at, 'created_by' => $userId, 'source' => $source, 'status' => 'pending',
                    'portal_notes' => $source === 'portal' && $notes !== '' ? $notes : null,
                    'share_token' => self::newShareToken(),
                    'share_expires_at' => OrderFlow::linkExpiry(),
                    'delivery_date' => $source === 'portal' && array_key_exists('deliveryDate', $input) ? $this->deliveryDate($input['deliveryDate'], null) : null,
                ]);
                DB::table('order_items')->insert(array_map(fn ($line) => $line + ['order_id' => $orderId], $lines));
                $this->orderEvent($orderId, $userId, 'created', $at);
            }

            return $this->order($orderId);
        }, 3);
    }

    /** Optional delivery date asked by the hotel: Y-m-d, from tomorrow up to 90 days ahead (an unchanged date is kept). */
    private function deliveryDate(mixed $value, ?string $current): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)), 422,
            __('Choose a valid delivery date.'));
        if ($value === $current) {
            return $value;
        }
        $today = now(BusinessTime::zone())->startOfDay();
        abort_unless($value >= $today->copy()->addDay()->toDateString() && $value <= $today->copy()->addDays(90)->toDateString(), 422,
            __('The delivery date must be between tomorrow and 90 days from today.'));

        return $value;
    }

    /** Short random link id for the public order page, e.g. k7Qm2xPa (not the order number). */
    public static function newShareToken(): string
    {
        do {
            $token = Str::random(8);
        } while (DB::table('orders')->where('share_token', $token)->exists());

        return $token;
    }

    /** "Kirim invoice": every line needs a price; a re-sent invoice keeps its number. */
    public function invoiceOrder(Request $request, string $id)
    {
        return response()->json($this->changeOrderStatus($request, $this->positiveId($id, status: 422), 'invoiced'));
    }

    public function cancelOrder(Request $request, string $id)
    {
        return response()->json($this->changeOrderStatus($request, $this->positiveId($id, status: 422), 'cancelled'));
    }

    /** Invoiced or packed → shipped; after that the status follows the payments. */
    public function shipOrder(Request $request, string $id)
    {
        return response()->json($this->changeOrderStatus($request, $this->positiveId($id, status: 422), 'shipped'));
    }

    /** Shipped, partly paid or completed → refunded (no longer owed). */
    public function refundOrder(Request $request, string $id)
    {
        return response()->json($this->changeOrderStatus($request, $this->positiveId($id, status: 422), 'refunded'));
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
            abort_unless(OrderFlow::billed($order->status) || ($order->status === 'pending' && $order->invoice_number !== null), 409, __('Only issued invoices can be voided.'));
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
        $from = [
            'invoiced' => ['pending'],
            'cancelled' => ['pending'],
            'shipped' => ['invoiced', 'packed'],
            'refunded' => OrderFlow::AFTER_SHIPPING,
        ][$status];

        return DB::transaction(function () use ($input, $userId, $id, $status, $from) {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first() ?? abort(404, __('Order not found.'));
            if ($order->status === $status) {
                return $this->order($id);
            }
            abort_unless(in_array($order->status, $from, true), 409, match ($status) {
                'invoiced' => __('Only pending orders can be invoiced.'),
                'cancelled' => __('Only pending orders can be cancelled.'),
                'shipped' => __('Only invoiced or packed orders can be shipped.'),
                default => __('Only shipped, partly paid or completed orders can be refunded.'),
            });
            // A pending order that already has an invoice number was edited after invoicing: void it instead.
            abort_if($status === 'cancelled' && $order->invoice_number !== null, 409, __('This order already has an invoice. Void the invoice instead.'));
            $this->expectRevision($input, $order);
            $at = now('UTC')->toDateTimeString();
            $updates = [
                'status' => $status, 'updated_at' => $at, 'updated_by' => $userId, 'revision' => (int) $order->revision + 1,
            ];
            $details = null;
            if ($status === 'invoiced') {
                abort_if(DB::table('order_items')->where('order_id', $id)->whereNull('unit_price')->exists(), 422,
                    __('Enter a unit price for every item before sending the invoice.'));
                if ($order->invoice_number === null) {
                    $updates += ['invoice_number' => OrderFlow::nextInvoiceNumber(), 'issued_at' => $at, 'issued_by' => $userId];
                } else {
                    $details = ['invoiceNumber' => $order->invoice_number, 'reissued' => true];
                }
            }
            if ($status === 'shipped') {
                $updates['shipped_at'] = $at;
            }
            DB::table('orders')->where('id', $id)->update($updates);
            $this->orderEvent($id, $userId, $status, $at, $details);
            if ($status === 'invoiced') {
                OrderFlow::syncPacking($id, $userId, $at);
            }
            if ($status === 'shipped') {
                OrderFlow::settle($id, $userId, $at);
            }

            return $this->order($id);
        }, 3);
    }
}
