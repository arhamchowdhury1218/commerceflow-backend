<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeploymentSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeding_the_database_creates_no_accounts(): void
    {
        // Hosts may run `db:seed` on every deploy; it must never create a login
        $this->seed();
        $this->seed(); // and running it repeatedly must be harmless

        $this->assertSame(0, User::count());
    }

    public function test_health_check_endpoint_answers_without_logging_in(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_deploy_config_does_not_use_the_php_dev_server_or_the_retired_builder(): void
    {
        // The old setup started `php -S` (a single-threaded dev server) on the retired
        // Nixpacks builder. Facebook sends webhooks concurrently, so that must not return.
        foreach (['railway.json', 'nixpacks.toml'] as $file) {
            $this->assertFileDoesNotExist(base_path($file), "{$file} is obsolete - see DEPLOY.md");
        }
    }

    public function test_composer_declares_the_php_extensions_the_app_needs(): void
    {
        // Railpack installs extensions from composer.json "ext-*" requirements only;
        // without pdo_mysql the deployed app cannot reach MySQL at all.
        $require = json_decode(file_get_contents(base_path('composer.json')), true)['require'];

        foreach (['ext-pdo_mysql', 'ext-mbstring', 'ext-curl', 'ext-openssl', 'ext-fileinfo', 'ext-tokenizer', 'ext-xml', 'ext-ctype'] as $ext) {
            $this->assertArrayHasKey($ext, $require, "{$ext} must be required in composer.json");
        }
    }
}
