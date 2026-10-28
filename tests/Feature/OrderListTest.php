<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

/**
 * GET /api/orders - the Orders page. A seller with more than one page of
 * orders must be able to reach, filter and search ALL of them.
 */
class OrderListTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    private function makeOrders(\App\Models\Business $business, int $count, array $overrides = [], $customer = null): array
    {
        $customer ??= $this->makeCustomer($business);
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = Order::create(array_merge([
                'business_id'  => $business->id,
                'customer_id'  => $customer->id,
                'total_amount' => 100,
            ], $overrides))->id;
        }

        return $ids;
    }

    public function test_guests_cannot_list_orders(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
    }

    public function test_orders_come_in_pages_and_every_order_is_reachable(): void
    {
        [$user, $business] = $this->makeSeller();
        $created = $this->makeOrders($business, 45);
        Sanctum::actingAs($user);

        $page1 = $this->getJson('/api/orders')->assertOk();
        $page1->assertJsonCount(20, 'data')
            ->assertJsonPath('total', 45)
            ->assertJsonPath('last_page', 3)
            ->assertJsonPath('current_page', 1);

        $seen = array_merge(
            $page1->json('data.*.id'),
            $this->getJson('/api/orders?page=2')->json('data.*.id'),
            $this->getJson('/api/orders?page=3')->json('data.*.id'),
        );

        // all 45, none repeated, none missing - even though they were created in the same second
        $this->assertCount(45, $seen);
        $this->assertEqualsCanonicalizing($created, $seen);
        // newest first
        $this->assertSame($seen, collect($seen)->sortDesc()->values()->all());
    }

    public function test_page_size_can_be_changed_but_is_capped(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->makeOrders($business, 30);
        Sanctum::actingAs($user);

        $this->getJson('/api/orders?per_page=7')->assertOk()->assertJsonCount(7, 'data')->assertJsonPath('last_page', 5);
        $this->getJson('/api/orders?per_page=100')->assertOk()->assertJsonCount(30, 'data');
        $this->getJson('/api/orders?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson('/api/orders?per_page=0')->assertUnprocessable();
    }

    public function test_status_filter_returns_only_that_status_across_all_pages(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->makeOrders($business, 25, ['order_status' => 'shipped']);
        $this->makeOrders($business, 10, ['order_status' => 'pending']);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/orders?status=shipped')->assertOk();
        $response->assertJsonPath('total', 25)->assertJsonCount(20, 'data');
        $this->assertSame(['shipped'], array_values(array_unique($response->json('data.*.order_status'))));

        $this->getJson('/api/orders?status=shipped&page=2')->assertJsonCount(5, 'data');
        $this->getJson('/api/orders?status=all')->assertJsonPath('total', 35);
        $this->getJson('/api/orders?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_status_counts_cover_every_status_for_the_whole_business(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->makeOrders($business, 22, ['order_status' => 'pending']);
        $this->makeOrders($business, 3, ['order_status' => 'delivered']);
        $this->makeOrders($business, 1, ['order_status' => 'cancelled']);
        Sanctum::actingAs($user);

        // counts are not narrowed by the page, the status filter or the search
        foreach (['/api/orders', '/api/orders?status=delivered', '/api/orders?page=2', '/api/orders?search=zzz'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('status_counts', [
                'all' => 26, 'pending' => 22, 'confirmed' => 0, 'packed' => 0,
                'shipped' => 0, 'delivered' => 3, 'returned' => 0, 'cancelled' => 1,
            ]);
        }
    }

    public function test_search_finds_orders_by_every_form_of_the_order_number(): void
    {
        [$user, $business] = $this->makeSeller();
        $ids = $this->makeOrders($business, 3);
        $target = $ids[1];                       // e.g. id 2 (or higher on a reused database)
        $padded = str_pad((string) $target, 4, '0', STR_PAD_LEFT);
        Sanctum::actingAs($user);

        foreach ([(string) $target, $padded, "CF-{$padded}", "#CF-{$padded}", "cf-{$target}", " CF-{$padded} "] as $term) {
            $found = $this->getJson('/api/orders?search=' . rawurlencode($term))->assertOk()->json('data.*.id');
            $this->assertContains($target, $found, "searching \"{$term}\" should find order {$target}");
        }
    }

    public function test_search_finds_orders_by_customer_name_or_phone_beyond_the_first_page(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->makeOrders($business, 30);       // the newest 30 belong to the default customer...
        $sabbir = $this->makeCustomer($business, ['name' => 'Sabbir Chowdhury', 'phone' => '01799999999']);
        $oldest = $this->makeOrders($business, 1, [], $sabbir)[0];
        // ...make Sabbir's order the OLDEST so it is on the last page of the unfiltered list
        Order::where('id', $oldest)->update(['created_at' => now()->subYear()]);
        Sanctum::actingAs($user);

        $this->assertNotContains($oldest, $this->getJson('/api/orders')->json('data.*.id'));

        $this->assertSame([$oldest], $this->getJson('/api/orders?search=sabbir')->json('data.*.id'));
        $this->assertSame([$oldest], $this->getJson('/api/orders?search=01799999999')->json('data.*.id'));
        $this->assertSame([$oldest], $this->getJson('/api/orders?search=99999')->json('data.*.id'));
        $this->getJson('/api/orders?search=nobody-by-this-name')->assertJsonPath('total', 0);
    }

    public function test_search_and_status_combine(): void
    {
        [$user, $business] = $this->makeSeller();
        $rahim = $this->makeCustomer($business, ['name' => 'Rahim']);
        $karim = $this->makeCustomer($business, ['name' => 'Karim', 'phone' => '01822222222']);
        $this->makeOrders($business, 2, ['order_status' => 'shipped'], $rahim);
        $this->makeOrders($business, 3, ['order_status' => 'pending'], $rahim);
        $this->makeOrders($business, 4, ['order_status' => 'shipped'], $karim);
        Sanctum::actingAs($user);

        $this->getJson('/api/orders?status=shipped&search=rahim')->assertJsonPath('total', 2);
        $this->getJson('/api/orders?status=pending&search=karim')->assertJsonPath('total', 0);
    }

    public function test_wildcard_characters_in_the_search_are_taken_literally(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->makeOrders($business, 2, [], $this->makeCustomer($business, ['name' => 'Plain Name']));
        $this->makeOrders($business, 1, [], $this->makeCustomer($business, ['name' => '100% Cotton Shop']));
        Sanctum::actingAs($user);

        // "%" and "_" must not match everything
        $this->getJson('/api/orders?search=%25')->assertJsonPath('total', 1);
        $this->getJson('/api/orders?search=_')->assertJsonPath('total', 0);
        $this->getJson('/api/orders?search=' . rawurlencode('100%'))->assertJsonPath('total', 1);
    }

    public function test_a_seller_only_ever_sees_and_counts_their_own_orders(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [, $businessB]       = $this->makeSeller('B');
        $this->makeOrders($businessA, 3, ['order_status' => 'pending']);
        $theirCustomer = $this->makeCustomer($businessB, ['name' => 'Zubair Of Shop B', 'phone' => '01655555555']);
        $this->makeOrders($businessB, 40, ['order_status' => 'pending'], $theirCustomer);
        Sanctum::actingAs($userA);

        $response = $this->getJson('/api/orders?per_page=100')->assertOk();
        $response->assertJsonPath('total', 3)->assertJsonPath('status_counts.all', 3)->assertJsonPath('status_counts.pending', 3);

        // searching for the other seller's customer by name or phone finds nothing
        $this->getJson('/api/orders?search=zubair')->assertJsonPath('total', 0);
        $this->getJson('/api/orders?search=01655555555')->assertJsonPath('total', 0);
    }

    public function test_each_order_carries_what_the_table_needs(): void
    {
        [$user, $business] = $this->makeSeller();
        $this->makeOrder($business, 'steadfast');
        Sanctum::actingAs($user);

        $this->getJson('/api/orders')->assertOk()->assertJsonStructure([
            'data' => [['id', 'order_status', 'payment_status', 'total_amount', 'customer' => ['name', 'phone'], 'items']],
            'current_page', 'last_page', 'total', 'per_page', 'from', 'to', 'status_counts',
        ]);
    }
}
