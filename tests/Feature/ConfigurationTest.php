<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Notification;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class ConfigurationTest extends TestCase
{
    use RefreshDatabase;

    // ── .env.example stays complete ─────────────────────────────────────────

    /** Variables the code reads that CommerceFlow deliberately doesn't document. */
    private const NOT_NEEDED = [
        // services.php keeps Laravel's stock mail/AWS/Slack entries; the app uses none of them
        'POSTMARK_API_KEY', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION',
        'SLACK_BOT_USER_OAUTH_TOKEN', 'SLACK_BOT_USER_DEFAULT_CHANNEL',
        // framework locale / maintenance-mode plumbing with sensible defaults
        'APP_LOCALE', 'APP_FALLBACK_LOCALE', 'APP_FAKER_LOCALE',
        'APP_MAINTENANCE_DRIVER', 'APP_MAINTENANCE_STORE',
    ];

    private function envKeysRead(): array
    {
        $files = [
            base_path('config/app.php'),
            base_path('config/cors.php'),
            base_path('config/services.php'),
        ];

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        $keys = [];
        foreach ($files as $file) {
            preg_match_all("/env\(\s*'([A-Z][A-Z0-9_]*)'/", file_get_contents($file), $m);
            $keys = array_merge($keys, $m[1]);
        }

        return array_values(array_unique($keys));
    }

    private function envExampleKeys(): array
    {
        // Counts both active lines (KEY=) and commented-out optional ones (# KEY=)
        preg_match_all('/^\s*#?\s*([A-Z][A-Z0-9_]*)=/m', file_get_contents(base_path('.env.example')), $m);

        return array_values(array_unique($m[1]));
    }

    public function test_env_example_lists_every_variable_the_app_reads(): void
    {
        $missing = array_values(array_diff(
            $this->envKeysRead(),
            $this->envExampleKeys(),
            self::NOT_NEEDED
        ));

        $this->assertSame(
            [],
            $missing,
            'These variables are read by the code but missing from .env.example: ' . implode(', ', $missing)
            . ' (add them, or add to NOT_NEEDED if the app truly does not use them)'
        );
    }

    public function test_the_variables_the_app_cannot_run_without_are_documented(): void
    {
        $documented = $this->envExampleKeys();

        foreach ([
            'APP_KEY', 'APP_URL', 'FRONTEND_URL', 'DB_CONNECTION', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME',
            'DB_PASSWORD', 'CACHE_STORE', 'SESSION_DRIVER', 'FACEBOOK_VERIFY_TOKEN', 'FACEBOOK_APP_SECRET',
            'CLOUDINARY_CLOUD_NAME', 'CLOUDINARY_API_KEY', 'CLOUDINARY_API_SECRET', 'MAIL_MAILER',
            'MAIL_FROM_ADDRESS', 'CORS_ALLOWED_ORIGINS', 'RESEND_API_KEY',
            // read by config/database.php and docker/start.sh (managed MySQL needs TLS)
            'MYSQL_ATTR_SSL_CA', 'DB_SSL_CA_PEM',
        ] as $key) {
            $this->assertContains($key, $documented, "{$key} should be in .env.example");
        }
    }

    public function test_env_example_does_not_ship_secrets_or_old_shared_courier_keys_as_active_values(): void
    {
        $text = file_get_contents(base_path('.env.example'));

        // Courier credentials are per-seller now: any STEADFAST_/PATHAO_/REDX_ line
        // must stay commented out (only the one-off import command reads them)
        $this->assertDoesNotMatchRegularExpression('/^(STEADFAST|PATHAO|REDX)_[A-Z_]+=/m', $text);

        // No real-looking key material
        $this->assertDoesNotMatchRegularExpression('/^APP_KEY=base64:/m', $text);
        $this->assertDoesNotMatchRegularExpression('/\bEAA[A-Za-z0-9]{20,}/', $text);
    }

    // ── CORS origins come from the environment ──────────────────────────────

    private function corsConfigWith(array $env): array
    {
        $repo = Env::getRepository();
        foreach ($env as $k => $v) {
            $repo->set($k, $v);
        }

        try {
            return require config_path('cors.php');
        } finally {
            foreach (array_keys($env) as $k) {
                $repo->clear($k);
            }
        }
    }

    public function test_cors_origins_keep_their_defaults_when_not_configured(): void
    {
        $cors = $this->corsConfigWith([]);

        $this->assertContains('http://localhost:5173', $cors['allowed_origins']);
        $this->assertContains('https://commerceflow-frontend.vercel.app', $cors['allowed_origins']);
        $this->assertNotEmpty($cors['allowed_origins_patterns']);
    }

    public function test_cors_origins_can_be_set_from_the_environment(): void
    {
        $cors = $this->corsConfigWith([
            'CORS_ALLOWED_ORIGINS'         => ' https://shop.example.com , ,https://admin.example.com ',
            'CORS_ALLOWED_ORIGIN_PATTERNS' => '',
        ]);

        // Replaces the defaults, trims spaces, drops blanks; empty patterns = none
        $this->assertSame(['https://shop.example.com', 'https://admin.example.com'], $cors['allowed_origins']);
        $this->assertSame([], $cors['allowed_origins_patterns']);
    }

    public function test_the_api_answers_preflight_only_for_allowed_origins(): void
    {
        // Two origins: with exactly one, the CORS library always answers with that one
        // origin whoever asks (browsers then reject the mismatch), which would hide the check.
        config([
            'cors.allowed_origins'          => ['https://shop.example.com', 'https://admin.example.com'],
            'cors.allowed_origins_patterns' => [],
        ]);

        $preflight = fn(string $origin) => $this->call('OPTIONS', '/api/login', [], [], [], [
            'HTTP_ORIGIN'                         => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD'  => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
        ]);

        $preflight('https://shop.example.com')
            ->assertHeader('Access-Control-Allow-Origin', 'https://shop.example.com');

        $this->assertFalse($preflight('https://evil.example.net')->headers->has('Access-Control-Allow-Origin'));
    }

    // ── Password-reset links use FRONTEND_URL ───────────────────────────────

    public function test_password_reset_email_links_to_the_configured_frontend(): void
    {
        config(['app.frontend_url' => 'https://shop.example.com']);
        Notification::fake();
        $user = User::factory()->create();

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, 'https://shop.example.com/reset-password?token=')
                && str_contains($url, 'email=' . urlencode($user->email));
        });
    }

    public function test_frontend_url_defaults_to_the_local_dev_server_and_drops_a_trailing_slash(): void
    {
        $this->assertSame('http://localhost:5173', rtrim(config('app.frontend_url'), '/'));

        $repo = Env::getRepository();
        $repo->set('FRONTEND_URL', 'https://shop.example.com/');
        try {
            $app = require config_path('app.php');
        } finally {
            $repo->clear('FRONTEND_URL');
        }

        $this->assertSame('https://shop.example.com', $app['frontend_url']);
    }
}
