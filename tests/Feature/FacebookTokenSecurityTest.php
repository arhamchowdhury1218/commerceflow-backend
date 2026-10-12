<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

class FacebookTokenSecurityTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    private const TOKEN = 'EAAB-super-secret-page-token';

    private function rawToken(Business $business): ?string
    {
        return DB::table('businesses')->where('id', $business->id)->value('facebook_page_token');
    }

    public function test_token_is_encrypted_in_the_database(): void
    {
        [$user, $business] = $this->makeSeller();
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/facebook', [
            'facebook_page_id'    => 'PAGE_1',
            'facebook_page_token' => self::TOKEN,
        ])->assertOk();

        $raw = $this->rawToken($business);

        $this->assertStringNotContainsString(self::TOKEN, $raw);
        $this->assertSame(self::TOKEN, Crypt::decryptString($raw));
        // Server code still gets the usable token back
        $this->assertSame(self::TOKEN, $business->fresh()->facebook_page_token);
    }

    public function test_token_is_never_returned_by_any_endpoint(): void
    {
        [$user, $business] = $this->makeSeller();
        $business->update([
            'facebook_page_id'    => 'PAGE_1',
            'facebook_page_token' => self::TOKEN,
        ]);

        // login (the factory password is "password")
        $login = $this->postJson('/api/login', [
            'email'    => $user->email,
            'password' => 'password',
        ])->assertOk();
        $this->assertNoToken($login);
        $login->assertJsonPath('business.id', $business->id);

        Sanctum::actingAs($user);

        $this->assertNoToken($this->getJson('/api/me')->assertOk());
        $this->assertNoToken($this->getJson('/api/settings')->assertOk());
        $this->assertNoToken($this->putJson('/api/settings/business', ['name' => 'Renamed'])->assertOk());
        $this->assertNoToken($this->putJson('/api/settings/facebook', [
            'facebook_page_id'    => 'PAGE_1',
            'facebook_page_token' => self::TOKEN,
        ])->assertOk());
    }

    private function assertNoToken($response): void
    {
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertStringNotContainsString('facebook_page_token', $response->getContent());
    }

    public function test_replying_in_the_inbox_sends_with_the_decrypted_token(): void
    {
        [$user, $business] = $this->makeSeller();
        $business->update(['facebook_page_id' => 'PAGE_1', 'facebook_page_token' => self::TOKEN]);
        $conversation = Conversation::create(['business_id' => $business->id, 'psid' => 'psid-1']);

        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'm.1'], 200)]);
        Sanctum::actingAs($user);

        $this->postJson("/api/conversations/{$conversation->id}/reply", ['text' => 'Yes, in stock!'])
            ->assertOk();

        Http::assertSent(fn(Request $r) => $r->hasHeader('Authorization', 'Bearer ' . self::TOKEN));
    }

    public function test_settings_page_still_loads_if_a_stored_token_cannot_be_decrypted(): void
    {
        [$user, $business] = $this->makeSeller();
        $business->update(['facebook_page_id' => 'PAGE_1']);
        // e.g. APP_KEY was changed after the token was saved
        DB::table('businesses')->where('id', $business->id)
            ->update(['facebook_page_token' => 'not-a-valid-ciphertext']);
        Sanctum::actingAs($user);

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('integrations.facebook_configured', true);
    }

    public function test_migration_encrypts_existing_plaintext_tokens_and_is_safe_to_rerun(): void
    {
        [, $plain]     = $this->makeSeller('Legacy');
        [, $encrypted] = $this->makeSeller('Already encrypted');
        [, $none]      = $this->makeSeller('No page');

        // Simulate the pre-encryption state: a raw token written straight to the table
        DB::table('businesses')->where('id', $plain->id)->update(['facebook_page_token' => 'LEGACY-TOKEN']);
        $encrypted->update(['facebook_page_token' => 'ALREADY-TOKEN']);
        $alreadyCipher = $this->rawToken($encrypted);

        $migration = require database_path('migrations/2026_10_12_000001_encrypt_facebook_page_tokens.php');
        $migration->up();
        $migration->up(); // second run must not double-encrypt

        $this->assertSame('LEGACY-TOKEN', Crypt::decryptString($this->rawToken($plain)));
        $this->assertSame('LEGACY-TOKEN', $plain->fresh()->facebook_page_token);
        $this->assertSame($alreadyCipher, $this->rawToken($encrypted)); // untouched
        $this->assertNull($this->rawToken($none));
    }
}
