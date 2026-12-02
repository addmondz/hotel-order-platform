<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Round 9: staff type every price, monthly invoice numbers, the status flow
 * (pending → invoiced → packed → shipped → partial_paid → completed → refunded),
 * hotel edits back to pending, the public share link and usernames.
 */
class OrderFlowRound9Test extends TestCase
{
    use RefreshDatabase;

    protected ?string $currency = 'IDR';

    protected bool $staffTypesCatalogPrices = false;

    private User $staff;

    private int $hotel;

    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2025-03-14 10:00:00', 'Asia/Jakarta'));
        $this->staff = $this->user('manager');
        $this->hotel = DB::table('customers')->insertGetId(['name' => 'Hotel WTC', 'phone' => '', 'notes' => '']);
        $this->product = DB::table('products')->insertGetId(['name' => 'Air mineral', 'sku' => 'A0001', 'active' => true]);
        DB::table('product_units')->insert([
            ['product_id' => $this->product, 'unit' => 'dus', 'price' => 5000000],
            ['product_id' => $this->product, 'unit' => 'botol', 'price' => 400000],
        ]);
        // A saved hotel price must not be used to fill a new order.
        $unit = DB::table('product_units')->where('unit', 'dus')->value('id');
        DB::table('customer_prices')->insert(['customer_id' => $this->hotel, 'product_unit_id' => $unit, 'price' => 4500000]);
    }

    public function test_staff_orders_start_unpriced_and_need_every_price_before_the_invoice(): void
    {
        $this->actingAs($this->staff);
        $order = $this->postJson('/api/orders', ['customerId' => $this->hotel, 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2],
            ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 3, 'unitPrice' => 4000],
        ]])->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('items.0.unitPrice', null)->assertJsonPath('items.0.lineTotal', null)
            ->assertJsonPath('items.1.unitPrice', 4000)->assertJsonPath('total', 12000)->assertJsonPath('unpricedCount', 1)->json();

        $this->postJson("/api/orders/{$order['id']}/invoice", ['revision' => $order['revision']])->assertStatus(422)
            ->assertJsonPath('message', 'Enter a unit price for every item before sending the invoice.');
        $this->withHeader('X-Locale', 'id')->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonPath('message', 'Isi harga satuan untuk semua barang sebelum mengirim invoice.');
        $this->withHeader('X-Locale', 'en');

        $priced = $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $this->hotel, 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2, 'unitPrice' => 48000],
            ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 3, 'unitPrice' => 4000],
        ]])->assertOk()->assertJsonPath('total', 108000)->assertJsonPath('unpricedCount', 0)->assertJsonPath('status', 'pending')->json();
        $invoiced = $this->postJson("/api/orders/{$order['id']}/invoice", ['revision' => $priced['revision']])->assertOk()
            ->assertJsonPath('status', 'invoiced')->assertJsonPath('invoiceNumber', 'SL 202503 0001')->json();

        // Any staff edit of an invoiced order sends it back to pending (blank prices allowed); the number is kept.
        $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $this->hotel, 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2],
        ]])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('unpricedCount', 1)->assertJsonPath('invoiceNumber', $invoiced['invoiceNumber']);
        $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $this->hotel, 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2, 'unitPrice' => 50000],
        ]])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('total', 100000);
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('status', 'invoiced')->assertJsonPath('invoiceNumber', $invoiced['invoiceNumber'])->assertJsonPath('total', 100000);
        $this->assertSame(1, (int) DB::table('invoice_sequences')->where('period', '202503')->value('last_number'));
    }

    public function test_invoice_numbers_count_per_month_and_restart_each_month(): void
    {
        $this->actingAs($this->staff);
        $numbers = [];
        foreach (['2025-03-14 10:00', '2025-03-31 23:30', '2025-04-01 00:10', '2025-04-02 09:00'] as $when) {
            $this->travelTo(CarbonImmutable::parse($when, 'Asia/Jakarta'));
            $id = $this->pricedOrder();
            $numbers[] = $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk()->json('invoiceNumber');
        }
        $this->assertSame(['SL 202503 0001', 'SL 202503 0002', 'SL 202504 0001', 'SL 202504 0002'], $numbers);
        $this->assertSame(2, (int) DB::table('invoice_sequences')->where('period', '202504')->value('last_number'));
        // Old numbers are left as they are.
        $old = $this->pricedOrder();
        DB::table('orders')->where('id', $old)->update(['status' => 'invoiced', 'invoice_number' => 'INV-000081']);
        $this->getJson("/api/orders/{$old}")->assertJsonPath('invoiceNumber', 'INV-000081');
    }

    public function test_hotel_orders_carry_no_prices_and_a_hotel_edit_goes_back_to_pending(): void
    {
        $owner = $this->user('hotelwtc', $this->hotel);
        $this->actingAs($owner);
        $this->getJson('/api/portal/catalog')->assertOk()->assertJsonPath('products.0.units', [['unit' => 'dus'], ['unit' => 'botol']])
            ->assertJsonMissingPath('products.0.units.0.price');
        $created = $this->postJson('/api/portal/orders', ['items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1, 'unitPrice' => 1],
            ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 6],
        ]])->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('total', null)->assertJsonPath('items.0.unitPrice', null)->json();
        $this->assertSame(0, (int) DB::table('orders')->where('id', $created['id'])->value('total'));

        // Staff price it, send the invoice and tick one line.
        $this->actingAs($this->staff);
        $this->putOrder("/api/orders/{$created['id']}", ['customerId' => $this->hotel, 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1, 'unitPrice' => 48000],
            ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 6, 'unitPrice' => 4000],
        ]])->assertOk();
        $invoiced = $this->post("/api/orders/{$created['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()->json();
        $token = $invoiced['shareToken'];
        $this->postJson("/api/public/orders/{$token}/items/0/pack", [...$this->tickBody(true, 0), 'quantity' => 1])->assertOk();

        // The hotel sees the invoice amounts, then edits the order: back to pending, the changed line loses its price and tick.
        $this->actingAs($owner);
        $mine = $this->getJson("/api/portal/orders/{$created['id']}")->assertOk()->assertJsonMissingPath('total')->assertJsonMissingPath('items.0.unitPrice')
            ->assertJsonPath('group', 'processing')->assertJsonPath('packedCount', 1)->assertJsonPath('editable', true)->json();
        $this->getJson("/api/portal/invoices/{$created['id']}")->assertOk()->assertJsonPath('total', 72000)->assertJsonPath('items.0.unitPrice', 48000)
            ->assertJsonPath('paymentStatus', 'unpaid')->assertJsonPath('balance', 72000);
        $this->putJson("/api/portal/orders/{$created['id']}", ['items' => [['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1]]])
            ->assertStatus(400); // the revision is required
        $edited = $this->putJson("/api/portal/orders/{$created['id']}", ['revision' => $mine['revision'], 'notes' => 'Tambah botol', 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1, 'unitPrice' => 1],
            ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 12],
        ]])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('total', null)->assertJsonPath('notes', 'Tambah botol')
            ->assertJsonPath('invoiceNumber', $invoiced['invoiceNumber'])->json();
        $lines = DB::table('order_items')->where('order_id', $created['id'])->orderBy('position')->get();
        $this->assertSame([4800000, null], [(int) $lines[0]->unit_price, $lines[1]->unit_price]);
        $this->assertNotNull($lines[0]->packed_at, 'An unchanged line keeps its tick.');
        $this->assertNull($lines[1]->packed_at, 'A changed line is unticked.');
        // Re-saving the same items changes nothing.
        $this->putJson("/api/portal/orders/{$created['id']}", ['revision' => $edited['revision'], 'notes' => 'Tambah botol', 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1], ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 12],
        ]])->assertOk()->assertJsonPath('revision', $edited['revision']);

        // Staff re-price and send the invoice again: it keeps its number, and the edit shows as a revision.
        $this->actingAs($this->staff);
        $staffView = $this->getJson("/api/orders/{$created['id']}")->assertJsonPath('status', 'pending')->assertJsonPath('unpricedCount', 1)->json();
        $this->assertSame([48000, null], array_column($staffView['items'], 'unitPrice'));
        $this->post("/api/orders/{$created['id']}/invoice", [], ['Accept' => 'application/json'])->assertStatus(422);
        $this->putOrder("/api/orders/{$created['id']}", ['customerId' => $this->hotel, 'items' => [
            ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1, 'unitPrice' => 48000],
            ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 12, 'unitPrice' => 4000],
        ]])->assertOk();
        $this->post("/api/orders/{$created['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('status', 'invoiced')->assertJsonPath('invoiceNumber', $invoiced['invoiceNumber'])->assertJsonPath('total', 96000);
        $this->assertNotNull($this->getJson("/api/orders/{$created['id']}")->json('revisedAt'));
        $this->assertSame(['invoiced', 'edited', 'edited', 'invoiced', 'edited', 'created'], array_column($this->getJson("/api/orders/{$created['id']}/history")->json(), 'action'));
        // Another hotel cannot edit it.
        $other = DB::table('customers')->insertGetId(['name' => 'Hotel Lain', 'phone' => '', 'notes' => '']);
        $this->actingAs($this->user('hotellain', $other))->putJson("/api/portal/orders/{$created['id']}", ['revision' => 1, 'items' => []])->assertNotFound();
    }

    public function test_share_link_packs_without_sign_in_and_drives_the_status(): void
    {
        $this->actingAs($this->staff);
        $id = $this->pricedOrder(2);
        $token = $this->getJson("/api/orders/{$id}")->json('shareToken');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{8}$/', $token);
        $this->app['auth']->forgetGuards();
        $this->post('/api/logout');
        auth()->logout();

        $page = $this->getJson("/api/public/orders/{$token}")->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertJsonPath('hotel', 'Hotel WTC')->assertJsonPath('readOnly', false)->assertJsonPath('items.0.quantity', 2)
            ->assertJsonPath('items.0.unit', 'dus')->json();
        $raw = json_encode($page);
        foreach (['price', 'Price', 'total', 'amount', 'balance', 'paid'] as $word) {
            $this->assertStringNotContainsString($word, $raw, 'The public page never carries prices.');
        }
        // Only what packing needs: no status, product id, dates, counts or tokens.
        $this->assertSame(['code', 'hotel', 'items', 'readOnly'], collect(array_keys($page))->sort()->values()->all());
        $this->assertSame(['packed', 'position', 'productName', 'quantity', 'sku', 'unit'], collect(array_keys($page['items'][0]))->sort()->values()->all());
        $this->getJson('/api/public/orders/'.$id)->assertNotFound();
        $this->getJson('/api/public/orders/zzzzzzzz')->assertNotFound();
        $this->get('/o/'.$token)->assertOk();

        $tick = fn (int $pos, bool $packed, ?string $unit = null) => $this->postJson("/api/public/orders/{$token}/items/{$pos}/pack", $this->tickBody($packed, $pos, $unit));
        // Pending: ticks are kept, the status stays pending.
        $tick(0, true)->assertOk()->assertJsonPath('items.0.packed', true);
        $this->assertSame('pending', $this->orderStatus($id));
        $tick(1, true)->assertOk()->assertJsonPath('items.1.packed', true);
        $this->assertSame('pending', $this->orderStatus($id));
        $tick(1, true, 'dus')->assertStatus(409); // the line changed since the page was loaded
        $tick(9, true)->assertStatus(409);
        $this->postJson("/api/public/orders/{$token}/items/0/pack", ['packed' => 'yes'])->assertStatus(422);

        // Sending the invoice with every line ticked makes it packed at once.
        $this->actingAs($this->staff);
        $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'packed');
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $tick(1, false)->assertOk();
        $this->assertSame('invoiced', $this->orderStatus($id));
        $tick(1, true)->assertOk();
        $this->assertSame('packed', $this->orderStatus($id));
        $history = DB::table('order_events')->where('order_id', $id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['created', 'invoiced', 'packed', 'invoiced', 'packed'], $history);

        // Shipped: the status follows the payments; ticks are frozen.
        $this->actingAs($this->staff);
        $this->post("/api/orders/{$id}/ship", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'shipped');
        $this->postJson("/api/orders/{$id}/payments", ['amount' => '50000', 'paidOn' => '2025-03-14'])->assertCreated();
        $this->getJson("/api/orders/{$id}")->assertJsonPath('status', 'partial_paid');
        $payment = $this->postJson("/api/orders/{$id}/payments", ['amount' => '62000', 'paidOn' => '2025-03-14'])->assertCreated()->json('payments.0.id');
        $this->getJson("/api/orders/{$id}")->assertJsonPath('status', 'completed')->assertJsonPath('balance', 0);
        $this->postJson("/api/orders/{$id}/payments/{$payment}/void", ['reason' => 'Salah input'])->assertOk();
        $this->getJson("/api/orders/{$id}")->assertJsonPath('status', 'partial_paid');
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $tick(0, false)->assertStatus(409);
        $this->getJson("/api/public/orders/{$token}")->assertOk()->assertJsonPath('readOnly', true);

        $this->actingAs($this->staff);
        $refunded = $this->post("/api/orders/{$id}/refund", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'refunded')->json();
        $this->putOrder("/api/orders/{$id}", ['customerId' => $this->hotel, 'items' => [['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1, 'unitPrice' => 1]]])->assertConflict();
        $this->postJson("/api/orders/{$id}/payments", ['amount' => '1000', 'paidOn' => '2025-03-14'])->assertConflict();
        $this->getJson("/api/orders/{$id}/payments")->assertOk(); // still readable
        $this->assertSame(0, $this->getJson('/api/orders/summary')->json('invoices.counts.all'));
        $this->getJson('/api/orders?limit=10&status=refunded')->assertJsonPath('total', 1);
        $this->getJson('/api/orders?limit=10&scope=invoices')->assertJsonPath('items.0.id', $refunded['id']);
        // A refunded order's packing link is no longer active (410), and staff cannot create or rotate one.
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->getJson("/api/public/orders/{$token}")->assertStatus(410);
        $tick(0, true)->assertStatus(410);
        $this->actingAs($this->staff);
        $this->postJson("/api/orders/{$id}/packing-link")->assertStatus(409);
        $this->deleteJson("/api/orders/{$id}/packing-link?rotate=1")->assertStatus(409);
        $this->getJson("/api/orders/{$id}/packing-link")->assertOk()->assertJsonPath('active', false)->assertJsonPath('closed', true)->assertJsonPath('token', null);
    }

    public function test_status_moves_only_along_the_flow(): void
    {
        $this->actingAs($this->staff);
        $id = $this->pricedOrder();
        $this->post("/api/orders/{$id}/ship", [], ['Accept' => 'application/json'])->assertConflict();
        $this->post("/api/orders/{$id}/refund", [], ['Accept' => 'application/json'])->assertConflict();
        $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->post("/api/orders/{$id}/cancel", [], ['Accept' => 'application/json'])->assertConflict();
        $this->post("/api/orders/{$id}/refund", [], ['Accept' => 'application/json'])->assertConflict();
        $this->post("/api/orders/{$id}/ship", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'shipped');
        $this->getJson('/api/orders/summary')->assertJsonPath('orders.counts.shipped', 1)->assertJsonPath('invoices.counts.due', 1);
        foreach (['pending', 'invoiced', 'packed', 'shipped', 'partial_paid', 'completed', 'refunded', 'cancelled', 'due', 'partial', 'paid'] as $status) {
            $this->getJson("/api/orders?limit=10&status={$status}")->assertOk();
        }
        $this->getJson('/api/orders?limit=10&status=open')->assertStatus(422);
        // A pending order without an invoice can be cancelled; one with an invoice number must be voided instead.
        $other = $this->pricedOrder();
        $this->post("/api/orders/{$other}/cancel", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_usernames_are_suggested_unique_and_sign_in_works_by_username_or_email(): void
    {
        $this->actingAs($this->staff);
        $this->getJson('/api/customers/username-suggestion?name='.urlencode('Hotel WTC'))->assertOk()->assertJsonPath('username', 'hotelwtc');
        $this->postJson('/api/customers', ['name' => 'Hotel WTC', 'username' => 'hotelwtc', 'password' => 'hotel-test-password'])
            ->assertCreated()->assertJsonPath('account.username', 'hotelwtc')->assertJsonPath('account.email', null)->assertJsonPath('phone', '');
        $this->getJson('/api/customers/username-suggestion?name='.urlencode('Hotel W.T.C.'))->assertJsonPath('username', 'hotelwtc2');
        $this->getJson('/api/customers/username-suggestion?name=x&username=hotelwtc')->assertJsonPath('available', false);
        $this->getJson('/api/customers/username-suggestion?name=x&username=hotelwtc2')->assertJsonPath('available', true);
        $this->getJson('/api/customers/username-suggestion?name=Ab')->assertJsonPath('username', 'hotelab');
        $this->postJson('/api/customers', ['name' => 'Hotel WTC 2', 'username' => 'HotelWTC', 'password' => 'hotel-test-password'])
            ->assertStatus(422)->assertJsonPath('message', 'That username is already in use.');
        $this->assertSame(1, DB::table('customers')->where('name', 'Hotel WTC 2')->count() === 0 ? 1 : 0, 'A refused account leaves no customer behind.');
        $this->postJson('/api/customers', ['name' => 'Hotel Dua', 'username' => 'hotel dua', 'password' => 'hotel-test-password'])->assertStatus(422);
        $this->postJson('/api/customers', ['name' => 'Hotel Dua', 'username' => 'hoteldua'])->assertStatus(422);
        $this->postJson('/api/customers', ['name' => 'Hotel Dua', 'username' => 'hoteldua', 'password' => 'hotel-test-password', 'email' => 'Dua@Hotel.test', 'phone' => null])
            ->assertCreated()->assertJsonPath('account.email', 'dua@hotel.test');
        $this->postJson('/api/customers', ['name' => 'Hotel Tiga', 'username' => 'hoteltiga', 'password' => 'hotel-test-password', 'email' => 'dua@hotel.test'])
            ->assertStatus(422)->assertJsonPath('message', 'That email address is already in use.');
        $this->postJson('/api/customers', ['name' => 'Tanpa Akun'])->assertCreated()->assertJsonPath('account', null);

        $this->post('/api/logout');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['username' => 'HotelDua', 'password' => 'hotel-test-password'])->assertOk()->assertJsonPath('role', 'hotel');
        $this->post('/api/logout');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['username' => 'dua@hotel.test', 'password' => 'hotel-test-password'])->assertOk()->assertJsonPath('username', 'hoteldua');
        $this->post('/api/logout');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['username' => 'dua@hotel.test', 'password' => 'wrong-password-123'])->assertUnauthorized();
    }

    public function test_public_endpoints_are_rate_limited(): void
    {
        $this->actingAs($this->staff);
        $token = $this->getJson('/api/orders/'.$this->pricedOrder())->json('shareToken');
        $this->app['auth']->forgetGuards();
        auth()->logout();
        for ($i = 0; $i < 60; $i++) {
            $this->getJson("/api/public/orders/{$token}")->assertOk();
        }
        $this->getJson("/api/public/orders/{$token}")->assertStatus(429);
    }

    public function test_migration_maps_old_statuses_tokens_and_email_usernames(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
        $creator = $this->staff->id;
        DB::table('users')->insert([
            ['username' => 'admin@admin.com', 'password' => Hash::make('x'), 'customer_id' => null, 'email' => null],
            ['username' => 'manager@hotelwtc.test', 'password' => Hash::make('x'), 'customer_id' => $this->hotel, 'email' => null],
        ]);
        $base = ['customer_id' => $this->hotel, 'customer_name' => 'Hotel WTC', 'customer_phone' => '', 'notes' => '', 'created_at' => '2025-03-01 00:00:00',
            'updated_at' => '2025-03-01 00:00:00', 'created_by' => $creator, 'updated_by' => $creator, 'total' => 10000];
        $ids = [];
        foreach (['open' => 0, 'unpaid' => 0, 'partial' => 4000, 'paid' => 10000, 'cancelled' => 0] as $kind => $paid) {
            $status = in_array($kind, ['unpaid', 'partial', 'paid'], true) ? 'invoiced' : $kind;
            $ids[$kind] = DB::table('orders')->insertGetId($base + ['status' => $status, 'invoice_number' => $status === 'invoiced' ? 'INV-'.$kind : null]);
            if ($paid) {
                DB::table('invoice_payments')->insert(['order_id' => $ids[$kind], 'amount' => $paid, 'paid_on' => '2025-03-02', 'recorded_by' => $creator, 'created_at' => '2025-03-02 00:00:00']);
            }
        }
        $this->artisan('migrate')->assertSuccessful();

        $status = DB::table('orders')->pluck('status', 'id');
        $this->assertSame(['pending', 'invoiced', 'partial_paid', 'completed', 'cancelled'], array_map(fn ($id) => $status[$id], array_values($ids)));
        $this->assertSame(0, DB::table('orders')->whereNull('share_token')->count());
        // Packing links: open orders get 14 days from the migration, closed ones expire at once.
        $expires = DB::table('orders')->pluck('share_expires_at', 'id');
        foreach (['open', 'unpaid', 'partial'] as $kind) {
            $this->assertGreaterThan(now('UTC')->addDays(13)->toDateTimeString(), $expires[$ids[$kind]], "$kind order link is renewed for 14 days");
        }
        foreach (['paid', 'cancelled'] as $kind) {
            $this->assertLessThanOrEqual(now('UTC')->toDateTimeString(), $expires[$ids[$kind]], "$kind order link is expired");
        }
        $this->assertSame('INV-paid', DB::table('orders')->where('id', $ids['paid'])->value('invoice_number'));
        $this->assertDatabaseHas('users', ['username' => 'admin', 'email' => 'admin@admin.com']);
        $this->assertDatabaseHas('users', ['username' => 'hotelwtc', 'email' => 'manager@hotelwtc.test', 'customer_id' => $this->hotel]);
    }

    /** Body of a tick request from the public page: it echoes the line as it was loaded. */
    public function test_the_hotel_can_edit_only_while_the_order_is_not_shipped_or_closed(): void
    {
        $owner = $this->user('hotelwtc', $this->hotel);
        $line = ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2];
        $this->actingAs($owner);
        $id = $this->postJson('/api/portal/orders', ['items' => [$line]])->assertCreated()->assertJsonPath('editable', true)->json('id');

        $this->actingAs($this->staff);
        $priced = $this->putOrder("/api/orders/{$id}", ['customerId' => $this->hotel, 'items' => [$line + ['unitPrice' => 56000]]])->assertOk()->json();
        $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($owner);
        $mine = $this->getJson("/api/portal/orders/{$id}")->assertOk()->assertJsonPath('editable', true)->json();
        $this->assertContains($mine['status'], ['invoiced', 'packed']);

        $this->actingAs($this->staff);
        $this->post("/api/orders/{$id}/ship", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'shipped');
        $this->actingAs($owner);
        $this->getJson("/api/portal/orders/{$id}")->assertOk()->assertJsonPath('editable', false)->assertJsonPath('status', 'shipped');
        $this->withHeaders(['X-Locale' => 'id'])->putJson("/api/portal/orders/{$id}", ['revision' => $mine['revision'], 'items' => [$line]])
            ->assertStatus(422)->assertJsonPath('message', 'Pesanan ini sudah tidak bisa diubah.');

        $this->actingAs($this->staff);
        $this->postJson("/api/orders/{$id}/payments", ['amount' => '20000', 'paidOn' => '2025-03-14'])->assertCreated();
        $this->actingAs($owner);
        $partial = $this->getJson("/api/portal/orders/{$id}")->assertOk()->assertJsonPath('status', 'partial_paid')->assertJsonPath('editable', true)->json();
        $this->putJson("/api/portal/orders/{$id}", ['revision' => $partial['revision'], 'notes' => 'Ubah setelah sebagian dibayar', 'items' => [$line]])
            ->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('editable', true);

        $this->actingAs($this->staff);
        $rev = $this->getJson("/api/orders/{$id}")->json('revision');
        $this->putOrder("/api/orders/{$id}", ['customerId' => $this->hotel, 'items' => [$line + ['unitPrice' => 56000]], 'revision' => $rev])->assertOk();
        $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->post("/api/orders/{$id}/ship", [], ['Accept' => 'application/json'])->assertOk();
        $owed = $this->getJson("/api/orders/{$id}")->assertOk()->json('balance');
        $this->postJson("/api/orders/{$id}/payments", ['amount' => (string) $owed, 'paidOn' => '2025-03-14'])->assertCreated();
        $this->getJson("/api/orders/{$id}")->assertJsonPath('status', 'completed');
        $this->actingAs($owner);
        $done = $this->getJson("/api/portal/orders/{$id}")->assertOk()->assertJsonPath('editable', false)->assertJsonPath('status', 'completed')->json();
        $this->putJson("/api/portal/orders/{$id}", ['revision' => $done['revision'], 'items' => [$line]])->assertStatus(422);

        $this->actingAs($this->staff);
        $this->post("/api/orders/{$id}/refund", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'refunded');
        $this->actingAs($owner);
        $ref = $this->getJson("/api/portal/orders/{$id}")->assertOk()->assertJsonPath('editable', false)->assertJsonPath('status', 'refunded')->json();
        $this->putJson("/api/portal/orders/{$id}", ['revision' => $ref['revision'], 'items' => [$line]])->assertStatus(422);

        $this->actingAs($owner);
        $cancelled = $this->postJson('/api/portal/orders', ['items' => [$line]])->assertCreated()->json();
        $this->actingAs($this->staff);
        $this->post("/api/orders/{$cancelled['id']}/cancel", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->actingAs($owner);
        $this->getJson("/api/portal/orders/{$cancelled['id']}")->assertOk()->assertJsonPath('editable', false);
        $this->putJson("/api/portal/orders/{$cancelled['id']}", ['revision' => $cancelled['revision'], 'items' => [$line]])->assertStatus(422);
    }

    private function tickBody(bool $packed, int $position = 0, ?string $unit = null): array
    {
        $line = [0 => ['dus', 2], 1 => ['botol', 3]][$position] ?? ['dus', 2];

        return ['packed' => $packed, 'productName' => DB::table('products')->where('id', $this->product)->value('name'), 'unit' => $unit ?? $line[0], 'quantity' => $line[1]];
    }

    private function orderStatus(int $id): string
    {
        return (string) DB::table('orders')->where('id', $id)->value('status');
    }

    private function pricedOrder(int $lines = 1): int
    {
        $items = [['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2, 'unitPrice' => 50000]];
        if ($lines > 1) {
            $items[] = ['productId' => $this->product, 'unit' => 'botol', 'quantity' => 3, 'unitPrice' => 4000];
        }

        return $this->postJson('/api/orders', ['customerId' => $this->hotel, 'items' => $items])->assertCreated()->json('id');
    }

    private function user(string $name, ?int $hotel = null): User
    {
        $user = new User;
        $user->username = $name;
        $user->password = $hotel ? 'hotel-test-password' : Hash::make('test-only-password');
        $user->customer_id = $hotel;
        $user->save();

        return $user;
    }
}
