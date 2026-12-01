<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Every server message must have an Indonesian translation (R7-L2).
 * 1) Static: each literal message or field label in app/ (__('…'), abort(…, '…'),
 *    field(…, 'Label', …)) is a key in lang/id.json, and every field named in a
 *    $request->validate([...]) call has an Indonesian attribute name.
 * 2) Live: the endpoints QA listed answer in Indonesian under the default locale.
 */
class IndonesianMessagesTest extends TestCase
{
    use RefreshDatabase;

    protected ?string $currency = 'IDR';

    protected string $locale = 'id';

    public function test_every_literal_server_message_has_an_indonesian_translation(): void
    {
        $id = json_decode(File::get(lang_path('id.json')), true, flags: JSON_THROW_ON_ERROR);
        $attributes = (require lang_path('id/validation.php'))['attributes'] ?? [];
        $missing = [];
        $fields = [];
        foreach (File::allFiles(app_path()) as $file) {
            $src = $file->getContents();
            $patterns = [
                "/__\\(\\s*'((?:[^'\\\\]|\\\\.)+)'/",                                  // __('Message')
                "/abort(?:_if|_unless)?\\([^;]*?,\\s*\\d{3}\\s*,\\s*'((?:[^'\\\\]|\\\\.)+)'\\s*\\)/s", // abort_*(cond, 404, 'Message')
                "/\\babort\\(\\s*\\d{3}\\s*,\\s*'((?:[^'\\\\]|\\\\.)+)'/",             // abort(400, 'Message')
                "/->field\\([^;]*?,\\s*'([^']+)'\\s*,\\s*\\d+/",                        // field($v, 'Label', 255)
            ];
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $src, $m);
                foreach ($m[1] as $key) {
                    $key = str_replace("\\'", "'", $key);
                    if (! array_key_exists($key, $id)) {
                        $missing[] = $file->getFilename().': '.$key;
                    }
                }
            }
            preg_match_all('/->validate\\(\\s*\\[(.*?)\\]\\s*[,)]/s', $src, $v);
            foreach ($v[1] as $rules) {
                preg_match_all("/'([A-Za-z]+)'\\s*=>/", $rules, $names);
                array_push($fields, ...$names[1]);
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'Messages without an Indonesian translation in lang/id.json');
        $noName = array_values(array_diff(array_unique($fields), array_keys($attributes)));
        $this->assertSame([], $noName, 'Validated fields without an Indonesian attribute name in lang/id/validation.php');
    }

    public function test_the_endpoints_qa_listed_answer_in_indonesian(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'Asia/Jakarta'));
        $staff = new User;
        $staff->username = 'manager';
        $staff->password = Hash::make('test-only-password');
        $staff->save();
        $hotel = DB::table('customers')->insertGetId(['name' => 'QA Hotel', 'phone' => '', 'notes' => '']);
        $product = DB::table('products')->insertGetId(['name' => 'Produk', 'sku' => 'P0001', 'active' => true]);
        DB::table('product_units')->insert(['product_id' => $product, 'unit' => 'pcs', 'price' => 1000000]);
        $this->actingAs($staff);
        $order = $this->postJson('/api/orders', ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 1]]])->assertCreated()->json('id');

        $checks = [];
        $checks['open order void'] = $this->postJson("/api/orders/{$order}/void", ['reason' => 'x', 'revision' => 1])->assertConflict()->json('message');
        $this->post("/api/orders/{$order}/invoice", [], ['Accept' => 'application/json'])->assertOk();
        $revision = (int) DB::table('orders')->where('id', $order)->value('revision');
        $checks['sort'] = $this->getJson('/api/orders?sort=sideways')->assertStatus(422)->json('message');
        $checks['scope'] = $this->getJson('/api/orders?scope=weird')->assertStatus(422)->json('message');
        $checks['active'] = $this->getJson('/api/products?active=maybe')->assertStatus(422)->json('message');
        $checks['revision'] = $this->putJson("/api/orders/{$order}", ['customerId' => $hotel, 'items' => [['productId' => $product, 'unit' => 'pcs', 'quantity' => 2]]])->assertStatus(400)->json('message');
        $checks['invoice void, no reason'] = $this->postJson("/api/orders/{$order}/void", ['revision' => $revision])->assertStatus(422)->json('errors.reason.0');
        $payment = $this->postJson("/api/orders/{$order}/payments", ['amount' => '1000', 'paidOn' => '2026-12-01'])->assertCreated()->json('payments.0.id');
        $checks['invoice void with payments'] = $this->postJson("/api/orders/{$order}/void", ['reason' => 'x', 'revision' => $revision])->assertConflict()->json('message');
        $checks['payment void, no reason'] = $this->postJson("/api/orders/{$order}/payments/{$payment}/void", [])->assertStatus(422)->json('errors.reason.0');
        $checks['payment void, reason not text'] = $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => ['a']])->assertStatus(422)->json('errors.reason.0');
        $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => 'salah'])->assertOk();
        $checks['payment voided twice'] = $this->postJson("/api/orders/{$order}/payments/{$payment}/void", ['reason' => 'lagi'])->assertConflict()->json('message');
        $this->app['auth']->forgetGuards();
        $checks['anonymous'] = $this->getJson('/api/orders')->assertUnauthorized()->json('message');

        $english = '/\b(must|Enter|Reason|This|Only|Order version|voided|Unauthenticated|required|field)\b/';
        $untranslated = array_filter($checks, fn ($message) => ! is_string($message) || $message === '' || preg_match($english, $message));
        $this->assertSame([], $untranslated, 'English messages under the Indonesian locale');
        $this->assertSame('Alasan harus berupa teks.', $checks['payment void, reason not text']);
    }
}
