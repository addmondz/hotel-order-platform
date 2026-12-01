<?php

namespace Tests;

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
