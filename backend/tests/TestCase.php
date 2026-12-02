<?php

namespace Tests;

use App\Support\Money;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /** Business currency for the test. Older suites were written in MYR (sen); new ones use IDR. */
    protected ?string $currency = 'MYR';

    /** Language for server messages in the test. */
    protected string $locale = 'en';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('X-Locale', $this->locale);
        if ($this->currency !== null && Schema::hasTable('settings')) {
            DB::table('settings')->updateOrInsert(['key' => 'currency'], ['value' => $this->currency]);
        }
    }

    /**
     * Older suites were written when staff orders took the catalogue price for a blank
     * price. Since round 9 staff type every price; these suites stand in for that by
     * sending the catalogue price (hotel price, else base price) for lines without one.
     * Suites about the new flow set this to false.
     */
    protected bool $staffTypesCatalogPrices = true;

    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $path = (string) parse_url((string) $uri, PHP_URL_PATH);
        if ($this->staffTypesCatalogPrices && in_array(strtoupper($method), ['POST', 'PUT'], true)
            && preg_match('#^/api/orders(/\d+)?$#', $path) && is_array($data['items'] ?? null) && is_numeric($data['customerId'] ?? null)) {
            foreach ($data['items'] as $i => $item) {
                if (is_array($item) && ! array_key_exists('unitPrice', $item) && is_numeric($item['productId'] ?? null) && is_string($item['unit'] ?? null)) {
                    $unit = DB::table('product_units')->where('product_id', $item['productId'])->where('unit', mb_strtolower($item['unit']))->first();
                    if ($unit) {
                        $price = DB::table('customer_prices')->where('customer_id', $data['customerId'])->where('product_unit_id', $unit->id)->value('price') ?? $unit->price;
                        $data['items'][$i]['unitPrice'] = Money::out((int) $price);
                    }
                }
            }
        }

        return parent::json($method, $uri, $data, $headers, $options);
    }

    /** PUT an order edit with the order's current revision, as the app does (the API requires it). */
    protected function putOrder(string $uri, array $data): TestResponse
    {
        if (! array_key_exists('revision', $data)) {
            $id = (int) basename((string) parse_url($uri, PHP_URL_PATH));
            $data['revision'] = (int) DB::table('orders')->where('id', $id)->value('revision');
        }

        return $this->putJson($uri, $data);
    }
}
