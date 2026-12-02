<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Round 7: voids, duplicate-submit guard, required revision, login limiter, headers, old codes, filter checks. */
class VoidsAndHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $currency = 'IDR';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Jakarta'));
        Storage::fake('local');
    }

    public function test_a_repeated_payment_submit_is_recorded_once(): void
    {
        [$staff, $order] = $this->invoicedOrder();
        $body = ['amount' => '100000', 'paidOn' => '2026-12-01', 'requestKey' => 'f3b1c2d4-0000-4000-8000-000000000001'];
        $this->actingAs($staff)->postJson("/api/orders/{$order}/payments", $body)->assertCreated();
        $this->postJson("/api/orders/{$order}/payments", $body)->assertOk()->assertJsonPath('duplicate', true)->assertJsonCount(1, 'payments');
        $this->postJson("/api/orders/{$order}/payments", ['requestKey' => 'f3b1c2d4-0000-4000-8000-000000000002'] + $body)->assertCreated();
        $this->assertDatabaseCount('invoice_payments', 2);
        $this->postJson("/api/orders/{$order}/payments", ['requestKey' => 'bad key!'] + $body)->assertStatus(422);
    }

    public function test_a_mistaken_payment_is_voided_with_a_reason_and_stops_counting(): void
    {
        [$staff, $order] = $this->invoicedOrder();
        $this->actingAs($staff);
        $paid = $this->postJson("/api/orders/{$order}/payments", ['amount' => '200000', 'paidOn' => '2026-12-01', 'reference' => 'TYPO'])->assertCreated()->json();
        $payment = $paid['payments'][0]['id'];
        $this->assertSame('partially_paid', $paid['status']);

        $this->postJson("/api/orders/{$order}/payments/{$payment}/void", [])->assertStatus(422);
        $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => '   '])->assertStatus(422);
        $voided = $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => 'Salah ketik nominal'])->assertOk()->json();
        $this->assertSame([0, 250000, 'unpaid'], [$voided['paidTotal'], $voided['balance'], $voided['status']]);
        $this->assertSame(['Salah ketik nominal', 'manager'], [$voided['payments'][0]['voidReason'], $voided['payments'][0]['voidedBy']]);
        $this->assertNotNull($voided['payments'][0]['voidedAt']);
        $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => 'again'])->assertConflict();
        $this->postJson("/api/orders/{$order}/payments/999/void", ['reason' => 'x'])->assertNotFound();
        $this->postJson("/api/orders/{$order}/payments/abc/void", ['reason' => 'x'])->assertStatus(422);

        // The order list, summary and statement ignore the voided payment.
        $this->getJson("/api/orders/{$order}")->assertJsonPath('paidTotal', 0)->assertJsonPath('paymentStatus', 'unpaid');
        $this->getJson('/api/orders?status=partial')->assertJsonCount(0);
        $customer = DB::table('orders')->where('id', $order)->value('customer_id');
        $this->getJson("/api/customers/{$customer}/transactions?month=2026-12")->assertJsonPath('paidTotal', 0)->assertJsonPath('closingBalance', 250000);

        // Correct amount recorded afterwards; history shows both entries.
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '250000', 'paidOn' => '2026-12-01'])->assertCreated()->assertJsonPath('status', 'paid');
        $history = $this->getJson("/api/orders/{$order}/history")->assertOk()->json();
        $this->assertSame(['payment_recorded', 'payment_voided', 'payment_recorded'], array_slice(array_column($history, 'action'), 0, 3));
        $this->assertSame(['Salah ketik nominal', 200000], [$history[1]['changes']['reason'], $history[1]['changes']['amount']]);
    }

    public function test_an_issued_invoice_is_voided_only_without_payments_and_keeps_its_number(): void
    {
        [$staff, $order] = $this->invoicedOrder();
        $this->actingAs($staff);
        $revision = DB::table('orders')->where('id', $order)->value('revision');
        $payment = $this->postJson("/api/orders/{$order}/payments", ['amount' => '1000', 'paidOn' => '2026-12-01'])->json('payments.0.id');

        $this->postJson("/api/orders/{$order}/void", ['revision' => $revision])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/orders/{$order}/void", ['reason' => '  ', 'revision' => $revision])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/orders/{$order}/void", ['reason' => 'Dobel faktur'])->assertStatus(400);
        $this->postJson("/api/orders/{$order}/void", ['reason' => 'Dobel faktur', 'revision' => $revision])->assertConflict();
        $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => 'Ikut dibatalkan'])->assertOk();
        $this->postJson("/api/orders/{$order}/void", ['reason' => 'Dobel faktur', 'revision' => $revision + 99])->assertConflict();

        $voided = $this->postJson("/api/orders/{$order}/void", ['reason' => 'Dobel faktur', 'revision' => $revision])->assertOk()->json();
        $this->assertSame(['cancelled', 'Dobel faktur', 'manager'], [$voided['status'], $voided['voidReason'], $voided['voidedBy']]);
        $this->assertMatchesRegularExpression('/^SL \d{6} \d{4}$/', $voided['invoiceNumber'], 'The voided invoice keeps its number.');
        $this->assertNull($voided['balance']);
        $this->postJson("/api/orders/{$order}/void", ['reason' => 'x', 'revision' => $voided['revision']])->assertConflict();
        $this->postJson("/api/orders/{$order}/payments", ['amount' => '1000', 'paidOn' => '2026-12-01'])->assertConflict();
        $this->assertSame('voided', $this->getJson("/api/orders/{$order}/history")->json('0.action'));
        $this->assertSame(0, $this->getJson('/api/orders/summary')->json('dueTotal') ?? 0);

        $open = $this->postJson('/api/orders', ['customerId' => $this->hotel(), 'items' => [['productId' => $this->productId(), 'unit' => 'pcs', 'quantity' => 1]]])->json();
        $this->postJson("/api/orders/{$open['id']}/void", ['reason' => 'x', 'revision' => $open['revision']])->assertConflict();
    }

    public function test_order_edits_require_the_revision_they_started_from(): void
    {
        [$staff, $order] = $this->invoicedOrder();
        $saved = $this->actingAs($staff)->getJson("/api/orders/{$order}")->json();
        $body = ['customerId' => $saved['customerId'], 'items' => $saved['items']];
        $this->putJson("/api/orders/{$order}", $body)->assertStatus(400)->assertJsonPath('message', 'Order version is required. Reload the order and try again.');
        $this->putJson("/api/orders/{$order}", $body + ['revision' => $saved['revision'] - 1])->assertConflict();
        $this->putJson("/api/orders/{$order}", $body + ['revision' => $saved['revision']])->assertOk();
    }

    public function test_unchanged_lines_keep_their_snapshot_when_an_issued_invoice_is_edited(): void
    {
        [$staff, $order] = $this->invoicedOrder(lines: 2);
        $this->actingAs($staff);
        DB::table('products')->update(['name' => DB::raw("name || ' (baru)'"), 'sku' => DB::raw("'N' || id")]);
        $saved = $this->getJson("/api/orders/{$order}")->json();
        $this->assertSame(['OLD-1', 'OLD-2'], array_column($saved['items'], 'productSku'));

        // Line 1 unchanged, line 2 quantity changed, plus a new line of product 1 in another unit.
        $items = $saved['items'];
        $items[1]['quantity'] = 3;
        $items[] = ['productId' => $items[0]['productId'], 'unit' => 'lusin', 'quantity' => 1];
        $after = $this->putJson("/api/orders/{$order}", ['customerId' => $saved['customerId'], 'revision' => $saved['revision'], 'items' => $items])->assertOk()->json('items');
        $this->assertSame(['OLD-1', 'N'.$items[1]['productId'], 'N'.$items[0]['productId']], array_column($after, 'productSku'));
        $this->assertSame('Produk 1', $after[0]['productName']);
        $this->assertSame('Produk 2 (baru)', $after[1]['productName']);
    }

    public function test_only_failed_sign_ins_count_towards_the_limits(): void
    {
        $this->user('kasir');
        for ($i = 0; $i < 35; $i++) {
            $this->postJson('/api/login', ['username' => 'kasir', 'password' => 'test-only-password'])->assertOk();
            $this->app['auth']->forgetGuards();
            $this->flushSession();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['username' => 'kasir', 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/login', ['username' => 'kasir', 'password' => 'test-only-password'])->assertStatus(429);
    }

    public function test_security_headers_are_sent_and_cross_origin_api_access_is_not_offered(): void
    {
        $dir = public_path('dist');
        File::ensureDirectoryExists($dir);
        $index = $dir.'/index.html';
        $backup = is_file($index) ? File::get($index) : null;
        File::put($index, '<!doctype html><html><head><script>window.x = 1</script></head><body><script type="module" src="/dist/a.js"></script></body></html>');
        try {
            $page = $this->get('/admin/orders')->assertOk();
            $csp = $page->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("'sha256-".base64_encode(hash('sha256', 'window.x = 1', true))."'", $csp);
            $this->assertStringContainsString("frame-ancestors 'self'", $csp);
            $this->assertStringContainsString("object-src 'none'", $csp);
            $page->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'same-origin');
        } finally {
            $backup === null ? File::delete($index) : File::put($index, $backup);
        }
        $api = $this->withHeader('Origin', 'https://evil.example')->getJson('/api/csrf')->assertOk();
        $this->assertFalse($api->headers->has('Access-Control-Allow-Origin'));
        $preflight = $this->call('OPTIONS', '/api/login', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        $this->assertFalse($preflight->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_uploaded_receipts_are_re_encoded_without_appended_data(): void
    {
        [$staff, $order] = $this->invoicedOrder();
        $image = imagecreatetruecolor(4, 3);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        $file = UploadedFile::fake()->createWithContent('receipt.png', $png.'<?php echo "x"; ?>');
        $this->actingAs($staff)->post("/api/orders/{$order}/payments", ['amount' => '1000', 'paidOn' => '2026-12-01', 'receipt' => $file], ['Accept' => 'application/json'])->assertCreated();
        $path = DB::table('invoice_payments')->value('receipt_path');
        $stored = Storage::disk('local')->get($path);
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertSame([4, 3], array_slice(getimagesizefromstring($stored), 0, 2));
    }

    public function test_old_product_codes_are_kept_and_searchable(): void
    {
        [$staff, $order] = $this->invoicedOrder(lines: 2);
        $products = DB::table('products')->orderBy('id')->pluck('id')->all();
        DB::table('products')->where('id', $products[0])->update(['sku' => 'P0001']);
        $migration = require database_path('migrations/2026_12_05_000200_add_product_legacy_sku.php');
        $migration->up();
        $migration->up();
        $this->assertSame('OLD-1', DB::table('products')->where('id', $products[0])->value('legacy_sku'));
        $this->assertNull(DB::table('products')->where('id', $products[1])->value('legacy_sku'), 'code unchanged, nothing to keep');

        $this->actingAs($staff)->getJson('/api/products?q=old-1')->assertJsonCount(1)->assertJsonPath('0.legacySku', 'OLD-1')->assertJsonPath('0.sku', 'P0001');
        $this->getJson('/api/orders?q=old-1')->assertJsonCount(1)->assertJsonPath('0.id', $order);
        $hotel = DB::table('orders')->where('id', $order)->value('customer_id');
        $this->actingAs($this->user('hotel.a', $hotel))->getJson('/api/portal/catalog?q=OLD-1')->assertJsonCount(1, 'products')->assertJsonPath('products.0.legacySku', 'OLD-1');
    }

    public function test_remaining_list_filters_answer_422_for_bad_values(): void
    {
        [$staff, $order] = $this->invoicedOrder();
        $this->actingAs($staff);
        foreach (['/api/orders?customerId=abc', '/api/orders?offset=-1', '/api/orders?sort=nope', '/api/orders?scope=x', '/api/products?active=maybe', '/api/orders?sort[]=newest'] as $url) {
            $this->getJson($url)->assertStatus(422);
        }
        $customer = DB::table('orders')->where('id', $order)->value('customer_id');
        $this->getJson("/api/orders?customerId={$customer}")->assertOk()->assertJsonCount(1);
        $this->getJson('/api/orders?customerId=999')->assertOk()->assertJsonCount(0);
        $this->getJson('/api/orders?sort=oldest')->assertOk();
        $this->getJson('/api/products?active=all')->assertOk();
        $this->actingAs($this->user('hotel.b', $customer));
        $this->getJson('/api/portal/orders?status=zz')->assertStatus(422);
        $this->getJson('/api/portal/orders?status=invoiced')->assertOk()->assertJsonCount(1);
        $this->getJson('/api/portal/transactions?from=bad')->assertStatus(422);
        $this->getJson('/api/portal/transactions?to=2026-12-01')->assertStatus(422);
        $this->getJson('/api/portal/transactions?month=2026-12')->assertOk();
    }

    /** @return array{0: User, 1: int} */
    private function invoicedOrder(int $lines = 1): array
    {
        $staff = User::where('username', 'manager')->first() ?? $this->user('manager');
        $hotel = $this->hotel();
        $items = [];
        for ($i = 1; $i <= $lines; $i++) {
            $id = DB::table('products')->insertGetId(['name' => "Produk {$i}", 'sku' => "OLD-{$i}", 'active' => true]);
            DB::table('product_units')->insert([['product_id' => $id, 'unit' => 'pcs', 'price' => 12500000], ['product_id' => $id, 'unit' => 'lusin', 'price' => 100000000]]);
            $items[] = ['productId' => $id, 'unit' => 'pcs', 'quantity' => 2 / $lines];
        }
        $order = $this->actingAs($staff)->postJson('/api/orders', ['customerId' => $hotel, 'items' => $items])->assertCreated()->json('id');
        $this->post("/api/orders/{$order}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->app['auth']->forgetGuards();

        return [$staff, $order];
    }

    private function productId(): int
    {
        return (int) DB::table('products')->value('id');
    }

    private function hotel(): int
    {
        return DB::table('customers')->insertGetId(['name' => 'QA Hotel '.uniqid(), 'phone' => '', 'notes' => '']);
    }

    private function user(string $name, ?int $hotel = null): User
    {
        $user = new User;
        $user->username = $name;
        $user->password = Hash::make('test-only-password');
        $user->customer_id = $hotel;
        $user->save();

        return $user;
    }
}
