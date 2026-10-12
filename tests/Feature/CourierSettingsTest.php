<?php

namespace Tests\Feature;

use App\Services\CourierManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

class CourierSettingsTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    private const SF_KEY    = 'sf-key-123';
    private const SF_SECRET = 'sf-secret-456';

    private function pathaoFull(): array
    {
        return [
            'client_id'     => 'pa-client',
            'client_secret' => 'pa-secret',
            'username'      => 'seller@example.com',
            'password'      => 'pa-password',
            'store_id'      => 'STORE-1',
            'city_id'       => '1',
            'zone_id'       => '52',
        ];
    }

    public function test_guests_cannot_touch_courier_settings(): void
    {
        $this->putJson('/api/settings/couriers/steadfast', [])->assertUnauthorized();
        $this->deleteJson('/api/settings/couriers/steadfast')->assertUnauthorized();
        $this->postJson('/api/settings/couriers/steadfast/test')->assertUnauthorized();
    }

    public function test_credentials_are_saved_encrypted_in_the_database(): void
    {
        [$user, $business] = $this->makeSeller();
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/couriers/steadfast', [
            'api_key'    => self::SF_KEY,
            'secret_key' => self::SF_SECRET,
        ])->assertOk();

        $raw = DB::table('businesses')->where('id', $business->id)->value('courier_credentials');

        $this->assertStringNotContainsString(self::SF_KEY, $raw);
        $this->assertStringNotContainsString(self::SF_SECRET, $raw);
        $stored = json_decode(Crypt::decryptString($raw), true);
        $this->assertSame(self::SF_KEY, $stored['steadfast']['api_key']);
        $this->assertSame(self::SF_SECRET, $business->fresh()->courierConfig('steadfast')['secret_key']);
    }

    public function test_secrets_are_never_returned_only_whether_they_are_set(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', ['api_key' => self::SF_KEY, 'secret_key' => self::SF_SECRET]);
        $this->setCourier($business->fresh(), 'pathao', $this->pathaoFull());
        Sanctum::actingAs($user);

        $settings = $this->getJson('/api/settings')->assertOk();
        $save     = $this->putJson('/api/settings/couriers/steadfast', ['test_mode' => true])->assertOk();
        $me       = $this->getJson('/api/me')->assertOk();

        foreach ([$settings, $save, $me] as $response) {
            $body = $response->getContent();
            foreach ([self::SF_KEY, self::SF_SECRET, 'pa-client', 'pa-secret', 'pa-password', 'courier_credentials'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }

        $settings->assertJsonPath('integrations.couriers.steadfast.configured', true)
            ->assertJsonPath('integrations.couriers.steadfast.secrets_set.api_key', true)
            ->assertJsonPath('integrations.couriers.steadfast.secrets_set.secret_key', true)
            // plain, non-secret settings ARE returned so the form can pre-fill them
            ->assertJsonPath('integrations.couriers.pathao.values.store_id', 'STORE-1')
            ->assertJsonPath('integrations.couriers.pathao.values.username', 'seller@example.com')
            ->assertJsonPath('integrations.couriers.redx.configured', false)
            ->assertJsonPath('integrations.couriers.redx.secrets_set.api_token', false);
    }

    public function test_leaving_a_secret_blank_keeps_the_saved_value(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', ['api_key' => self::SF_KEY, 'secret_key' => self::SF_SECRET]);
        Sanctum::actingAs($user);

        // Replace only the secret key; api_key is left out / blank
        $this->putJson('/api/settings/couriers/steadfast', [
            'api_key'    => '',
            'secret_key' => 'new-secret',
        ])->assertOk();

        $config = $business->fresh()->courierConfig('steadfast');
        $this->assertSame(self::SF_KEY, $config['api_key']);
        $this->assertSame('new-secret', $config['secret_key']);
    }

    public function test_plain_settings_can_be_changed_and_cleared(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'pathao', $this->pathaoFull());
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/couriers/pathao', ['zone_id' => '99', 'store_id' => ''])->assertOk();

        $config = $business->fresh()->courierConfig('pathao');
        $this->assertSame('99', $config['zone_id']);
        $this->assertArrayNotHasKey('store_id', $config);
        $this->assertSame('pa-secret', $config['client_secret']); // untouched
    }

    public function test_a_courier_is_only_configured_once_every_required_field_is_set(): void
    {
        [$user, $business] = $this->makeSeller();
        Sanctum::actingAs($user);

        $partial = $this->pathaoFull();
        unset($partial['zone_id']);
        $this->putJson('/api/settings/couriers/pathao', $partial)
            ->assertOk()
            ->assertJsonPath('courier.configured', false);

        $this->putJson('/api/settings/couriers/pathao', ['zone_id' => '52'])
            ->assertOk()
            ->assertJsonPath('courier.configured', true);
    }

    public function test_test_mode_is_stored_as_a_real_boolean_and_validated(): void
    {
        [$user, $business] = $this->makeSeller();
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/couriers/redx', ['test_mode' => true])
            ->assertOk()->assertJsonPath('courier.test_mode', true);
        $this->assertTrue($business->fresh()->courierConfig('redx')['test_mode']);

        $this->putJson('/api/settings/couriers/redx', ['test_mode' => false])
            ->assertOk()->assertJsonPath('courier.test_mode', false);

        $this->putJson('/api/settings/couriers/redx', ['test_mode' => 'maybe'])
            ->assertUnprocessable()->assertJsonValidationErrors('test_mode');
    }

    public function test_test_mode_is_off_by_default(): void
    {
        [$user] = $this->makeSeller();
        Sanctum::actingAs($user);

        $couriers = $this->getJson('/api/settings')->json('integrations.couriers');

        foreach (CourierManager::names() as $name) {
            $this->assertFalse($couriers[$name]['test_mode'], "{$name} should default to live mode");
        }
    }

    public function test_removing_one_courier_leaves_the_others(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', ['api_key' => self::SF_KEY, 'secret_key' => self::SF_SECRET]);
        $this->setCourier($business->fresh(), 'pathao', $this->pathaoFull());
        Sanctum::actingAs($user);

        $this->deleteJson('/api/settings/couriers/steadfast')
            ->assertOk()->assertJsonPath('courier.configured', false);

        $business = $business->fresh();
        $this->assertSame([], $business->courierConfig('steadfast'));
        $this->assertSame('pa-client', $business->courierConfig('pathao')['client_id']);
    }

    public function test_unknown_courier_is_a_404(): void
    {
        [$user] = $this->makeSeller();
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/couriers/fedex', ['api_key' => 'x'])->assertNotFound();
        $this->deleteJson('/api/settings/couriers/fedex')->assertNotFound();
        $this->postJson('/api/settings/couriers/fedex/test')->assertNotFound();
    }

    public function test_one_sellers_credentials_never_show_up_for_another_seller(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [$userB]             = $this->makeSeller('B');
        $this->setCourier($businessA, 'steadfast', ['api_key' => self::SF_KEY, 'secret_key' => self::SF_SECRET]);

        Sanctum::actingAs($userB);

        $this->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('integrations.couriers.steadfast.configured', false)
            ->assertJsonPath('integrations.couriers.steadfast.secrets_set.api_key', false);

        // and B saving their own doesn't touch A's
        $this->putJson('/api/settings/couriers/steadfast', ['api_key' => 'b-key', 'secret_key' => 'b-secret'])->assertOk();
        $this->assertSame(self::SF_KEY, $businessA->fresh()->courierConfig('steadfast')['api_key']);
    }
}
