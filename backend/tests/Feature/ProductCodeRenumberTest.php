<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ProductCode;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The one-off renumbering of product codes (letter + 4 digits, per letter in id order). */
class ProductCodeRenumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeder_codes_follow_the_renumbering_rule(): void
    {
        $next = [];
        foreach (DemoSeeder::PRODUCTS as [$sku, $name]) {
            $letter = ProductCode::letter($name);
            $next[$letter] = ($next[$letter] ?? 0) + 1;
            $this->assertSame($letter.str_pad((string) $next[$letter], 4, '0', STR_PAD_LEFT), $sku, $name);
        }
    }

    public function test_every_product_is_renumbered_and_only_uninvoiced_order_lines_follow(): void
    {
        $user = new User;
        $user->username = 'manager';
        $user->password = Hash::make('test-only-password');
        $user->save();
        $customer = DB::table('customers')->insertGetId(['name' => 'QA Hotel', 'phone' => '', 'notes' => '']);

        // Old-style codes, a code already in the new format that clashes, an empty code, a non-letter name.
        $ids = [];
        foreach ([['Handuk Mandi', 'HDK-MANDI'], ['Bawang Goreng', 'H0001'], ['handuk Tangan', null], ['Bantal Hotel', 'BTL'], ['7Up Kaleng', ''], ['Écharpe', 'ECH']] as [$name, $sku]) {
            $ids[$name] = DB::table('products')->insertGetId(['name' => $name, 'sku' => $sku, 'active' => true]);
        }
        $order = fn (string $status, ?string $invoice) => DB::table('orders')->insertGetId([
            'customer_id' => $customer, 'customer_name' => 'QA Hotel', 'customer_phone' => '', 'status' => $status, 'notes' => '', 'total' => 100,
            'invoice_number' => $invoice, 'created_at' => now(), 'updated_at' => now(), 'created_by' => $user->id, 'updated_by' => $user->id,
        ]);
        $orders = ['open' => $order('open', null), 'cancelled' => $order('cancelled', null), 'invoiced' => $order('invoiced', 'INV-000001'), 'voided' => $order('cancelled', 'INV-000002')];
        foreach ($orders as $id) {
            DB::table('order_items')->insert(['order_id' => $id, 'position' => 0, 'product_id' => $ids['Handuk Mandi'], 'product_name' => 'Handuk Mandi', 'product_sku' => 'HDK-MANDI', 'unit' => 'pcs', 'quantity' => 100, 'unit_price' => 100, 'line_total' => 100]);
        }

        $migration = require database_path('migrations/2026_12_04_000100_renumber_product_codes.php');
        $migration->up();

        $codes = DB::table('products')->pluck('sku', 'name')->all();
        $this->assertSame(['Handuk Mandi' => 'H0001', 'Bawang Goreng' => 'B0001', 'handuk Tangan' => 'H0002', 'Bantal Hotel' => 'B0002', '7Up Kaleng' => 'X0001', 'Écharpe' => 'E0001'], $codes);

        $sku = fn (string $key) => DB::table('order_items')->where('order_id', $orders[$key])->value('product_sku');
        $this->assertSame('H0001', $sku('open'));
        $this->assertSame('H0001', $sku('cancelled'));
        $this->assertSame('HDK-MANDI', $sku('invoiced'), 'Invoiced orders keep the code they were invoiced with.');
        $this->assertSame('HDK-MANDI', $sku('voided'));

        // Running it again changes nothing.
        $migration->up();
        $this->assertSame($codes, DB::table('products')->pluck('sku', 'name')->all());
    }
}
