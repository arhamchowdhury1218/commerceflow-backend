<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MessengerWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.facebook.app_secret'   => self::SECRET,
            'services.facebook.verify_token' => 'verify-me',
        ]);

        // Profile-name lookups must never hit the real Graph API
        Http::fake();
    }

    private function makeBusiness(string $pageId): Business
    {
        return Business::create([
            'user_id'             => User::factory()->create()->id,
            'name'                => "Shop {$pageId}",
            'facebook_page_id'    => $pageId,
            'facebook_page_token' => 'page-token',
        ]);
    }

    private function payload(string $pageId, string $text = 'hello', string $mid = 'mid.1'): array
    {
        return [
            'object' => 'page',
            'entry'  => [[
                'id'        => $pageId,
                'messaging' => [[
                    'sender'  => ['id' => 'psid-1'],
                    'message' => ['mid' => $mid, 'text' => $text],
                ]],
            ]],
        ];
    }

    // POST the raw JSON body, signed the way Facebook signs it
    private function postSigned(array $payload, ?string $secret = self::SECRET)
    {
        $body = json_encode($payload);
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($secret !== null) {
            $server['HTTP_X_HUB_SIGNATURE_256'] =
                'sha256=' . hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', '/api/webhooks/messenger', [], [], [], $server, $body);
    }

    public function test_verification_handshake_echoes_challenge_for_correct_token(): void
    {
        $this->get('/api/webhooks/messenger?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=12345')
            ->assertOk()
            ->assertSee('12345');
    }

    public function test_verification_handshake_rejects_wrong_token(): void
    {
        $this->get('/api/webhooks/messenger?hub_mode=subscribe&hub_verify_token=nope&hub_challenge=12345')
            ->assertForbidden();
    }

    public function test_message_for_known_page_is_stored_on_that_business(): void
    {
        $this->makeBusiness('PAGE_A');
        $b = $this->makeBusiness('PAGE_B');

        $this->postSigned($this->payload('PAGE_B', 'is this in stock?'))->assertOk();

        $conversation = Conversation::first();
        $this->assertSame($b->id, $conversation->business_id);
        $this->assertSame('is this in stock?', $conversation->last_message);
        $this->assertSame(1, Message::count());
    }

    public function test_message_for_unknown_page_is_discarded_not_given_to_first_business(): void
    {
        $this->makeBusiness('PAGE_A');

        $this->postSigned($this->payload('SOMEONE_ELSES_PAGE'))->assertOk();

        $this->assertSame(0, Conversation::count());
        $this->assertSame(0, Message::count());
    }

    public function test_missing_or_wrong_signature_is_rejected_and_nothing_stored(): void
    {
        $this->makeBusiness('PAGE_A');

        $this->postSigned($this->payload('PAGE_A'), null)->assertForbidden();
        $this->postSigned($this->payload('PAGE_A'), 'wrong-secret')->assertForbidden();

        $this->assertSame(0, Message::count());
    }

    public function test_webhook_fails_closed_when_app_secret_is_not_configured(): void
    {
        $this->makeBusiness('PAGE_A');
        config(['services.facebook.app_secret' => null]);

        $this->postSigned($this->payload('PAGE_A'), '')->assertForbidden();

        $this->assertSame(0, Message::count());
    }

    public function test_duplicate_delivery_of_same_message_is_stored_once(): void
    {
        $this->makeBusiness('PAGE_A');

        $this->postSigned($this->payload('PAGE_A', 'hi', 'mid.same'))->assertOk();
        $this->postSigned($this->payload('PAGE_A', 'hi', 'mid.same'))->assertOk();

        $this->assertSame(1, Message::count());
    }
}
