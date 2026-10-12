<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

class ImportCourierEnvCommandTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.legacy_courier_env' => [
            'steadfast' => ['api_key' => 'env-sf-key', 'secret_key' => 'env-sf-secret', 'test_mode' => 'false'],
            'pathao'    => ['client_id' => 'env-pa', 'client_secret' => null, 'username' => null, 'password' => null,
                            'store_id' => 123, 'city_id' => 1, 'zone_id' => 52, 'test_mode' => true],
            // RedX: only a test_mode flag, no credentials — nothing worth importing
            'redx'      => ['api_token' => null, 'pickup_store_id' => null, 'default_area' => null,
                            'default_area_id' => null, 'test_mode' => false],
        ]]);
    }

    public function test_copies_env_keys_into_the_chosen_business_only(): void
    {
        [, $mine]  = $this->makeSeller('Mine');
        [, $other] = $this->makeSeller('Other');

        $this->artisan('couriers:import-env', ['business' => $mine->id])->assertSuccessful();

        $steadfast = $mine->fresh()->courierConfig('steadfast');
        $this->assertSame('env-sf-key', $steadfast['api_key']);
        $this->assertSame('env-sf-secret', $steadfast['secret_key']);
        $this->assertFalse($steadfast['test_mode']);

        $pathao = $mine->fresh()->courierConfig('pathao');
        $this->assertSame('env-pa', $pathao['client_id']);
        $this->assertSame('123', $pathao['store_id']);   // stored uniformly as strings
        $this->assertTrue($pathao['test_mode']);
        $this->assertArrayNotHasKey('client_secret', $pathao); // unset values aren't stored

        $this->assertSame([], $mine->fresh()->courierConfig('redx')); // nothing to import

        // The other seller got nothing
        $this->assertNull(DB::table('businesses')->where('id', $other->id)->value('courier_credentials'));
    }

    public function test_does_not_overwrite_saved_settings_without_force(): void
    {
        [, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', ['api_key' => 'already-saved', 'secret_key' => 'already-saved-2']);

        $this->artisan('couriers:import-env', ['business' => $business->id])->assertSuccessful();
        $this->assertSame('already-saved', $business->fresh()->courierConfig('steadfast')['api_key']);

        $this->artisan('couriers:import-env', ['business' => $business->id, '--force' => true])->assertSuccessful();
        $this->assertSame('env-sf-key', $business->fresh()->courierConfig('steadfast')['api_key']);
    }

    public function test_fails_for_an_unknown_business(): void
    {
        $this->artisan('couriers:import-env', ['business' => 9999])->assertFailed();
    }
}
