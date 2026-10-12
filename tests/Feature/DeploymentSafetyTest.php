<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class DeploymentSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function file(string $path): string
    {
        return file_get_contents(base_path($path));
    }

    // ── Things a host might run on every deploy ─────────────────────────────

    public function test_seeding_the_database_creates_no_accounts(): void
    {
        // Hosts may run `db:seed` on every deploy; it must never create a login
        $this->seed();
        $this->seed(); // and running it repeatedly must be harmless

        $this->assertSame(0, User::count());
    }

    public function test_laravels_built_in_health_route_answers_without_logging_in(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_composer_declares_the_php_extensions_the_app_needs(): void
    {
        // Hosts install extensions from composer.json "ext-*" requirements;
        // without pdo_mysql the deployed app cannot reach MySQL at all.
        $require = json_decode($this->file('composer.json'), true)['require'];

        foreach (['ext-pdo_mysql', 'ext-mbstring', 'ext-curl', 'ext-openssl', 'ext-fileinfo', 'ext-tokenizer', 'ext-xml', 'ext-ctype'] as $ext) {
            $this->assertArrayHasKey($ext, $require, "{$ext} must be required in composer.json");
        }
    }

    // ── The Docker / Render deployment ──────────────────────────────────────

    public function test_old_railway_and_nixpacks_config_stays_gone(): void
    {
        // They pinned a retired builder and started `php -S` (single-threaded dev server)
        foreach (['railway.json', 'nixpacks.toml'] as $file) {
            $this->assertFileDoesNotExist(base_path($file), "{$file} is obsolete - see DEPLOY.md");
        }
    }

    public function test_the_docker_image_never_contains_the_env_file_or_local_dependencies(): void
    {
        $dockerfile   = $this->file('Dockerfile');
        $dockerignore = array_map('trim', explode("\n", $this->file('.dockerignore')));

        $this->assertDoesNotMatchRegularExpression('/^\s*(COPY|ADD)\s+.*\.env\b(?!\.example)/mi', $dockerfile);
        foreach (['.env', '.env.*', 'vendor', '.git'] as $mustIgnore) {
            $this->assertContains($mustIgnore, $dockerignore, "{$mustIgnore} must be in .dockerignore");
        }
    }

    public function test_container_start_script_is_safe_for_every_boot(): void
    {
        $script = $this->file('docker/start.sh');

        // Linux scripts with Windows line endings fail with "bad interpreter"
        $this->assertStringNotContainsString("\r", $script, 'docker/start.sh must use LF line endings');
        $this->assertStringStartsWith('#!/bin/sh', $script);

        // Refuses to run without the encryption key, runs migrations, serves with Apache
        $this->assertStringContainsString('APP_KEY', $script);
        $this->assertStringContainsString('php artisan migrate --force', $script);
        $this->assertStringContainsString('exec apache2-foreground', $script);

        // Must not seed (would create accounts) or use the single-threaded dev server
        $this->assertStringNotContainsString('db:seed', $script);
        $this->assertStringNotContainsString('--seed', $script);
        $this->assertStringNotContainsString('php -S', $script);
        $this->assertStringNotContainsString('artisan serve', $script);
    }

    public function test_apache_listens_on_the_port_the_host_provides(): void
    {
        $this->assertStringContainsString('${PORT}', $this->file('docker/ports.conf'));
        $this->assertStringContainsString('${PORT}', $this->file('docker/vhost.conf'));
        $this->assertStringContainsString('/public', $this->file('docker/vhost.conf'));
    }

    public function test_render_blueprint_is_free_plan_with_a_health_check_and_no_secrets_inline(): void
    {
        $blueprint = Yaml::parse($this->file('render.yaml'));
        $service   = $blueprint['services'][0];

        $this->assertSame('docker', $service['runtime']);
        $this->assertSame('free', $service['plan']);
        $this->assertSame('/up', $service['healthCheckPath']);

        $secretish = '/KEY|SECRET|PASSWORD|TOKEN|_PEM|DB_HOST|DB_USERNAME/';
        foreach ($service['envVars'] as $var) {
            if (preg_match($secretish, $var['key']) && ! in_array($var['key'], ['MAIL_FROM_NAME'], true)) {
                $this->assertArrayNotHasKey('value', $var, "{$var['key']} must not have its value written in render.yaml");
                $this->assertFalse($var['sync'] ?? true, "{$var['key']} should be sync: false (asked for in the dashboard)");
            }
        }
    }

    public function test_every_variable_in_the_render_blueprint_is_documented_in_env_example(): void
    {
        preg_match_all('/^\s*#?\s*([A-Z][A-Z0-9_]*)=/m', $this->file('.env.example'), $m);
        $documented = array_unique($m[1]);

        $blueprint = Yaml::parse($this->file('render.yaml'));
        foreach ($blueprint['services'][0]['envVars'] as $var) {
            $this->assertContains($var['key'], $documented, "{$var['key']} is set in render.yaml but missing from .env.example");
        }
    }
}
