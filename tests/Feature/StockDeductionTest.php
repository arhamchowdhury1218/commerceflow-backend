<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

class StockDeductionTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    public function test_order_deducts_stock_for_every_line(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $shirt = $this->makeVariant($business, stock: 10, name: 'Shirt');
        $cap   = $this->makeVariant($business, stock: 5, name: 'Cap');
        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($shirt, 3), $this->line($cap, 5)],
        ])->assertCreated();

        $this->assertSame(7, $this->stockOf($shirt));
        $this->assertSame(0, $this->stockOf($cap)); // ordering exactly what's left is allowed
    }

    public function test_order_is_rejected_when_stock_is_insufficient(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business, stock: 2, name: 'Shirt');
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($variant, 3)],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertStringContainsString('Only 2 left', $response->json('errors.items.0'));
        $this->assertSame(0, Order::count());
        $this->assertSame(2, $this->stockOf($variant));
    }

    public function test_out_of_stock_variant_gets_a_clear_message(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business, stock: 0, name: 'Shirt');
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($variant, 1)],
        ])->assertUnprocessable();

        $this->assertStringContainsString('out of stock', $response->json('errors.items.0'));
        $this->assertSame(0, Order::count());
    }

    public function test_one_short_line_rejects_the_whole_order_and_deducts_nothing(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $plenty = $this->makeVariant($business, stock: 10, name: 'Shirt');
        $short  = $this->makeVariant($business, stock: 1, name: 'Cap');
        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($plenty, 4), $this->line($short, 2)],
        ])->assertUnprocessable();

        $this->assertSame(0, Order::count());
        $this->assertSame(10, $this->stockOf($plenty));
        $this->assertSame(1, $this->stockOf($short));
    }

    public function test_same_variant_on_two_lines_is_checked_against_the_combined_quantity(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business, stock: 3);
        Sanctum::actingAs($user);

        // 2 + 2 = 4 wanted, only 3 in stock. Each line alone looks fine.
        $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($variant, 2), $this->line($variant, 2)],
        ])->assertUnprocessable();

        $this->assertSame(0, Order::count());
        $this->assertSame(3, $this->stockOf($variant));
    }

    public function test_same_variant_on_two_lines_deducts_the_combined_quantity(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business, stock: 5);
        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($variant, 2), $this->line($variant, 2)],
        ])->assertCreated();

        $this->assertSame(1, $this->stockOf($variant));
    }

    public function test_preorders_skip_the_stock_check_and_do_not_deduct(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business, stock: 1);
        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'is_preorder' => true,
            'items'       => [$this->line($variant, 5)],
        ])->assertCreated();

        $this->assertTrue(Order::first()->is_preorder);
        $this->assertSame(1, $this->stockOf($variant));
    }
}
