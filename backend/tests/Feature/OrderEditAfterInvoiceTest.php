<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Staff can always edit invoiced orders; totals, balance and payment status follow the edit. */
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
        $today = now('Asia/Kuala_Lumpur')->toDateString();

        // Unpaid invoice: change quantity, price, lines, customer and notes.
        $edited = $this->putJson("/api/orders/{$order['id']}", [
            'customerId' => $other, 'notes' => 'Tambah 2 pcs', 'revision' => $invoiced['revision'],
            'items' => [['quantity' => 4] + $line, ['productId' => $product, 'unit' => 'lusin', 'quantity' => 1, 'unitPrice' => 450000]],
        ])->assertOk()->json();
        $this->assertSame('invoiced', $edited['status']);
        $this->assertSame($invoiced['invoiceNumber'], $edited['invoiceNumber']);
        $this->assertSame('Villa Kemuning Bali', $edited['customerName']);
        $this->assertSame(4 * 42500 + 450000, $edited['total']);
        $this->assertSame($edited['total'], $edited['balance']);
        $this->assertSame('unpaid', $edited['paymentStatus']);

        // Partly paid, then edited down: balance follows the new total.
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '200000', 'paidOn' => $today])->assertCreated();
        $partly = $this->putJson("/api/orders/{$order['id']}", ['customerId' => $other, 'items' => [['quantity' => 6] + $line]])->assertOk()->json();
        $this->assertSame(255000, $partly['total']);
        $this->assertSame(200000, $partly['paidTotal']);
        $this->assertSame(55000, $partly['balance']);
        $this->assertSame('partially_paid', $partly['paymentStatus']);
        $this->getJson("/api/orders/{$order['id']}/payments")->assertJsonPath('balance', 55000)->assertJsonPath('status', 'partially_paid');

        // Paid in full, then edited up: it becomes partly paid again with the new balance.
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '55000', 'paidOn' => $today])->assertCreated();
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('paymentStatus', 'paid')->assertJsonPath('balance', 0);
        $up = $this->putJson("/api/orders/{$order['id']}", ['customerId' => $other, 'items' => [['quantity' => 7] + $line]])->assertOk()->json();
        $this->assertSame(297500, $up['total']);
        $this->assertSame(42500, $up['balance']);
        $this->assertSame('partially_paid', $up['paymentStatus']);

        // Edited below what was paid: shown as paid with no balance (payments are kept).
        $down = $this->putJson("/api/orders/{$order['id']}", ['customerId' => $other, 'items' => [['quantity' => 1] + $line]])->assertOk()->json();
        $this->assertSame(0, $down['balance']);
        $this->assertSame('paid', $down['paymentStatus']);
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '1000', 'paidOn' => $today])->assertStatus(409);

        // Summary aggregates follow the edits too.
        $this->getJson('/api/orders/summary')->assertOk()->assertJsonPath('invoices.counts.paid', 1)->assertJsonPath('invoices.due', 0);

        // Invoiced orders still can't be cancelled (unchanged rule); the edit history is recorded.
        $this->post("/api/orders/{$order['id']}/cancel", [], ['Accept' => 'application/json'])->assertStatus(409);
        $this->assertSame(4, DB::table('order_events')->where('order_id', $order['id'])->where('action', 'edited')->count());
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
        $this->putJson("/api/orders/{$open['id']}", ['customerId' => $hotel, 'items' => [$line]])
            ->assertStatus(409)->assertJsonPath('message', 'This order has been cancelled and can’t be edited.');
        $this->withHeader('X-Locale', 'id')->putJson("/api/orders/{$open['id']}", ['customerId' => $hotel, 'items' => [$line]])
            ->assertStatus(409)->assertJsonPath('message', 'Pesanan ini sudah dibatalkan dan tidak bisa diubah.');
        $this->post("/api/orders/{$open['id']}/invoice", [], ['Accept' => 'application/json'])->assertStatus(409);
        $this->putJson('/api/orders/999999', [])->assertNotFound();
    }

    public function test_hotel_accounts_have_no_order_edit_route(): void
    {
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $account = $this->staff('kenanga');
        DB::table('users')->where('id', $account->id)->update(['customer_id' => $hotel]);
        $this->actingAs($account->fresh());
        foreach (['put', 'patch', 'delete'] as $method) {
            $this->json($method, '/api/portal/orders/1', [])->assertStatus(405);
        }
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
        $this->getJson('/api/orders?limit=5&status=open')->assertJsonPath('total', 23);
        $this->getJson('/api/orders?limit=5&status=paid')->assertJsonPath('total', 0);
        $this->getJson('/api/orders?limit=0')->assertStatus(400);
        $this->getJson('/api/orders?limit=101')->assertStatus(400);
        $this->getJson('/api/orders/summary')->assertJsonPath('orders.counts.all', 23)->assertJsonPath('orders.open', 23)
            ->assertJsonPath('orders.month', 23 * 42500);
        $this->getJson('/api/customers?limit=1&q=kenanga')->assertJsonPath('total', 1);
        $this->getJson('/api/products?limit=1&active=true')->assertJsonPath('total', 2)->assertJsonPath('counts.all', 2)->assertJsonCount(1, 'items');
        $this->getJson('/api/orders')->assertOk()->assertJsonCount(23);
    }

    public function test_switching_currency_keeps_nominal_amounts(): void
    {
        $this->actingAs($this->staff('manager'));
        $hotel = $this->hotel('Hotel Kenanga Jakarta');
        $product = $this->product();
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 3]]])->assertCreated()->json();
        $this->putJson('/api/settings', ['currency' => 'MYR'])->assertOk()->assertJsonPath('currency', 'MYR');
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('total', 127500);
        $this->putJson('/api/products/'.$product, ['name' => 'Handuk', 'units' => [['unit' => 'pcs', 'price' => 12.75]]])->assertOk();
        $this->putJson('/api/settings', ['currency' => 'IDR'])->assertOk()->assertJsonPath('currency', 'IDR');
        $this->getJson('/api/products')->assertJsonPath('0.units.0.price', 13);
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('total', 127500);
        $this->putJson('/api/settings', ['currency' => 'EUR'])->assertStatus(400);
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
