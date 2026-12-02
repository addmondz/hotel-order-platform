<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Staff can always edit invoiced orders. Round 9: any edit sends the order back to pending;
 * the re-sent invoice keeps its number and its totals, balance and payment status follow the edit.
 */
class OrderEditAfterInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $currency = 'IDR';

    public function test_invoiced_orders_stay_editable_and_recalculate_balance_and_status(): void
    {
        $this->actingAs($this->staff('manager'));
        [$hotel, $other, $product] = [$this->hotel('Hotel Kenanga Jakarta'), $this->hotel('Villa Kemuning Bali'), $this->product()];
        $line = ['productId' => $product, 'unit' => 'pcs', 'quantity' => 2];
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line]])->assertCreated()->json();
        $this->assertSame(85000, $order['total']);
        $invoiced = $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()->json();
        $today = now('Asia/Jakarta')->toDateString();

        $resend = function (array $body) use ($order, $invoiced) {
            $pending = $this->putOrder("/api/orders/{$order['id']}", $body)->assertOk()->json();
            $this->assertSame('pending', $pending['status']);
            $this->assertSame($invoiced['invoiceNumber'], $pending['invoiceNumber']);

            return $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()
                ->assertJsonPath('invoiceNumber', $invoiced['invoiceNumber'])->json();
        };

        // Unpaid invoice: change quantity, price, lines, customer and notes.
        $edited = $resend([
            'customerId' => $other, 'notes' => 'Tambah 2 pcs', 'revision' => $invoiced['revision'],
            'items' => [['quantity' => 4] + $line, ['productId' => $product, 'unit' => 'lusin', 'quantity' => 1, 'unitPrice' => 450000]],
        ]);
        $this->assertSame('invoiced', $edited['status']);
        $this->assertSame($invoiced['invoiceNumber'], $edited['invoiceNumber']);
        $this->assertSame('Villa Kemuning Bali', $edited['customerName']);
        $this->assertSame(4 * 42500 + 450000, $edited['total']);
        $this->assertSame($edited['total'], $edited['balance']);
        $this->assertSame('unpaid', $edited['paymentStatus']);

        // Partly paid, then edited down: balance follows the new total.
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '200000', 'paidOn' => $today])->assertCreated();
        $partly = $resend(['customerId' => $other, 'items' => [['quantity' => 6] + $line]]);
        $this->assertSame(255000, $partly['total']);
        $this->assertSame(200000, $partly['paidTotal']);
        $this->assertSame(55000, $partly['balance']);
        $this->assertSame('partially_paid', $partly['paymentStatus']);
        $this->getJson("/api/orders/{$order['id']}/payments")->assertJsonPath('balance', 55000)->assertJsonPath('status', 'partially_paid');

        // Paid in full, then edited up: it becomes partly paid again with the new balance.
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '55000', 'paidOn' => $today])->assertCreated();
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('paymentStatus', 'paid')->assertJsonPath('balance', 0);
        $up = $resend(['customerId' => $other, 'items' => [['quantity' => 7] + $line]]);
        $this->assertSame(297500, $up['total']);
        $this->assertSame(42500, $up['balance']);
        $this->assertSame('partially_paid', $up['paymentStatus']);

        // Edited below what was paid: paid, no balance due, and the overpayment is shown as credit.
        $down = $resend(['customerId' => $other, 'items' => [['quantity' => 1] + $line]]);
        $this->assertSame(0, $down['balance']);
        $this->assertSame(212500, $down['overpaid']);
        $this->assertNotNull($down['revisedAt']);
        $this->assertNull($invoiced['revisedAt']);
        $this->assertSame('paid', $down['paymentStatus']);
        $this->getJson("/api/orders/{$order['id']}/payments")->assertJsonPath('total', 42500)->assertJsonPath('paidTotal', 255000)
            ->assertJsonPath('balance', 0)->assertJsonPath('overpaid', 212500)->assertJsonPath('status', 'paid');

        // Payments belong to the hotel that paid: the customer can no longer change (M1).
        $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [['quantity' => 1] + $line]])->assertStatus(409)
            ->assertJsonPath('message', 'This order has payments recorded, so it can’t be moved to a different hotel.');
        $this->withHeader('X-Locale', 'id')->putOrder("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [['quantity' => 1] + $line]])->assertStatus(409)
            ->assertJsonPath('message', 'Pesanan ini sudah memiliki pembayaran, jadi tidak bisa dipindahkan ke hotel lain.');
        $this->withHeader('X-Locale', 'en');
        $this->assertSame($other, (int) DB::table('orders')->where('id', $order['id'])->value('customer_id'));
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '1000', 'paidOn' => $today])->assertStatus(409);

        // Summary aggregates follow the edits too.
        $this->getJson('/api/orders/summary')->assertOk()->assertJsonPath('invoices.counts.paid', 1)->assertJsonPath('invoices.due', 0);

        // Invoiced orders still can't be cancelled (unchanged rule); the edit history is recorded.
        $this->post("/api/orders/{$order['id']}/cancel", [], ['Accept' => 'application/json'])->assertStatus(409);
        $this->assertSame(4, DB::table('order_events')->where('order_id', $order['id'])->where('action', 'edited')->count());

        // Each edit records what changed (before/after), who and when (L5).
        $history = $this->getJson("/api/orders/{$order['id']}/history")->assertOk()->json();
        $this->assertSame('invoiced', $history[0]['action']);
        $last = $history[1];
        $this->assertSame('edited', $last['action']);
        $this->assertSame('manager', $last['username']);
        $this->assertNotNull($last['happenedAt']);
        $this->assertSame(['before' => 297500, 'after' => 42500], $last['changes']['total']);
        $this->assertSame(7, $last['changes']['items']['before'][0]['quantity']);
        $this->assertSame(1, $last['changes']['items']['after'][0]['quantity']);
        $this->assertSame($invoiced['invoiceNumber'], $last['changes']['invoiceNumber']);
        $first = end($history);
        $this->assertSame('created', $first['action']);
        $this->assertNull($first['changes']);
        $firstEdit = $history[count($history) - 3];
        $this->assertSame('edited', $firstEdit['action']);
        $this->assertSame(['before' => 'Hotel Kenanga Jakarta', 'after' => 'Villa Kemuning Bali'], $firstEdit['changes']['customer']);
        $this->assertSame(['before' => '', 'after' => 'Tambah 2 pcs'], $firstEdit['changes']['notes']);
    }

    public function test_customer_change_is_allowed_while_unpaid_and_paging_params_are_validated(): void
    {
        $this->actingAs($this->staff('manager'));
        [$hotel, $other, $product] = [$this->hotel('Hotel Kenanga Jakarta'), $this->hotel('Villa Kemuning Bali'), $this->product()];
        $line = ['productId' => $product, 'unit' => 'pcs', 'quantity' => 1];
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line]])->assertCreated()->json();
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $other, 'notes' => 'ok', 'items' => [$line]])->assertOk()->assertJsonPath('customerName', 'Villa Kemuning Bali');

        foreach (['limit[]=1', 'limit=5&offset[]=1', 'limit=5&q[]=a', 'limit=5&status[]=open', 'limit=5&from[]=2026-01-01', 'to[]=x'] as $query) {
            $this->getJson('/api/orders?'.$query)->assertStatus(422);
        }
        $this->getJson('/api/customers?limit[]=1')->assertStatus(422);
        $this->getJson('/api/products?q[]=x')->assertStatus(422);
        $this->withHeader('X-Locale', 'id')->getJson('/api/orders?limit=0')->assertStatus(422)->assertJsonPath('message', 'limit harus antara 1 dan 100.');
    }

    public function test_server_validation_messages_are_localised(): void
    {
        $this->actingAs($this->staff('manager'));
        $this->withHeader('X-Locale', 'id');
        $this->postJson('/api/customers', ['name' => str_repeat('a', 151)])->assertStatus(400)->assertJsonPath('message', 'Nama pelanggan harus terdiri dari 1 sampai 150 karakter.');
        $this->postJson('/api/customers', ['name' => 'Hotel', 'phone' => str_repeat('1', 51)])->assertStatus(400)->assertJsonPath('message', 'Telepon paling banyak 50 karakter.');
        $this->postJson('/api/customers', ['name' => 5])->assertStatus(400)->assertJsonPath('message', 'Nama pelanggan harus berupa teks.');
        $this->postJson('/api/orders', ['customerId' => 'x', 'items' => []])->assertStatus(400)->assertJsonPath('message', 'ID pelanggan harus berupa bilangan bulat positif.');
        $this->postJson('/api/products', ['name' => 'X', 'units' => [['unit' => 'pcs', 'price' => '10.5']]])->assertStatus(400)
            ->assertJsonPath('message', 'Harga harus berupa rupiah bulat.');
        $order = $this->postJson('/api/orders', ['customerId' => $this->hotel('Hotel A'), 'items' => [['productId' => $this->product(), 'unit' => 'pcs', 'quantity' => 1]]])->json();
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $response = $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '', 'paidOn' => 'kemarin'])->assertStatus(422);
        $this->assertSame('Jumlah wajib diisi.', $response->json('errors.amount.0'));
        $this->assertStringNotContainsString('field', $response->json('errors.paidOn.0'));
        $this->assertSame('Jumlah wajib diisi. (dan 2 kesalahan lain)', $response->json('message'));
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '', 'paidOn' => '2999-01-01'])->assertStatus(422)
            ->assertJsonPath('message', 'Jumlah wajib diisi. (dan 1 kesalahan lain)');
        $this->assertSame('Masukkan tanggal bayar dengan format TTTT-BB-HH.', $response->json('errors.paidOn.0'));
        $this->assertStringNotContainsString('Y-m-d', json_encode($response->json()));

        // Bad list parameters are 422 (unprocessable), like the other query checks.
        $this->getJson('/api/orders?limit=20&status=PAID')->assertUnprocessable();
        $this->getJson('/api/orders?limit=20&from=2026-02-30')->assertUnprocessable()->assertJsonPath('message', 'Tanggal harus berformat YYYY-MM-DD.');
        $this->getJson('/api/orders?limit=20&scope=invoices&status=nope')->assertUnprocessable();
        $this->getJson('/api/prices?customerId[]=13')->assertUnprocessable();
        $this->getJson('/api/orders/99999999999999999999')->assertUnprocessable();
        $this->getJson('/api/orders/99999')->assertNotFound();
    }

    public function test_cancelled_orders_stay_closed_and_stale_edits_are_rejected(): void
    {
        $this->actingAs($this->staff('manager'));
        [$hotel, $product] = [$this->hotel('Hotel Kenanga Jakarta'), $this->product()];
        $line = ['productId' => $product, 'unit' => 'pcs', 'quantity' => 2];
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line]])->assertCreated()->json();
        $invoiced = $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()->json();
        $this->putJson("/api/orders/{$order['id']}", ['customerId' => $hotel, 'revision' => $order['revision'], 'items' => [$line]])->assertStatus(409);
        $this->putJson("/api/orders/{$order['id']}", ['customerId' => $hotel, 'revision' => $invoiced['revision'], 'items' => [$line]])->assertOk();

        $open = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line]])->assertCreated()->json();
        $this->post("/api/orders/{$open['id']}/cancel", [], ['Accept' => 'application/json'])->assertOk();
        $this->putOrder("/api/orders/{$open['id']}", ['customerId' => $hotel, 'items' => [$line]])
            ->assertStatus(409)->assertJsonPath('message', 'This order has been cancelled and can’t be edited.');
        $this->withHeader('X-Locale', 'id')->putOrder("/api/orders/{$open['id']}", ['customerId' => $hotel, 'items' => [$line]])
            ->assertStatus(409)->assertJsonPath('message', 'Pesanan ini sudah dibatalkan dan tidak bisa diubah.');
        $this->post("/api/orders/{$open['id']}/invoice", [], ['Accept' => 'application/json'])->assertStatus(409);
        $this->putJson('/api/orders/999999', [])->assertNotFound();
    }

    public function test_hotel_accounts_edit_only_through_the_portal_route(): void
    {
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $account = $this->staff('kenanga');
        DB::table('users')->where('id', $account->id)->update(['customer_id' => $hotel]);
        $this->actingAs($account->fresh());
        foreach (['patch', 'delete'] as $method) {
            $this->json($method, '/api/portal/orders/1', [])->assertStatus(405);
        }
        // Round 9: hotels edit their own orders (PUT); another hotel's or a missing order is a 404.
        $this->json('put', '/api/portal/orders/1', [])->assertNotFound();
        $this->putJson('/api/orders/1', [])->assertForbidden();
        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertForbidden();
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('currency', 'IDR');
    }

    public function test_rupiah_amounts_are_whole_numbers_and_lists_are_paginated(): void
    {
        $this->actingAs($this->staff('manager'));
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $product = $this->product();
        $this->postJson('/api/products', ['name' => 'Handuk', 'units' => [['unit' => 'pcs', 'price' => 25000.5]]])->assertStatus(400);
        $this->postJson('/api/products', ['name' => 'Mahal', 'units' => [['unit' => 'pcs', 'price' => 999999999]]])->assertCreated()->assertJsonPath('units.0.price', 999999999);
        $this->postJson('/api/products', ['name' => 'Terlalu mahal', 'units' => [['unit' => 'pcs', 'price' => 1000000000]]])->assertStatus(400);
        for ($i = 0; $i < 23; $i++) {
            $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 1]]])->assertCreated();
        }
        $page = $this->getJson('/api/orders?limit=20&offset=20')->assertOk()->json();
        $this->assertSame(23, $page['total']);
        $this->assertCount(3, $page['items']);
        $this->assertSame(3, $page['items'][0]['id']);
        $this->getJson('/api/orders?limit=5&q=%230007')->assertJsonPath('total', 1)->assertJsonPath('items.0.id', 7);
        $this->getJson('/api/orders?limit=5&status=pending')->assertJsonPath('total', 23);
        $this->getJson('/api/orders?limit=5&status=paid')->assertJsonPath('total', 0);
        $this->getJson('/api/orders?limit=0')->assertStatus(422);
        $this->getJson('/api/orders?limit=101')->assertStatus(422);
        $this->getJson('/api/orders/summary')->assertJsonPath('orders.counts.all', 23)->assertJsonPath('orders.pending', 23)
            ->assertJsonPath('orders.month', 23 * 42500);
        $this->getJson('/api/customers?limit=1&q=kenanga')->assertJsonPath('total', 1);
        $this->getJson('/api/products?limit=1&active=true')->assertJsonPath('total', 2)->assertJsonPath('counts.all', 2)->assertJsonCount(1, 'items');
        $this->getJson('/api/orders')->assertOk()->assertJsonCount(23);
    }

    public function test_switching_currency_is_display_only_and_never_changes_amounts(): void
    {
        $this->actingAs($this->staff('manager'));
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $product = $this->product();
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 3]]])->assertCreated()->json();
        $before = $this->moneySnapshot();
        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertOk()->assertJsonPath('currency', 'MYR');
        $this->assertSame($before, $this->moneySnapshot());
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('total', 127500);
        $this->putJson('/api/products/'.$product, ['name' => 'Handuk', 'units' => [['unit' => 'pcs', 'price' => 12.75]]])->assertOk();
        $this->putJson('/api/settings', ['currency' => 'IDR'])->assertOk()->assertJsonPath('currency', 'IDR');
        // RM 12.75 shows as Rp 12,75: never rounded to 13.
        $this->getJson('/api/products')->assertJsonPath('0.units.0.price', 12.75);
        // ...and the product can still be saved unchanged in rupiah; a new fractional rupiah price is rejected.
        $this->putJson('/api/products/'.$product, ['name' => 'Handuk', 'units' => [['unit' => 'pcs', 'price' => 12.75]]])->assertOk();
        $this->putJson('/api/products/'.$product, ['name' => 'Handuk', 'units' => [['unit' => 'pcs', 'price' => 12.5]]])->assertStatus(400);
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('total', 127500);
        $this->putJson('/api/settings', ['currency' => 'EUR'])->assertStatus(400);
    }

    public function test_a_sen_balance_left_after_switching_to_rupiah_can_be_paid_off_exactly(): void
    {
        $this->actingAs($this->staff('manager'));
        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertOk();
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $product = $this->postJson('/api/products', ['name' => 'Handuk', 'units' => [['unit' => 'pcs', 'price' => '31.50']]])->assertCreated()->json('id');
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 1]]])->assertCreated()->json('id');
        $this->post("/api/orders/{$order}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $today = now('Asia/Jakarta')->toDateString();
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '20.25', 'paidOn' => $today])->assertCreated();
        $this->putJson('/api/settings', ['currency' => 'IDR'])->assertOk();

        // Sen are still refused unless they settle the balance exactly (Rp 11,25).
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '5.25', 'paidOn' => $today])->assertUnprocessable();
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '12', 'paidOn' => $today])->assertConflict();
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '11', 'paidOn' => $today])->assertCreated();
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '0.25', 'paidOn' => $today])->assertCreated()
            ->assertJsonPath('balance', 0)->assertJsonPath('status', 'paid');
    }

    public function test_large_amounts_survive_switching_both_ways(): void
    {
        $this->actingAs($this->staff('manager'));
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $big = $this->postJson('/api/products', ['name' => 'Mesin Cuci Industri', 'units' => [['unit' => 'unit', 'price' => 999_999_999]]])->assertCreated()->json();
        $this->postJson('/api/products', ['name' => 'Too big', 'units' => [['unit' => 'unit', 'price' => 1_000_000_000]]])->assertStatus(400);
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $big['id'], 'unit' => 'unit', 'quantity' => 12]]])->assertCreated()->json();
        $this->assertSame(11_999_999_988, $order['total']);
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '2500000', 'paidOn' => now('Asia/Jakarta')->toDateString()])->assertCreated();
        $before = $this->moneySnapshot();

        // IDR -> MYR: Rp 999.999.999 shows as RM 999,999,999.00 and is still saveable, nothing rescaled.
        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertOk();
        $this->assertSame($before, $this->moneySnapshot());
        $this->getJson('/api/products')->assertJsonPath('0.units.0.price', 999_999_999);
        $this->putJson('/api/products/'.$big['id'], ['name' => 'Mesin Cuci Industri', 'units' => [['unit' => 'unit', 'price' => 999_999_999]]])->assertOk();
        $this->putJson('/api/products/'.$big['id'], ['name' => 'Mesin Cuci Industri', 'units' => [['unit' => 'unit', 'price' => '999999999.99']]])->assertOk();
        $this->putJson('/api/products/'.$big['id'], ['name' => 'Mesin Cuci Industri', 'units' => [['unit' => 'unit', 'price' => 999_999_999]]])->assertOk();
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('total', 11_999_999_988)->assertJsonPath('paidTotal', 2_500_000)
            ->assertJsonPath('balance', 11_997_499_988)->assertJsonPath('paymentStatus', 'partially_paid');

        // MYR -> IDR: identical again.
        $this->putJson('/api/settings', ['currency' => 'IDR'])->assertOk();
        $this->assertSame($before, $this->moneySnapshot());
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('total', 11_999_999_988)->assertJsonPath('paidTotal', 2_500_000);
    }

    public function test_paid_status_survives_a_currency_switch(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'currency'], ['value' => 'MYR']);
        $this->actingAs($this->staff('manager'));
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $product = $this->postJson('/api/products', ['name' => 'Soap', 'units' => [['unit' => 'pcs', 'price' => '10.50']]])->assertCreated()->json('id');
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 3]]])->assertCreated()->json();
        $this->assertSame(31.5, $order['total']);
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '31.50', 'paidOn' => now('Asia/Jakarta')->toDateString()])->assertCreated()
            ->assertJsonPath('status', 'paid');
        $before = $this->moneySnapshot();

        $this->putJson('/api/settings', ['currency' => 'IDR'])->assertOk();
        $this->assertSame($before, $this->moneySnapshot());
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('paymentStatus', 'paid')->assertJsonPath('total', 31.5)->assertJsonPath('balance', 0);
        $this->getJson("/api/orders/{$order['id']}/payments")->assertJsonPath('status', 'paid')->assertJsonPath('paidTotal', 31.5);
        $this->getJson('/api/orders/summary')->assertJsonPath('invoices.counts.paid', 1)->assertJsonPath('invoices.due', 0);

        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertOk();
        $this->assertSame($before, $this->moneySnapshot());
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('paymentStatus', 'paid')->assertJsonPath('total', 31.5);
    }

    public function test_resaving_an_unchanged_order_after_a_switch_keeps_every_line_total(): void
    {
        $this->actingAs($this->staff('manager'));
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $product = $this->postJson('/api/products', ['name' => 'Beras', 'units' => [['unit' => 'kg', 'price' => 12345]]])->assertCreated()->json('id');
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 2.5]]])->assertCreated()->json();
        $this->assertSame(30863, $order['total']); // whole rupiah, half up
        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertOk();
        $resent = $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 2.5, 'unitPrice' => 12345]]])->assertOk()->json();
        $this->assertSame(30863, $resent['total']);
        $this->assertSame([], DB::table('order_events')->where('order_id', $order['id'])->where('action', 'edited')->get()->map(fn ($e) => json_decode($e->details, true))->first());
        // A real change in MYR is rounded to the sen.
        $changed = $this->putOrder("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 2.4, 'unitPrice' => 12345]]])->assertOk()->json();
        $this->assertSame(29628, $changed['total']);
    }

    /** Every stored money value, keyed by table. */
    private function moneySnapshot(): array
    {
        $out = [];
        foreach (Money::COLUMNS as $table => $columns) {
            $out[$table] = DB::table($table)->get($columns)->map(fn ($r) => array_map('intval', (array) $r))->all();
        }

        return $out;
    }

    private function staff(string $username): User
    {
        $user = new User;
        $user->username = $username;
        $user->password = Hash::make('test-only-password');
        $user->save();

        return $user;
    }

    private function hotel(string $name): int
    {
        return DB::table('customers')->insertGetId(['name' => $name, 'phone' => '+62 812-3456-7890', 'notes' => '']);
    }

    private function product(): int
    {
        return $this->postJson('/api/products', ['name' => 'Handuk Mandi 70×140', 'sku' => 'HDK-70', 'units' => [['unit' => 'pcs', 'price' => 42500], ['unit' => 'lusin', 'price' => 480000]]])
            ->assertCreated()->json('id');
    }
}
