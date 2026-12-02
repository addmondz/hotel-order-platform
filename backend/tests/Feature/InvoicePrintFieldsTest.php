<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Fields the printed invoice (nota) needs: product codes, customer code/address snapshots, seller details, time zone, total cap. */
class InvoicePrintFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $currency = 'IDR';

    public function test_new_products_get_the_next_free_code_for_their_first_letter(): void
    {
        $this->actingAs($this->staff());
        $this->assertSame('B0001', $this->product('Bawang Goreng'));
        $this->assertSame('B0065', $this->product('Bawang Putih', 'B0065'));
        $this->assertSame('B0066', $this->product('bihun jagung'));
        $this->assertSame('D0001', $this->product('Daun Seledri'));
        $this->assertSame('E0001', $this->product('Écharpe'));
        $this->assertSame('X0001', $this->product('7Up Kaleng'));
        $this->assertSame('X0002', $this->product('  ', 'X0002', false));

        // Codes stay unique and editable.
        $this->postJson('/api/products', ['name' => 'Beras', 'sku' => 'B0065', 'units' => [['unit' => 'kg', 'price' => 15000]]])->assertConflict();
        $id = DB::table('products')->where('sku', 'D0001')->value('id');
        $this->putJson("/api/products/{$id}", ['name' => 'Daun Seledri', 'sku' => 'D0224', 'units' => [['unit' => 'ikat', 'price' => 5000]]])
            ->assertOk()->assertJsonPath('sku', 'D0224');
        // Clearing a code gives the product a fresh one.
        $this->putJson("/api/products/{$id}", ['name' => 'Daun Seledri', 'sku' => '', 'units' => [['unit' => 'ikat', 'price' => 5000]]])
            ->assertOk()->assertJsonPath('sku', 'D0225');
        $this->getJson('/api/products?q=d0225')->assertOk()->assertJsonPath('0.sku', 'D0225');
    }

    public function test_orders_snapshot_customer_code_address_and_product_codes(): void
    {
        $this->actingAs($this->staff());
        $hotel = $this->postJson('/api/customers', ['name' => 'Hotel Kenanga', 'phone' => '+62 21 555', 'address' => 'Jl. Cikini Raya No. 58, Jakarta'])
            ->assertCreated()->json();
        $this->assertSame(sprintf('PLG-%04d', $hotel['id']), $hotel['code']);
        $custom = $this->postJson('/api/customers', ['name' => 'Villa Kemuning', 'code' => 'vk-01'])->assertCreated()->json();
        $this->assertSame('VK-01', $custom['code']);
        $this->postJson('/api/customers', ['name' => 'Copy', 'code' => 'VK-01'])->assertConflict();
        $this->getJson('/api/customers?q=vk-01')->assertOk()->assertJsonPath('0.id', $custom['id']);

        $this->product('Bawang Goreng');
        $product = DB::table('products')->where('sku', 'B0001')->value('id');
        $order = $this->postJson('/api/orders', ['customerId' => $hotel['id'], 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 2]]])
            ->assertCreated()->assertJsonPath('customerCode', $hotel['code'])->assertJsonPath('customerAddress', 'Jl. Cikini Raya No. 58, Jakarta')
            ->assertJsonPath('items.0.productSku', 'B0001')->json();

        // Later changes to the product or customer do not rewrite the issued order.
        $this->putJson("/api/products/{$product}", ['name' => 'Bawang Goreng', 'sku' => 'B0999', 'units' => [['unit' => 'kg', 'price' => 30000]]])->assertOk();
        $this->putJson("/api/customers/{$hotel['id']}", ['name' => 'Hotel Kenanga', 'address' => 'Alamat baru'])->assertOk();
        $this->getJson("/api/orders/{$order['id']}")->assertOk()->assertJsonPath('items.0.productSku', 'B0001')
            ->assertJsonPath('customerAddress', 'Jl. Cikini Raya No. 58, Jakarta');

        // The hotel portal sees the same codes and its payments.
        $owner = new User(['username' => 'kenanga', 'email' => 'kenanga@hotel.test', 'password' => 'local-test-only-account']);
        $owner->customer_id = $hotel['id'];
        $owner->save();
        $this->post("/api/orders/{$order['id']}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->postJson("/api/orders/{$order['id']}/payments", ['amount' => '10000', 'paidOn' => now('Asia/Jakarta')->toDateString(), 'reference' => 'BCA 123'])->assertCreated();
        $this->actingAs($owner);
        $this->getJson("/api/portal/invoices/{$order['id']}")->assertOk()->assertJsonPath('customerCode', $hotel['code'])
            ->assertJsonPath('items.0.productSku', 'B0001')->assertJsonPath('payments.0.amount', 10000)
            ->assertJsonPath('payments.0.reference', 'BCA 123')->assertJsonMissingPath('createdBy');
    }

    public function test_line_and_order_totals_are_capped_at_rp_999_999_999_999(): void
    {
        $this->actingAs($this->staff());
        $hotel = DB::table('customers')->insertGetId(['name' => 'Hotel', 'phone' => '', 'notes' => '']);
        $this->product('Bawang Goreng');
        $product = DB::table('products')->where('sku', 'B0001')->value('id');
        $line = fn (float $qty) => ['productId' => $product, 'unit' => 'kg', 'quantity' => $qty, 'unitPrice' => 999999999];

        $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line(1001)]])->assertStatus(422);
        $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line(600), ['unit' => 'pcs'] + $line(600)]])->assertStatus(422);
        $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [$line(1000)]])->assertCreated()->assertJsonPath('total', 999999999000);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_settings_hold_seller_details_and_the_business_time_zone(): void
    {
        $this->actingAs($this->staff());
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('timezone', 'Asia/Jakarta')->assertJsonPath('timezoneLabel', 'WIB')
            ->assertJsonPath('businessName', 'SKT')->assertJsonPath('businessPhone', '3062424 / 082371366667')->assertJsonPath('businessAddress', '');
        // The SKT defaults stay editable; an emptied field stays empty.
        $this->putJson('/api/settings', ['businessPhone' => ''])->assertOk()->assertJsonPath('businessPhone', '')->assertJsonPath('businessName', 'SKT');
        $this->putJson('/api/settings', ['timezone' => 'Asia/Makassar', 'businessName' => ' UD Sumber Rejeki ', 'businessPhone' => '0361 123', 'businessAddress' => "Jl. Raya Kuta 1\r\nBali"])
            ->assertOk()->assertJsonPath('timezone', 'Asia/Makassar')->assertJsonPath('timezoneLabel', 'WITA')
            ->assertJsonPath('businessName', 'UD Sumber Rejeki')->assertJsonPath('businessAddress', "Jl. Raya Kuta 1\nBali");
        $this->putJson('/api/settings', ['timezone' => 'Europe/London'])->assertStatus(400);
        $this->putJson('/api/settings', ['businessName' => str_repeat('a', 121)])->assertStatus(400);

        // The migration fills only missing or empty details: typed details are kept.
        $migration = require database_path('migrations/2026_12_04_000200_set_default_business_details.php');
        $migration->up();
        $this->getJson('/api/settings')->assertJsonPath('businessName', 'UD Sumber Rejeki')->assertJsonPath('businessPhone', '0361 123');
        DB::table('settings')->whereIn('key', ['business_name', 'business_phone'])->update(['value' => '']);
        $migration->up();
        $this->getJson('/api/settings')->assertJsonPath('businessName', 'SKT')->assertJsonPath('businessPhone', '3062424 / 082371366667');
        DB::table('settings')->whereIn('key', ['business_name', 'business_phone', 'business_address'])->delete();
        $this->getJson('/api/settings')->assertJsonPath('businessName', 'SKT')->assertJsonPath('businessAddress', '');

        // Date filters use the chosen zone: 2026-11-01 00:30 WITA is 2026-10-31 16:30 UTC.
        $hotel = DB::table('customers')->insertGetId(['name' => 'Hotel', 'phone' => '', 'notes' => '']);
        $this->product('Bawang Goreng');
        $product = DB::table('products')->where('sku', 'B0001')->value('id');
        $id = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'kg', 'quantity' => 1]]])->assertCreated()->json('id');
        DB::table('orders')->where('id', $id)->update(['created_at' => '2026-10-31 16:30:00']);
        $this->getJson('/api/orders?limit=20&from=2026-11-01&to=2026-11-01')->assertOk()->assertJsonPath('total', 1);
        $this->putJson('/api/settings', ['timezone' => 'Asia/Jakarta'])->assertOk();
        $this->getJson('/api/orders?limit=20&from=2026-11-01&to=2026-11-01')->assertOk()->assertJsonPath('total', 0);
    }

    private function product(string $name, ?string $sku = null, bool $create = true): string
    {
        $body = ['name' => $name, 'units' => [['unit' => 'kg', 'price' => 25000], ['unit' => 'pcs', 'price' => 1000]]];
        if ($sku !== null) {
            $body['sku'] = $sku;
        }
        if (! $create) {
            $this->postJson('/api/products', $body)->assertStatus(400);

            return $sku;
        }

        return $this->postJson('/api/products', $body)->assertCreated()->json('sku');
    }

    private function staff(): User
    {
        $user = new User;
        $user->username = 'manager';
        $user->password = Hash::make('test-only-password');
        $user->save();

        return $user;
    }
}
