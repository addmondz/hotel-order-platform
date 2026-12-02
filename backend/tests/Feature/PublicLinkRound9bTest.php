<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottlePublicLink;
use App\Models\User;
use App\Support\PublicThrottle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Round 9b (FEB's QA): the public packing pages are rate limited with exact shared counters
 * (per IP + token, and per IP for unknown tokens), stateless (no cookies), links expire after
 * 14 days or when the order is closed, and the public JSON carries only what packing needs.
 * Also: hotel order and catalog endpoints never return prices or payment amounts.
 */
class PublicLinkRound9bTest extends TestCase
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

    public function test_the_counter_is_exact_and_shared_through_the_database(): void
    {
        // One upsert per hit: the count never skips or restarts inside a window, and the window restarts after it ends.
        foreach (range(1, 120) as $n) {
            $this->assertSame($n, PublicThrottle::hit('test|bucket', 60)[0]);
        }
        $this->assertSame(1, DB::table('public_throttle')->where('bucket', sha1('test|bucket'))->count());
        $this->assertSame(120, PublicThrottle::peek('test|bucket'));
        $this->travel(61)->seconds();
        $this->assertSame(0, PublicThrottle::peek('test|bucket'));
        $this->assertSame(1, PublicThrottle::hit('test|bucket', 60)[0]);
    }

    public function test_reading_a_link_is_limited_per_ip_and_token_and_never_sets_cookies(): void
    {
        $a = $this->openOrder()['token'];
        $b = $this->openOrder()['token'];
        $this->app['auth']->forgetGuards();
        auth()->logout();
        foreach (range(1, 60) as $n) {
            $res = $this->getJson("/api/public/orders/{$a}")->assertOk()->assertHeader('X-RateLimit-Limit', '60')->assertHeader('X-RateLimit-Remaining', (string) (60 - $n));
            $this->assertSame([], $res->headers->getCookies(), 'No session or XSRF cookie on /api/public/*.');
        }
        $this->getJson("/api/public/orders/{$a}")->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('message', 'Too many requests. Try again in a minute.');
        $this->withHeaders(['X-Locale' => 'id'])->getJson("/api/public/orders/{$a}")->assertStatus(429)->assertJsonPath('message', 'Terlalu banyak permintaan. Coba lagi sebentar lagi.');
        // Another token from the same IP has its own bucket; the page route too.
        $this->getJson("/api/public/orders/{$b}")->assertOk();
        $page = $this->get("/o/{$a}")->assertOk();
        $this->assertSame([], $page->headers->getCookies(), 'No cookie on /o/*.');
        // A different IP is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson("/api/public/orders/{$a}")->assertOk();
    }

    public function test_one_token_is_also_limited_across_many_ips(): void
    {
        $a = $this->openOrder()['token'];
        $this->app['auth']->forgetGuards();
        auth()->logout();
        // A client rotating its source IP stays under 60 per IP but not under the per-token cap.
        $codes = [];
        foreach (range(1, 40) as $n) {
            foreach (range(1, 4) as $ip) {
                $codes[] = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$ip])->getJson("/api/public/orders/{$a}")->getStatusCode();
            }
        }
        $this->assertSame(ThrottlePublicLink::TOKEN_LIMIT, count(array_filter($codes, fn ($c) => $c === 200)));
        $this->assertSame(160 - ThrottlePublicLink::TOKEN_LIMIT, count(array_filter($codes, fn ($c) => $c === 429)));
    }

    public function test_ticking_is_limited_more_tightly_and_needs_no_csrf_or_session(): void
    {
        $o = $this->openOrder();
        $this->app['auth']->forgetGuards();
        auth()->logout();
        foreach (range(1, 30) as $n) {
            $res = $this->postJson("/api/public/orders/{$o['token']}/items/0/pack", $this->tick($n % 2 === 1))->assertOk();
            $this->assertSame([], $res->headers->getCookies());
        }
        $this->postJson("/api/public/orders/{$o['token']}/items/0/pack", $this->tick(true))->assertStatus(429);
    }

    public function test_unknown_tokens_are_limited_per_ip_and_lock_that_ip_out_for_a_while(): void
    {
        $token = $this->openOrder()['token'];
        $this->app['auth']->forgetGuards();
        auth()->logout();
        foreach (range(1, ThrottlePublicLink::MISSES) as $n) {
            $this->getJson('/api/public/orders/'.sprintf('zzzzzz%02d', $n))->assertNotFound();
        }
        // Ten misses from one IP: further unknown tokens are 429, but a valid token is not blocked.
        $this->getJson('/api/public/orders/zzzzzz99')->assertStatus(429)->assertJsonPath('message', 'Too many requests. Try again in a minute.');
        $this->getJson("/api/public/orders/{$token}")->assertOk();
        $this->get("/o/{$token}")->assertOk();
        $this->withHeaders(['X-Locale' => 'id'])->get('/o/zzzzzz99')->assertStatus(429)
            ->assertSee('Tautan tidak aktif', false)
            ->assertSee('Terlalu banyak permintaan, coba lagi sebentar', false)
            ->assertSee('<h1>', false);
        // Another IP can still request an unknown token.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->getJson('/api/public/orders/zzzzzz99')->assertNotFound();
        $this->travel(ThrottlePublicLink::MISS_WINDOW + 1)->seconds();
        $this->getJson('/api/public/orders/zzzzzz99')->assertNotFound();
    }

    public function test_a_closed_or_expired_link_answers_410_and_a_new_link_lives_14_days(): void
    {
        $o = $this->openOrder();
        $this->assertEqualsWithDelta(14 * 86400, CarbonImmutable::parse($o['expiresAt'])->diffInSeconds(now('UTC'), true), 5);
        $id = $o['id'];
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->getJson("/api/public/orders/{$o['token']}")->assertOk();

        // 14 days later the link has expired.
        $this->travel(14)->days();
        $this->travel(1)->minutes();
        $this->withHeaders(['X-Locale' => 'id'])->getJson("/api/public/orders/{$o['token']}")->assertStatus(410)->assertJsonPath('message', 'Tautan daftar kemas ini tidak aktif.');
        $this->postJson("/api/public/orders/{$o['token']}/items/0/pack", $this->tick(true))->assertStatus(410);
        $this->actingAs($this->staff);
        $this->getJson("/api/orders/{$id}/packing-link")->assertOk()->assertJsonPath('active', false)->assertJsonPath('expired', true)->assertJsonPath('token', null);
        $this->getJson("/api/orders/{$id}")->assertJsonPath('shareToken', null);
        // "Create link" on an expired link issues a new token and a fresh 14 days; the old token stays dead.
        $new = $this->postJson("/api/orders/{$id}/packing-link")->assertCreated()->assertJsonPath('active', true)->json();
        $this->assertNotSame($o['token'], $new['token']);
        $this->assertEqualsWithDelta(14 * 86400, CarbonImmutable::parse($new['expiresAt'])->diffInSeconds(now('UTC'), true), 5);
        // Rotate renews the 14 days of a live link.
        $this->travel(10)->days();
        $rot = $this->deleteJson("/api/orders/{$id}/packing-link?rotate=1")->assertOk()->json();
        $this->assertEqualsWithDelta(14 * 86400, CarbonImmutable::parse($rot['expiresAt'])->diffInSeconds(now('UTC'), true), 5);
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->getJson("/api/public/orders/{$rot['token']}")->assertOk();
        $this->getJson("/api/public/orders/{$new['token']}")->assertNotFound();
        $this->getJson("/api/public/orders/{$o['token']}")->assertNotFound(); // replaced by the new token
    }

    public function test_links_die_when_the_order_is_completed_refunded_or_cancelled(): void
    {
        foreach (['completed', 'refunded', 'cancelled'] as $status) {
            $o = $this->openOrder();
            $this->app['auth']->forgetGuards();
            auth()->logout();
            $this->getJson("/api/public/orders/{$o['token']}")->assertOk();
            DB::table('orders')->where('id', $o['id'])->update(['status' => $status]);
            $this->getJson("/api/public/orders/{$o['token']}")->assertStatus(410);
            $this->postJson("/api/public/orders/{$o['token']}/items/0/pack", $this->tick(true))->assertStatus(410);
            $this->actingAs($this->staff);
            $this->getJson("/api/orders/{$o['id']}/packing-link")->assertOk()->assertJsonPath('active', false)->assertJsonPath('closed', true);
            $this->postJson("/api/orders/{$o['id']}/packing-link")->assertStatus(409);
        }
        // A shipped order is still active but read only.
        $o = $this->openOrder();
        DB::table('orders')->where('id', $o['id'])->update(['status' => 'shipped']);
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->getJson("/api/public/orders/{$o['token']}")->assertOk()->assertJsonPath('readOnly', true);
    }

    public function test_the_public_json_has_only_what_packing_needs(): void
    {
        $o = $this->openOrder();
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $json = $this->getJson("/api/public/orders/{$o['token']}")->assertOk()->json();
        $this->assertSame(['code', 'hotel', 'items', 'readOnly'], collect(array_keys($json))->sort()->values()->all());
        $this->assertSame(['packed', 'position', 'productName', 'quantity', 'sku', 'unit'], collect(array_keys($json['items'][0]))->sort()->values()->all());
        $this->assertSame('#'.sprintf('%04d', $o['id']), $json['code']);
        $this->assertStringNotContainsString('status', json_encode($json));
        $this->assertStringNotContainsString('productId', json_encode($json));
    }

    public function test_hotel_order_and_catalog_endpoints_never_return_prices_or_payment_amounts(): void
    {
        $owner = $this->user('hotelwtc', $this->hotel);
        $this->actingAs($owner);
        $line = ['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2];
        $ids = [];
        $created = $this->postJson('/api/portal/orders', ['items' => [$line + ['unitPrice' => 1, 'lineTotal' => 1]], 'total' => 5])->assertCreated();
        $this->assertNoMoney($created->json(), 'POST /portal/orders');
        $ids['pending'] = $created->json('id');
        $this->assertNoMoney($this->getJson('/api/portal/catalog?limit=50')->assertOk()->json(), 'GET /portal/catalog');
        $this->assertNoMoney($this->getJson('/api/portal/catalog?limit=50&frequent=1')->assertOk()->json(), 'GET /portal/catalog?frequent');

        // Walk one order through every status with prices and payments behind it.
        $this->actingAs($this->staff);
        $id = $ids['pending'];
        $this->putOrder("/api/orders/{$id}", ['customerId' => $this->hotel, 'items' => [$line + ['unitPrice' => 50000]]])->assertOk();
        $this->post("/api/orders/{$id}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $this->post("/api/orders/{$id}/ship", [], ['Accept' => 'application/json'])->assertOk();
        $this->postJson("/api/orders/{$id}/payments", ['amount' => '40000', 'paidOn' => '2025-03-14', 'reference' => 'BCA 1'])->assertCreated();
        $this->getJson("/api/orders/{$id}")->assertJsonPath('status', 'partial_paid');
        $this->actingAs($owner);
        $this->assertNoMoney($this->getJson("/api/portal/orders/{$id}")->assertOk()->json(), 'GET /portal/orders/{id} partial_paid');
        $this->assertNoMoney($this->getJson('/api/portal/orders?limit=50')->assertOk()->json(), 'GET /portal/orders');
        foreach (['pending', 'processing', 'shipped', 'completed', 'cancelled'] as $group) {
            $this->assertNoMoney($this->getJson("/api/portal/orders?limit=50&group={$group}")->assertOk()->json(), "GET /portal/orders?group={$group}");
        }
        $this->actingAs($this->staff);
        $this->postJson("/api/orders/{$id}/payments", ['amount' => '60000', 'paidOn' => '2025-03-14'])->assertCreated();
        $this->actingAs($owner);
        $this->assertNoMoney($this->getJson("/api/portal/orders/{$id}")->assertOk()->json(), 'GET /portal/orders/{id} completed');
        $this->actingAs($this->staff);
        $this->post("/api/orders/{$id}/refund", [], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($owner);
        $this->assertNoMoney($this->getJson("/api/portal/orders/{$id}")->assertOk()->json(), 'GET /portal/orders/{id} refunded');
        // A hotel edit (PUT) answers without money too.
        $second = $this->postJson('/api/portal/orders', ['items' => [$line]])->assertCreated()->json();
        $edited = $this->putJson("/api/portal/orders/{$second['id']}", ['items' => [['quantity' => 3] + $line], 'revision' => $second['revision']])->assertOk();
        $this->assertNoMoney($edited->json(), 'PUT /portal/orders/{id}');

        // The only exceptions: invoices (amounts), the outstanding strip and the statement.
        $this->getJson("/api/portal/invoices/{$id}")->assertOk()->assertJsonPath('total', 100000)->assertJsonPath('items.0.unitPrice', 50000);
        $this->getJson('/api/portal/invoices?limit=10')->assertOk()->assertJsonPath('items.0.total', 100000);
        $this->getJson('/api/portal/summary')->assertOk()->assertJsonStructure(['outstanding', 'outstandingCount']);
    }

    /** Fails when any key anywhere in the payload is a price, total, amount, balance or payment. */
    private function assertNoMoney(mixed $data, string $where, string $path = ''): void
    {
        if (! is_array($data)) {
            return;
        }
        foreach ($data as $key => $value) {
            // A list's own `total` is its row count (pagination), not an amount.
            $paging = $path === '' && $key === 'total' && (isset($data['items']) || isset($data['products']));
            if (is_string($key) && ! $paging) {
                $this->assertDoesNotMatchRegularExpression('/price|total|amount|balance|outstanding|overpaid|paidon|^payments$|^paid$/i', $key, "{$where} returns money at {$path}{$key}");
            }
            $this->assertNoMoney($value, $where, $path.$key.'.');
        }
    }

    /** @return array{id:int,token:string,expiresAt:string} */
    private function openOrder(): array
    {
        $this->actingAs($this->staff);
        $id = $this->postJson('/api/orders', ['customerId' => $this->hotel, 'items' => [['productId' => $this->product, 'unit' => 'dus', 'quantity' => 2]]])->assertCreated()->json('id');
        $link = $this->getJson("/api/orders/{$id}/packing-link")->assertOk()->assertJsonPath('active', true)->json();

        return ['id' => $id, 'token' => $link['token'], 'expiresAt' => $link['expiresAt']];
    }

    private function tick(bool $packed): array
    {
        return ['packed' => $packed, 'productName' => 'Air mineral', 'unit' => 'dus', 'quantity' => 2];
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
