<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     *
     * The home page reads app_settings. The migrations are PostgreSQL-only, so the
     * default in-memory SQLite test database has no tables. Run this test against the
     * separate test database: PD_DB_TEST_DATABASE=pocket-dev-test vendor/bin/phpunit
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('Needs the PostgreSQL test database (PD_DB_TEST_DATABASE=pocket-dev-test).');
        }

        $response = $this->get('/');

        $response->assertStatus(200);
    }
}
