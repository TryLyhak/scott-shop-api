<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

// Settings that protect the shop once it runs on a real server.
class ProductionSafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A route that crashes, with a "secret" inside the error, to see what a visitor gets back
        Route::get('/api/v1/test-crash', function () {
            throw new RuntimeException('SQLSTATE secret detail in /var/www/app/Secret.php');
        });
    }

    public function test_with_debug_off_a_crash_shows_no_details(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/v1/test-crash');

        $response->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        $this->assertStringNotContainsString('secret', $response->getContent());
    }

    public function test_a_crash_is_json_even_without_an_accept_header(): void
    {
        config(['app.debug' => false]);

        $response = $this->get('/api/v1/test-crash');

        $response->assertStatus(500)->assertHeader('Content-Type', 'application/json');
    }

    public function test_cors_allows_only_the_configured_shop_address(): void
    {
        config(['cors.allowed_origins' => ['https://shop.example.com', 'https://www.shop.example.com']]);

        $this->getJson('/api/v1/categories', ['Origin' => 'https://www.shop.example.com'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://www.shop.example.com');

        // Another website is never named as allowed, so the browser blocks it from reading the answer
        $evil = $this->getJson('/api/v1/categories', ['Origin' => 'https://evil.example.net']);
        $this->assertNotEquals('https://evil.example.net', $evil->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotEquals('*', $evil->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cors_is_never_a_wildcard_by_default(): void
    {
        $this->assertNotContains('*', config('cors.allowed_origins'));
    }
}
