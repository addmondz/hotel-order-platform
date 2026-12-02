<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\OrderFlow;
use Database\Seeders\DemoSeeder;
use Database\Seeders\OwnerSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $currency = 'IDR';

    protected function setUp(): void
    {
        parent::setUp();

        config(['initial_admin.password' => 'demo-seeder-test-password']);
        putenv('QA_PASSWORD');
    }

    protected function tearDown(): void
    {
        putenv('QA_PASSWORD');
        putenv('ORDERDESK_DEMO_SEED');
        parent::tearDown();
    }

    public function test_demo_data_is_indonesian_in_whole_rupiah_with_orders_in_every_state(): void
    {
        $this->seed(DemoSeeder::class);

        $owner = User::where('username', OwnerSeeder::EMAIL)->sole();
        $this->assertFalse($owner->isHotel());
        $this->assertDatabaseCount('users', 1); // no QA logins without QA_PASSWORD
        $this->assertDatabaseCount('products', count(DemoSeeder::PRODUCTS));
        $this->assertDatabaseCount('customers', count(DemoSeeder::CUSTOMERS));
        $this->assertDatabaseCount('orders', DemoSeeder::ORDER_COUNT);
        $this->assertGreaterThanOrEqual(60, DemoSeeder::ORDER_COUNT);
        $this->assertDatabaseHas('settings', ['key' => 'currency', 'value' => 'IDR']);
        $this->assertDatabaseHas('settings', ['key' => 'language', 'value' => 'id']);

        foreach (DB::table('customers')->get() as $customer) {
            $this->assertStringStartsWith('+62 ', $customer->phone);
            $this->assertSame(sprintf('PLG-%04d', $customer->id), $customer->code);
            $this->assertNotEmpty($customer->address);
        }
        foreach (DB::table('products')->get() as $product) {
            $this->assertMatchesRegularExpression('/^[A-Z]\d{4}$/', $product->sku);
            $this->assertSame(mb_strtoupper(mb_substr($product->name, 0, 1)), $product->sku[0]);
        }
        $this->assertFalse(DB::table('order_items')->whereNull('product_sku')->exists());
        $this->assertFalse(DB::table('orders')->whereNull('customer_code')->exists());
        foreach (DB::table('product_units')->get() as $unit) {
            $this->assertSame(0, $unit->price % 50000, 'Prices are whole rupiah (stored in hundredths), rounded to Rp 500.');
            $this->assertGreaterThanOrEqual(1500000, $unit->price);
        }
        $towel = DB::table('product_units')->join('products', 'products.id', '=', 'product_units.product_id')
            ->where('products.sku', 'H0001')->where('unit', 'pcs')->value('price');
        $this->assertTrue($towel >= 2500000 && $towel <= 8500000);

        $this->actingAs($owner);
        $summary = $this->getJson('/api/orders/summary')->assertOk()->json();
        foreach (['pending', 'invoiced', 'partial_paid', 'completed', 'cancelled'] as $state) {
            $this->assertGreaterThan(0, $summary['orders']['counts'][$state], "No {$state} demo orders.");
        }
        $this->assertSame(DemoSeeder::ORDER_COUNT, $summary['orders']['counts']['all']);
        $this->assertGreaterThan(0, $summary['orders']['month']);
        $page = $this->getJson('/api/orders?limit=20')->assertOk()->json();
        $this->assertSame(DemoSeeder::ORDER_COUNT, $page['total']);
        $this->assertCount(20, $page['items']);

        foreach (DB::table('orders')->get() as $order) {
            $total = 0;
            foreach (DB::table('order_items')->where('order_id', $order->id)->get() as $item) {
                $this->assertSame(DB::table('products')->find($item->product_id)->name, $item->product_name);
                $this->assertSame(intdiv($item->quantity * $item->unit_price + 500, 1000), (int) $item->line_total);
                $total += $item->line_total;
            }
            $this->assertSame($total, (int) $order->total);
            $paid = (int) DB::table('invoice_payments')->where('order_id', $order->id)->sum('amount');
            $this->assertLessThanOrEqual((int) $order->total, $paid);
            if (OrderFlow::billed($order->status)) {
                $this->assertSame(sprintf('INV-%06d', $order->id), $order->invoice_number);
                $this->assertNotNull($order->issued_at);
            } else {
                $this->assertNull($order->invoice_number);
                $this->assertSame(0, $paid);
            }
        }

        // Invoiced demo orders are editable by staff; the API keeps whole rupiah.
        $invoiced = DB::table('orders')->where('status', 'invoiced')->first();
        $saved = $this->getJson('/api/orders/'.$invoiced->id)->assertOk()->json();
        $this->assertIsInt($saved['total']);
        $this->putOrder('/api/orders/'.$invoiced->id, ['customerId' => $saved['customerId'], 'items' => $saved['items']])->assertOk();
        $cancelled = DB::table('orders')->where('status', 'cancelled')->first();
        $this->postJson('/api/orders/'.$cancelled->id.'/invoice', ['revision' => $cancelled->revision])->assertConflict();
    }

    public function test_qa_logins_are_created_from_qa_password_and_open_the_right_portals(): void
    {
        putenv('QA_PASSWORD=qa-test-password-123');
        $this->seed(DemoSeeder::class);

        $staff = User::where('username', 'qa.staff')->sole();
        $this->assertFalse($staff->isHotel());
        $this->assertTrue(Hash::check('qa-test-password-123', $staff->password));
        foreach (['qa.hotel.a' => 'QA Test Hotel A', 'qa.hotel.b' => 'QA Test Hotel B'] as $username => $hotel) {
            $user = User::where('username', $username)->sole();
            $this->assertSame($hotel, DB::table('customers')->find($user->customer_id)->name);
        }
        $this->postJson('/api/portal/login', ['username' => 'qa.hotel.a', 'password' => 'qa-test-password-123'])->assertOk();
        $this->getJson('/api/portal/orders?limit=5')->assertOk()->assertJsonPath('limit', 5);
        $this->assertTrue(DB::table('orders')->where('source', 'portal')->exists());
    }

    public function test_default_seeder_adds_demo_data_only_when_asked(): void
    {
        $this->seed();
        $this->assertDatabaseCount('orders', 0);

        putenv('ORDERDESK_DEMO_SEED=true');
        $this->seed();
        $this->assertDatabaseCount('orders', DemoSeeder::ORDER_COUNT);
    }

    public function test_rerunning_preserves_existing_records_and_edited_demo_records_without_duplicates(): void
    {
        $this->seed();
        $this->actingAs(User::where('username', OwnerSeeder::EMAIL)->sole());
        $this->postJson('/api/customers', ['name' => 'Pelanggan lama', 'notes' => 'Simpan ini.'])->assertCreated();
        $this->postJson('/api/products', [
            'name' => 'Produk lama', 'sku' => 'EXISTING-01',
            'units' => [['unit' => 'pcs', 'price' => 7250]],
        ])->assertCreated();

        $this->seed(DemoSeeder::class);

        $customer = DB::table('customers')->where('name', 'Hotel Kenanga Jakarta')->sole();
        $this->putJson('/api/customers/'.$customer->id, ['name' => 'Nama baru', 'notes' => 'Diubah.'])->assertOk();
        $product = DB::table('products')->where('sku', 'H0001')->sole();
        $this->putJson('/api/products/'.$product->id, [
            'name' => 'Handuk diubah', 'sku' => 'EDITED-SAMPLE',
            'units' => [['unit' => 'pcs', 'price' => 70000, 'stock' => 25], ['unit' => 'lusin', 'price' => 760000]],
        ])->assertOk();

        $before = $this->snapshot();
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('products', count(DemoSeeder::PRODUCTS) + 1);
        $this->assertDatabaseCount('customers', count(DemoSeeder::CUSTOMERS) + 1);
        $this->assertDatabaseCount('orders', DemoSeeder::ORDER_COUNT);
    }

    public function test_a_sku_conflict_rolls_back_the_entire_sample_set_without_changing_existing_data(): void
    {
        $this->seed();
        $this->actingAs(User::where('username', OwnerSeeder::EMAIL)->sole());
        $this->postJson('/api/products', [
            'name' => 'Pemilik SKU', 'sku' => 'S0007',
            'units' => [['unit' => 'botol', 'price' => 9900]],
        ])->assertCreated();
        $before = $this->snapshot();

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('A conflicting demo SKU must prevent a partial seed.');
        } catch (QueryException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_demo_data_refuses_to_mix_with_existing_ringgit_data(): void
    {
        $this->seed();
        DB::table('settings')->updateOrInsert(['key' => 'currency'], ['value' => 'MYR']);
        $this->actingAs(User::where('username', OwnerSeeder::EMAIL)->sole());
        $this->postJson('/api/products', ['name' => 'Rice', 'units' => [['unit' => 'kg', 'price' => 9.99]]])->assertCreated();

        $this->expectException(\RuntimeException::class);
        $this->seed(DemoSeeder::class);
    }

    private function snapshot(): array
    {
        $tables = ['users', 'products', 'product_units', 'customers', 'orders', 'order_items', 'order_events', 'invoice_payments', 'customer_prices', 'settings'];
        $result = [];
        foreach ($tables as $table) {
            $query = DB::table($table);
            if ($table === 'order_items') {
                $query->orderBy('order_id')->orderBy('position');
            } elseif ($table === 'customer_prices') {
                $query->orderBy('customer_id')->orderBy('product_unit_id');
            } elseif ($table === 'settings') {
                $query->orderBy('key');
            } else {
                $query->orderBy('id');
            }
            $result[$table] = json_encode($query->get(), JSON_THROW_ON_ERROR);
        }

        return $result;
    }
}
