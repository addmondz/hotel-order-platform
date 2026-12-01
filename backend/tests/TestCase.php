<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
}
