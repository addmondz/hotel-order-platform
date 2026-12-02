<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Round 9 customer portal: account summary, order groups and timeline (no prices),
 * invoices with prices and payments, delivery date, "Sering dipesan", and the staff
 * packing link (create, rotate, revoke).
 */
class CustomerPortalRound9Test extends TestCase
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
        DB::table('product_units')->insert(['product_id' => $this->product, 'unit' => 'dus', 'price' => 5000000]);
    }

    public function test_summary_groups_timeline_and_invoices_follow_the_flow_without_prices_on_orders(): void
    {
        $owner = $this->user('hotelwtc', $this->hotel);
        $this->actingAs($owner);
        $line = fn (int $qty) => ['productId' => $this->product, 'unit' => 'dus', 'quantity' => $qty];
        $a = $this->postJson('/api/portal/orders', ['items' => [$line(2)], 'deliveryDate' => '2025-03-16'])->assertCreated()
            ->assertJsonPath('deliveryDate', '2025-03-16')->assertJsonPath('group', 'pending')->json('id');
        $b = $this->postJson('/api/portal/orders', ['items' => [$line(1)]])->assertCreated()->assertJsonPath('deliveryDate', null)->json('id');
        $this->postJson('/api/portal/orders', ['items' => [$line(1)], 'deliveryDate' => '2025-03-14'])->assertStatus(422);
        $this->postJson('/api/portal/orders', ['items' => [$line(1)], 'deliveryDate' => '2025-02-30'])->assertStatus(422);

        $this->actingAs($this->staff);
        foreach ([$a, $b] as $id) {
            $this->putOrder("/api/orders/{$id}", ['customerId' => $this->hotel, 'items' => [$line(2) + ['unitPrice' => 50000]]])->assertOk();
            $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        }
        $this->post("/api/orders/{$a}/ship", [], ['Accept' => 'application/json'])->assertOk();
        $this->postJson("/api/orders/{$a}/payments", ['amount' => '40000', 'paidOn' => '2025-03-14', 'reference' => 'BCA 1'])->assertCreated();
        $this->getJson("/api/orders/{$a}")->assertJsonPath('deliveryDate', '2025-03-16');

        $this->actingAs($owner);
        $this->getJson('/api/portal/summary')->assertOk()
            ->assertJsonPath('orders.all', 2)->assertJsonPath('orders.processing', 1)->assertJsonPath('orders.shipped', 1)
            ->assertJsonPath('invoices.unpaid', 1)->assertJsonPath('invoices.partial', 1)->assertJsonPath('invoices.paid', 0)
            ->assertJsonPath('outstanding', 160000)->assertJsonPath('outstandingCount', 2);
        $list = $this->getJson('/api/portal/orders?group=shipped&limit=10')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $a)->assertJsonPath('items.0.status', 'partial_paid')->assertJsonPath('items.0.paymentStatus', 'partially_paid')
            ->assertJsonPath('counts.shipped', 1)->json();
        $raw = json_encode($list).json_encode($this->getJson("/api/portal/orders/{$a}")->json());
        foreach (['unitPrice', 'lineTotal', 'paidTotal', 'balance', '"total"'] as $word) {
            $this->assertStringNotContainsString($word, str_replace('"total":1', '', $raw), 'Order screens never carry amounts.');
        }
        $this->getJson('/api/portal/orders?group=nope')->assertStatus(422);
        $timeline = $this->getJson("/api/portal/orders/{$a}")->assertOk()->json('timeline');
        $this->assertSame(['created', 'invoiced', 'packing', 'shipped', 'completed'], array_column($timeline, 'key'));
        $this->assertNotNull($timeline[1]['at']);
        $this->assertNotNull($timeline[3]['at']);
        $this->assertNull($timeline[4]['at']);

        $this->getJson('/api/portal/invoices?state=partial&limit=10')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.balance', 60000)
            ->assertJsonPath('counts.all', 2)->assertJsonPath('counts.due', 1);
        $this->getJson("/api/portal/invoices/{$a}")->assertOk()->assertJsonPath('items.0.unitPrice', 50000)->assertJsonPath('payments.0.amount', 40000)
            ->assertJsonPath('payments.0.reference', 'BCA 1')->assertJsonPath('paymentStatus', 'partially_paid');

        // Another hotel sees none of it.
        $other = DB::table('customers')->insertGetId(['name' => 'Hotel Lain', 'phone' => '', 'notes' => '']);
        $this->actingAs($this->user('hotellain', $other));
        $this->getJson("/api/portal/orders/{$a}")->assertNotFound();
        $this->getJson("/api/portal/invoices/{$a}")->assertNotFound();
        $this->getJson('/api/portal/summary')->assertOk()->assertJsonPath('orders.all', 0)->assertJsonPath('outstanding', 0);
        $this->getJson('/api/portal/invoices')->assertOk()->assertExactJson([]);
    }

    public function test_catalog_marks_frequent_products(): void
    {
        $other = DB::table('products')->insertGetId(['name' => 'Beras', 'sku' => 'B0001', 'active' => true]);
        DB::table('product_units')->insert(['product_id' => $other, 'unit' => 'kg', 'price' => 1000000]);
        $this->actingAs($this->user('hotelwtc', $this->hotel));
        $this->postJson('/api/portal/orders', ['items' => [['productId' => $this->product, 'unit' => 'dus', 'quantity' => 1]]])->assertCreated();
        $this->getJson('/api/portal/catalog?limit=10')->assertOk()->assertJsonPath('frequentCount', 1)
            ->assertJsonPath('products.0.name', 'Air mineral')->assertJsonPath('products.0.frequent', true)->assertJsonPath('products.1.frequent', false);
        $this->getJson('/api/portal/catalog?limit=10&frequent=1')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('products.0.id', $this->product);
    }

    public function test_staff_create_rotate_and_revoke_the_packing_link(): void
    {
        $this->actingAs($this->staff);
        $id = $this->postJson('/api/orders', ['customerId' => $this->hotel, 'items' => [['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2]]])->json('id');
        $link = $this->getJson("/api/orders/{$id}/packing-link")->assertOk()->assertJsonPath('active', true)->assertJsonPath('total', 2 / 2)->json();
        $this->postJson("/api/orders/{$id}/packing-link")->assertOk()->assertJsonPath('token', $link['token']);
        $rotated = $this->deleteJson("/api/orders/{$id}/packing-link?rotate=1")->assertOk()->json();
        $this->assertNotSame($link['token'], $rotated['token']);
        $this->assertSame('/o/'.$rotated['token'], $rotated['path']);
        $this->deleteJson("/api/orders/{$id}/packing-link")->assertOk()->assertJsonPath('active', false)->assertJsonPath('token', null);
        $this->getJson('/api/orders/999/packing-link')->assertNotFound();

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->getJson('/api/public/orders/'.$link['token'])->assertNotFound();
        $this->getJson('/api/public/orders/'.$rotated['token'])->assertNotFound();
        $this->getJson('/api/public/orders/'.strtolower($rotated['token']).'X')->assertNotFound();
        $this->getJson("/api/orders/{$id}/packing-link")->assertUnauthorized();

        $this->actingAs($this->staff);
        $created = $this->postJson("/api/orders/{$id}/packing-link")->assertCreated()->json();
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->getJson('/api/public/orders/'.$created['token'])->assertOk()->assertJsonPath('itemCount', 1)->assertJsonPath('items.0.sku', 'A0001');
        $this->get('/o/'.$created['token'])->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertHeader('Referrer-Policy', 'no-referrer');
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
