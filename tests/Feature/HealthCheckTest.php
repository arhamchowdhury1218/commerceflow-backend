<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/health is what an uptime monitor pings. Deliberately NOT using
 * RefreshDatabase: one test points the app at an unreachable database, and
 * that must not interfere with the transaction handling other tests rely on.
 */
class HealthCheckTest extends TestCase
{
    public function test_reports_ok_when_the_database_answers(): void
    {
        $this->getJson('/api/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_needs_no_login(): void
    {
        // public on purpose - the monitor has no account
        $this->getJson('/api/health')->assertSuccessful();
    }

    public function test_reports_503_without_details_when_the_database_is_down(): void
    {
        config(['database.connections.unreachable' => [
            'driver'   => 'mysql',
            'host'     => '127.0.0.1',
            'port'     => 1,            // nothing listens here: connection refused
            'database' => 'nope',
            'username' => 'nope',
            'password' => 'nope',
        ]]);
        DB::purge('unreachable');
        config(['database.default' => 'unreachable']);

        $response = $this->getJson('/api/health')->assertStatus(503);

        $this->assertSame(['status' => 'database_unavailable'], $response->json());
        // no host, port or driver message leaks to the public
        $this->assertStringNotContainsString('127.0.0.1', $response->getContent());
        $this->assertStringNotContainsString('refused', strtolower($response->getContent()));
    }
}
