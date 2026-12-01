<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OrderLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoiced_orders_reject_every_kind_of_edit_and_stay_unchanged(): void
    {
        $this->actingAs($this->staff('manager'));
        [$hotel, $other, $product] = [$this->hotel('Harbour Hotel'), $this->hotel('Bay Hotel'), $this->product()];
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 2]]])->assertCreated()->json();
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'invoiced');
        $before = $this->snapshot($order['id']);

        $line = ['productId' => $product, 'unit' => 'kg', 'quantity' => 2];
        foreach ([
            'quantity' => ['customerId' => $hotel, 'items' => [['quantity' => 5] + $line]],
            'price' => ['customerId' => $hotel, 'items' => [['unitPrice' => 1] + $line]],
            'lines' => ['customerId' => $hotel, 'items' => [$line, ['unit' => 'carton'] + $line]],
            'customer' => ['customerId' => $other, 'items' => [$line]],
            'notes' => ['customerId' => $hotel, 'notes' => 'changed', 'items' => [$line]],
            'empty body' => [],
        ] as $case => $body) {
            $this->putJson("/api/orders/{$order['id']}", $body)
                ->assertStatus(409)
                ->assertJsonPath('message', 'This order has been invoiced and can’t be edited.');
            $this->assertSame($before, $this->snapshot($order['id']), "Edit '{$case}' changed an invoiced order.");
        }

        // Payments are still allowed, and a partly paid or paid invoice stays locked.
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '1.00', 'paidOn' => now('Asia/Kuala_Lumpur')->toDateString()])->assertCreated();
        $this->putJson("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [$line]])->assertStatus(409);
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => number_format($order['total'] - 1, 2, '.', ''), 'paidOn' => now('Asia/Kuala_Lumpur')->toDateString()])->assertCreated();
        $this->getJson("/api/orders/{$order['id']}")->assertJsonPath('paymentStatus', 'paid');
        $this->putJson("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [$line]])->assertStatus(409);

        // Invoiced orders can't be cancelled either (unchanged rule).
        $this->post("/api/orders/{$order['id']}/cancel", [], ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_open_orders_stay_editable_and_cancelled_orders_are_locked(): void
    {
        $this->actingAs($this->staff('manager'));
        [$hotel, $product] = [$this->hotel('Harbour Hotel'), $this->product()];
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 2]]])->assertCreated()->json();
        $this->putJson("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 3]]])->assertOk();

        $this->post("/api/orders/{$order['id']}/cancel", [], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->putJson("/api/orders/{$order['id']}", ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 4]]])
            ->assertStatus(409)->assertJsonPath('message', 'This order has been cancelled and can’t be edited.');
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertStatus(409);
        $this->putJson('/api/orders/999999', [])->assertNotFound();
    }

    public function test_hotel_accounts_have_no_order_edit_route(): void
    {
        $hotel = $this->hotel('Harbour Hotel');
        $account = $this->staff('harbour');
        DB::table('users')->where('id', $account->id)->update(['customer_id' => $hotel]);
        $this->actingAs($account->fresh());
        foreach (['put', 'patch', 'delete'] as $method) {
            $this->json($method, '/api/portal/orders/1', [])->assertStatus(405);
        }
        $this->putJson('/api/orders/1', [])->assertForbidden();
    }

    private function snapshot(int $id): array
    {
        return [
            (array) DB::table('orders')->where('id', $id)->first(),
            DB::table('order_items')->where('order_id', $id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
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
        return DB::table('customers')->insertGetId(['name' => $name, 'phone' => '012-345 6789', 'notes' => '']);
    }

    private function product(): int
    {
        return $this->postJson('/api/products', ['name' => 'Rice', 'sku' => 'RICE-01', 'units' => [['unit' => 'kg', 'price' => 9.99], ['unit' => 'carton', 'price' => 80]]])
            ->assertCreated()->json('id');
    }
}
