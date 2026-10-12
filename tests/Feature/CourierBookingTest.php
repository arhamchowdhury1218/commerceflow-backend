<?php

namespace Tests\Feature;

use App\Models\Delivery;
use App\Services\PathaoService;
use App\Services\RedxService;
use App\Services\SteadFastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

class CourierBookingTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function steadfastKeys(string $tag): array
    {
        return ['api_key' => "sf-key-{$tag}", 'secret_key' => "sf-secret-{$tag}"];
    }

    private function pathaoKeys(string $tag): array
    {
        return [
            'client_id'     => "pa-client-{$tag}",
            'client_secret' => "pa-secret-{$tag}",
            'username'      => "{$tag}@example.com",
            'password'      => "pa-pass-{$tag}",
            'store_id'      => "STORE-{$tag}",
            'city_id'       => '1',
            'zone_id'       => '52',
        ];
    }

    private function redxKeys(string $tag): array
    {
        return [
            'api_token'       => "redx-token-{$tag}",
            'pickup_store_id' => "PICKUP-{$tag}",
            'default_area'    => 'Dhanmondi',
            'default_area_id' => '1',
        ];
    }

    private function fakeSteadfastOk(): void
    {
        Http::fake([
            'portal.steadfast.com.bd/*' => Http::response([
                'status'      => 200,
                'consignment' => ['consignment_id' => 1424107, 'tracking_code' => '15BAEB8A'],
            ]),
        ]);
    }

    /** Pathao: the token it hands out names the client_id that asked for it. */
    private function fakePathao(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'issue-token')) {
                return Http::response(['access_token' => 'token-for-' . $request['client_id']]);
            }
            if (str_contains($request->url(), '/aladdin/api/v1/orders')) {
                return Http::response(['data' => ['consignment_id' => 'PC-' . $request['store_id']]]);
            }
            return Http::response([], 404);
        });
    }

    // ── Each seller's own keys are used ─────────────────────────────────────

    public function test_steadfast_booking_uses_the_booking_sellers_own_keys(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [$userB, $businessB] = $this->makeSeller('B');
        $this->setCourier($businessA, 'steadfast', $this->steadfastKeys('A'));
        $this->setCourier($businessB, 'steadfast', $this->steadfastKeys('B'));
        $orderA = $this->makeOrder($businessA, 'steadfast');
        $orderB = $this->makeOrder($businessB, 'steadfast');
        $this->fakeSteadfastOk();

        Sanctum::actingAs($userA);
        $this->postJson("/api/deliveries/book/{$orderA->id}")->assertOk()
            ->assertJsonPath('tracking_code', '15BAEB8A');

        Sanctum::actingAs($userB);
        $this->postJson("/api/deliveries/book/{$orderB->id}")->assertOk();

        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/create_order')
            && $r->hasHeader('Api-Key', 'sf-key-A')
            && $r->hasHeader('Secret-Key', 'sf-secret-A')
            && $r['invoice'] === 'CF-' . str_pad($orderA->id, 4, '0', STR_PAD_LEFT));

        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/create_order')
            && $r->hasHeader('Api-Key', 'sf-key-B')
            && $r->hasHeader('Secret-Key', 'sf-secret-B'));

        // No request ever carried the wrong seller's key
        Http::assertNotSent(fn(Request $r) => $r->hasHeader('Api-Key', 'sf-key-A')
            && $r['invoice'] === 'CF-' . str_pad($orderB->id, 4, '0', STR_PAD_LEFT));
    }

    public function test_booking_records_the_delivery_and_ships_the_order(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $order = $this->makeOrder($business, 'steadfast');
        $this->fakeSteadfastOk();
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$order->id}")->assertOk();

        $delivery = Delivery::where('order_id', $order->id)->first();
        $this->assertSame('steadfast', $delivery->courier_name);
        $this->assertSame('1424107', (string) $delivery->consignment_id);
        $this->assertSame('15BAEB8A', $delivery->tracking_number);
        $this->assertSame('pending', $delivery->delivery_status);
        $this->assertSame('shipped', $order->fresh()->order_status);
    }

    public function test_pathao_booking_uses_each_sellers_own_credentials_and_tokens(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [$userB, $businessB] = $this->makeSeller('B');
        $this->setCourier($businessA, 'pathao', $this->pathaoKeys('A'));
        $this->setCourier($businessB, 'pathao', $this->pathaoKeys('B'));
        $orderA = $this->makeOrder($businessA, 'pathao');
        $orderB = $this->makeOrder($businessB, 'pathao');
        $this->fakePathao();

        Sanctum::actingAs($userA);
        $this->postJson("/api/deliveries/book/{$orderA->id}")->assertOk()
            ->assertJsonPath('consignment_id', 'PC-STORE-A');

        Sanctum::actingAs($userB);
        $this->postJson("/api/deliveries/book/{$orderB->id}")->assertOk()
            ->assertJsonPath('consignment_id', 'PC-STORE-B');

        // Seller A signed in with A's credentials, B with B's...
        Http::assertSent(fn(Request $r) => str_contains($r->url(), 'issue-token')
            && $r['client_id'] === 'pa-client-A' && $r['password'] === 'pa-pass-A');
        Http::assertSent(fn(Request $r) => str_contains($r->url(), 'issue-token')
            && $r['client_id'] === 'pa-client-B' && $r['password'] === 'pa-pass-B');

        // ...and each parcel was booked with its own seller's token + store.
        // (A shared cache key would have sent B's parcel with A's token.)
        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/aladdin/api/v1/orders')
            && $r->hasHeader('Authorization', 'Bearer token-for-pa-client-A')
            && $r['store_id'] === 'STORE-A');
        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/aladdin/api/v1/orders')
            && $r->hasHeader('Authorization', 'Bearer token-for-pa-client-B')
            && $r['store_id'] === 'STORE-B');
    }

    public function test_pathao_reuses_a_sellers_token_instead_of_signing_in_every_time(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'pathao', $this->pathaoKeys('A'));
        $first  = $this->makeOrder($business, 'pathao');
        $second = $this->makeOrder($business, 'pathao');
        $this->fakePathao();
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$first->id}")->assertOk();
        $this->postJson("/api/deliveries/book/{$second->id}")->assertOk();

        $signIns = Http::recorded(fn(Request $r) => str_contains($r->url(), 'issue-token'));
        $this->assertCount(1, $signIns);
    }

    public function test_pathao_sends_the_sellers_city_and_zone(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'pathao', array_merge($this->pathaoKeys('A'), ['city_id' => '7', 'zone_id' => '88']));
        $order = $this->makeOrder($business, 'pathao');
        $this->fakePathao();
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$order->id}")->assertOk();

        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/aladdin/api/v1/orders')
            && (string) $r['recipient_city'] === '7' && (string) $r['recipient_zone'] === '88');
    }

    public function test_redx_booking_uses_the_sellers_token_and_pickup_store(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [$userB, $businessB] = $this->makeSeller('B');
        $this->setCourier($businessA, 'redx', $this->redxKeys('A'));
        $this->setCourier($businessB, 'redx', $this->redxKeys('B'));
        $orderA = $this->makeOrder($businessA, 'redx');
        $orderB = $this->makeOrder($businessB, 'redx');
        Http::fake(['openapi.redx.com.bd/*' => Http::response(['tracking_id' => 'RX123'])]);

        Sanctum::actingAs($userA);
        $this->postJson("/api/deliveries/book/{$orderA->id}")->assertOk()
            ->assertJsonPath('tracking_code', 'RX123');
        Sanctum::actingAs($userB);
        $this->postJson("/api/deliveries/book/{$orderB->id}")->assertOk();

        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/parcel')
            && $r->hasHeader('API-ACCESS-TOKEN', 'Bearer redx-token-A')
            && $r['pickup_store_id'] === 'PICKUP-A');
        Http::assertSent(fn(Request $r) => str_ends_with($r->url(), '/parcel')
            && $r->hasHeader('API-ACCESS-TOKEN', 'Bearer redx-token-B')
            && $r['pickup_store_id'] === 'PICKUP-B');
    }

    public function test_an_order_with_no_courier_name_falls_back_to_steadfast(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $order = $this->makeOrder($business, null);
        $this->fakeSteadfastOk();
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$order->id}")->assertOk();

        Http::assertSent(fn(Request $r) => $r->hasHeader('Api-Key', 'sf-key-A'));
    }

    // ── Not configured / test mode ──────────────────────────────────────────

    public function test_booking_without_credentials_fails_clearly_instead_of_faking_success(): void
    {
        [$user, $business] = $this->makeSeller();
        Http::fake();
        Sanctum::actingAs($user);

        foreach (['steadfast', 'pathao', 'redx'] as $courier) {
            $order = $this->makeOrder($business, $courier);

            $response = $this->postJson("/api/deliveries/book/{$order->id}")->assertUnprocessable();

            $this->assertStringContainsString('not set up', $response->json('message'), $courier);
            $this->assertNull(Delivery::where('order_id', $order->id)->first(), $courier);
            $this->assertSame('pending', $order->fresh()->order_status, $courier);
        }

        Http::assertNothingSent();
    }

    public function test_one_sellers_credentials_do_not_make_another_seller_configured(): void
    {
        [, $businessA]       = $this->makeSeller('A');
        [$userB, $businessB] = $this->makeSeller('B');
        $this->setCourier($businessA, 'steadfast', $this->steadfastKeys('A'));
        $orderB = $this->makeOrder($businessB, 'steadfast');
        Http::fake();
        Sanctum::actingAs($userB);

        $this->postJson("/api/deliveries/book/{$orderB->id}")->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_test_mode_returns_a_fake_booking_without_calling_the_courier(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', ['test_mode' => true]);
        $order = $this->makeOrder($business, 'steadfast');
        Http::fake();
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$order->id}")->assertOk();

        $this->assertStringStartsWith('TC-', Delivery::first()->tracking_number);
        Http::assertNothingSent();
    }

    public function test_test_mode_is_per_seller(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [$userB, $businessB] = $this->makeSeller('B');
        $this->setCourier($businessA, 'pathao', ['test_mode' => true]);
        $orderA = $this->makeOrder($businessA, 'pathao');
        $orderB = $this->makeOrder($businessB, 'pathao');
        Http::fake();

        Sanctum::actingAs($userA);
        $this->postJson("/api/deliveries/book/{$orderA->id}")->assertOk();

        Sanctum::actingAs($userB);
        $this->postJson("/api/deliveries/book/{$orderB->id}")->assertUnprocessable();
    }

    // ── Failures and guards ─────────────────────────────────────────────────

    public function test_a_courier_error_is_reported_and_the_order_is_not_marked_shipped(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $order = $this->makeOrder($business, 'steadfast');
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['message' => 'Invalid phone number'], 422)]);
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$order->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Invalid phone number');

        $this->assertNull(Delivery::first());
        $this->assertSame('pending', $order->fresh()->order_status);
    }

    public function test_a_failed_pathao_sign_in_is_reported_clearly(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'pathao', $this->pathaoKeys('A'));
        $order = $this->makeOrder($business, 'pathao');
        Http::fake(['*issue-token*' => Http::response(['message' => 'invalid'], 401)]);
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/deliveries/book/{$order->id}")->assertUnprocessable();

        $this->assertStringContainsString('sign in to Pathao', $response->json('message'));
        $this->assertNull(Delivery::first());
    }

    public function test_an_order_cannot_be_booked_twice(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $order = $this->makeOrder($business, 'steadfast');
        $this->fakeSteadfastOk();
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/book/{$order->id}")->assertOk();
        $this->postJson("/api/deliveries/book/{$order->id}")->assertUnprocessable();

        $this->assertSame(1, Delivery::count());
        $this->assertCount(1, Http::recorded());
    }

    public function test_a_seller_cannot_book_another_sellers_order(): void
    {
        [$userA]             = $this->makeSeller('A');
        [, $businessB]       = $this->makeSeller('B');
        $this->setCourier($businessB, 'steadfast', $this->steadfastKeys('B'));
        $orderB = $this->makeOrder($businessB, 'steadfast');
        Http::fake();
        Sanctum::actingAs($userA);

        $this->postJson("/api/deliveries/book/{$orderB->id}")->assertForbidden();

        Http::assertNothingSent();
        $this->assertNull(Delivery::first());
    }

    // ── Status sync ─────────────────────────────────────────────────────────

    private function bookedDelivery($business, string $courier = 'steadfast', string $consignment = 'C-1'): Delivery
    {
        $order = $this->makeOrder($business, $courier, ['order_status' => 'shipped']);

        return Delivery::create([
            'order_id'        => $order->id,
            'courier_name'    => $courier,
            'consignment_id'  => $consignment,
            'tracking_number' => 'T-1',
            'delivery_status' => 'pending',
        ]);
    }

    public function test_sync_uses_the_sellers_keys_and_marks_a_delivered_order(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $delivery = $this->bookedDelivery($business);
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['delivery_status' => 'delivered'])]);
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/sync/{$delivery->id}")
            ->assertOk()
            ->assertJsonPath('our_status', 'delivered');

        Http::assertSent(fn(Request $r) => str_contains($r->url(), 'status_by_cid/C-1')
            && $r->hasHeader('Api-Key', 'sf-key-A'));
        $this->assertSame('delivered', $delivery->fresh()->delivery_status);
        $this->assertSame('delivered', $delivery->order->fresh()->order_status);
    }

    public function test_sync_marks_a_returned_order(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $delivery = $this->bookedDelivery($business);
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['delivery_status' => 'return'])]);
        Sanctum::actingAs($user);

        $this->postJson("/api/deliveries/sync/{$delivery->id}")->assertOk();

        $this->assertSame('returned', $delivery->order->fresh()->order_status);
    }

    public function test_sync_saves_an_in_progress_steadfast_status_the_database_accepts(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        $delivery = $this->bookedDelivery($business);
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['delivery_status' => 'in_review'])]);
        Sanctum::actingAs($user);

        // 'in_review' used to map to "shipped", which deliveries.delivery_status rejects
        $this->postJson("/api/deliveries/sync/{$delivery->id}")->assertOk();

        $this->assertSame('in_transit', $delivery->fresh()->delivery_status);
    }

    public function test_sync_without_credentials_reports_it(): void
    {
        [$user, $business] = $this->makeSeller();
        $delivery = $this->bookedDelivery($business);
        Http::fake();
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/deliveries/sync/{$delivery->id}")->assertUnprocessable();

        $this->assertStringContainsString('not set up', $response->json('message'));
        Http::assertNothingSent();
    }

    public function test_a_seller_cannot_sync_another_sellers_delivery(): void
    {
        [$userA]       = $this->makeSeller('A');
        [, $businessB] = $this->makeSeller('B');
        $delivery = $this->bookedDelivery($businessB);
        Http::fake();
        Sanctum::actingAs($userA);

        $this->postJson("/api/deliveries/sync/{$delivery->id}")->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_sync_all_only_touches_the_sellers_own_deliveries(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [, $businessB]       = $this->makeSeller('B');
        $this->setCourier($businessA, 'steadfast', $this->steadfastKeys('A'));
        $this->setCourier($businessB, 'steadfast', $this->steadfastKeys('B'));
        $mine   = $this->bookedDelivery($businessA, 'steadfast', 'MINE');
        $theirs = $this->bookedDelivery($businessB, 'steadfast', 'THEIRS');
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['delivery_status' => 'delivered'])]);
        Sanctum::actingAs($userA);

        $this->postJson('/api/deliveries/sync-all')->assertOk()->assertJsonPath('updated', 1);

        $this->assertSame('delivered', $mine->fresh()->delivery_status);
        $this->assertSame('pending', $theirs->fresh()->delivery_status);
        Http::assertNotSent(fn(Request $r) => str_contains($r->url(), 'THEIRS'));
    }

    // ── "Test connection" buttons ───────────────────────────────────────────

    public function test_steadfast_connection_test_reports_the_balance(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['status' => 200, 'current_balance' => 150])]);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/couriers/steadfast/test')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('balance', 150);

        Http::assertSent(fn(Request $r) => $r->hasHeader('Api-Key', 'sf-key-A'));
    }

    public function test_steadfast_connection_test_fails_on_bad_keys(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['message' => 'Unauthorized'], 401)]);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/couriers/steadfast/test')
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_legacy_test_steadfast_route_still_works(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'steadfast', $this->steadfastKeys('A'));
        Http::fake(['portal.steadfast.com.bd/*' => Http::response(['current_balance' => 20])]);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/test-steadfast')->assertOk()->assertJsonPath('balance', 20);
    }

    public function test_connection_test_without_credentials_says_so(): void
    {
        [$user] = $this->makeSeller();
        Http::fake();
        Sanctum::actingAs($user);

        foreach (['steadfast', 'pathao', 'redx'] as $courier) {
            $response = $this->postJson("/api/settings/couriers/{$courier}/test")->assertUnprocessable();
            $this->assertStringContainsString('not set up', $response->json('message'), $courier);
        }

        Http::assertNothingSent();
    }

    public function test_pathao_connection_test_always_asks_for_a_fresh_token(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'pathao', $this->pathaoKeys('A'));
        $this->fakePathao();
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/couriers/pathao/test')->assertOk();
        $this->postJson('/api/settings/couriers/pathao/test')->assertOk();

        // not served from the cache — a wrong password must be caught every time
        $this->assertCount(2, Http::recorded(fn(Request $r) => str_contains($r->url(), 'issue-token')));
    }

    public function test_pathao_connection_test_fails_on_a_wrong_password(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'pathao', $this->pathaoKeys('A'));
        Http::fake(['*issue-token*' => Http::response(['message' => 'invalid'], 401)]);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/couriers/pathao/test')->assertUnprocessable();
    }

    public function test_redx_connection_test_passes_with_a_valid_token(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'redx', $this->redxKeys('A'));
        Http::fake(['openapi.redx.com.bd/*' => Http::response(['pickup_stores' => []])]);
        Sanctum::actingAs($user);

        $this->postJson('/api/settings/couriers/redx/test')->assertOk();

        Http::assertSent(fn(Request $r) => $r->hasHeader('API-ACCESS-TOKEN', 'Bearer redx-token-A'));
    }

    public function test_redx_connection_test_fails_when_the_token_is_rejected(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->setCourier($business, 'redx', $this->redxKeys('A'));
        Http::fake(['openapi.redx.com.bd/*' => Http::response(['message' => 'bad token'], 401)]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/settings/couriers/redx/test')->assertUnprocessable();

        $this->assertStringContainsString('rejected your API token', $response->json('message'));
    }

    // ── Status mapping must fit the deliveries table ────────────────────────

    public function test_every_courier_status_maps_to_a_value_the_deliveries_table_accepts(): void
    {
        $allowed = ['pending', 'picked_up', 'in_transit', 'delivered', 'returned', 'cancelled'];

        $statuses = [
            [new SteadFastService(), ['pending', 'delivered', 'partial_delivered', 'cancelled', 'hold', 'in_review',
                'unknown', 'return', 'partial_return', 'delivered_approval_pending', 'anything_new']],
            [new PathaoService(), ['pending', 'delivered', 'partial_delivered', 'cancelled', 'pickup_requested',
                'assigned_for_pickup', 'picked_up', 'at_the_sorting_hub', 'in_transit', 'received_at_last_mile_hub',
                'return', 'partial_return', 'paid_return', 'anything_new']],
            [new RedxService(), ['pending', 'delivered', 'partial-delivered', 'cancelled', 'pickup-pending', 'picked',
                'in-transit', 'received-warehouse', 'in-review', 'returned', 'partial-returned', 'return-pending',
                'anything_new']],
        ];

        foreach ($statuses as [$service, $list]) {
            foreach ($list as $status) {
                $this->assertContains($service->mapStatus($status), $allowed, get_class($service) . " / {$status}");
            }
        }
    }
}
