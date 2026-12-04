<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SafetyTest extends TestCase
{
    public function test_the_tests_run_on_the_test_database(): void
    {
        $this->assertSame('scott_shop_test', DB::connection()->getDatabaseName());
    }
}
