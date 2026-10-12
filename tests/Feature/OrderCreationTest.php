<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsShops;
use Tests\TestCase;

class OrderCreationTest extends TestCase
{
    use RefreshDatabase, BuildsShops;

    public function test_guests_cannot_create_orders(): void
    {
        $this->postJson('/api/orders', [])->assertUnauthorized();
    }

    public function test_creates_order_with_items_for_the_sellers_business(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business, stock: 10, price: 500);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($variant, 2)],
        ]);

        $response->assertCreated()
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonCount(1, 'items');

        $order = Order::first();
        $this->assertSame($business->id, $order->business_id);
        $this->assertSame('pending', $order->order_status);
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame(1, OrderItem::where('order_id', $order->id)->count());
    }

    public function test_totals_are_computed_by_the_server_from_unit_price_and_quantity(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $a = $this->makeVariant($business, price: 500, name: 'Shirt');
        $b = $this->makeVariant($business, price: 300, name: 'Cap');
        Sanctum::actingAs($user);

        // The client claims a subtotal of 1 per line — it must be ignored.
        $items = [
            array_merge($this->line($a, 2), ['subtotal' => 1]),
            array_merge($this->line($b, 1), ['subtotal' => 1]),
        ];

        $this->postJson('/api/orders', [
            'customer_id'     => $customer->id,
            'items'           => $items,
            'delivery_charge' => 60,
            'discount'        => 10,
        ])->assertCreated();

        $order = Order::first();
        // (500 x 2) + (300 x 1) = 1300 subtotal; + 60 delivery - 10 discount
        $this->assertEquals(1300, $order->subtotal);
        $this->assertEquals(1350, $order->total_amount);
        $this->assertEquals([1000, 300], OrderItem::orderBy('id')->pluck('subtotal')->map(fn($v) => (float) $v)->all());
    }

    public function test_payment_and_courier_details_are_saved(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business);
        Sanctum::actingAs($user);

        $this->postJson('/api/orders', [
            'customer_id'       => $customer->id,
            'items'             => [$this->line($variant, 1)],
            'payment_status'    => 'partial',
            'payment_method'    => 'bkash',
            'payment_reference' => 'TRX123',
            'paid_amount'       => 200,
            'courier_name'      => 'pathao',
            'source_channel'    => 'messenger',
        ])->assertCreated();

        $order = Order::first();
        $this->assertSame('partial', $order->payment_status);
        $this->assertSame('bkash', $order->payment_method);
        $this->assertSame('TRX123', $order->payment_reference);
        $this->assertEquals(200, $order->paid_amount);
        $this->assertSame('pathao', $order->courier_name);
        $this->assertSame('messenger', $order->source_channel);
    }

    public function test_requires_a_customer_and_at_least_one_valid_item(): void
    {
        [$user, $business] = $this->makeSeller();
        $customer = $this->makeCustomer($business);
        $variant  = $this->makeVariant($business);
        Sanctum::actingAs($user);

        $this->postJson('/api/orders', ['items' => [$this->line($variant, 1)]])
            ->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $this->postJson('/api/orders', ['customer_id' => $customer->id, 'items' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->postJson('/api/orders', [
            'customer_id' => $customer->id,
            'items'       => [$this->line($variant, 0)],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');

        $this->assertSame(0, Order::count());
    }

    // ── Cross-seller isolation ───────────────────────────────────────────────

    public function test_cannot_create_an_order_for_another_sellers_customer(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [, $businessB]       = $this->makeSeller('B');
        $variantA         = $this->makeVariant($businessA);
        $customerOfB      = $this->makeCustomer($businessB);
        Sanctum::actingAs($userA);

        $this->postJson('/api/orders', [
            'customer_id' => $customerOfB->id,
            'items'       => [$this->line($variantA, 1)],
        ])->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $this->assertSame(0, Order::count());
        $this->assertSame(10, $this->stockOf($variantA));
    }

    public function test_cannot_order_another_sellers_product_or_touch_their_stock(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [, $businessB]       = $this->makeSeller('B');
        $customerA        = $this->makeCustomer($businessA);
        $variantOfB       = $this->makeVariant($businessB, stock: 10);
        Sanctum::actingAs($userA);

        $this->postJson('/api/orders', [
            'customer_id' => $customerA->id,
            'items'       => [$this->line($variantOfB, 3)],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.product_variant_id');

        $this->assertSame(0, Order::count());
        $this->assertSame(10, $this->stockOf($variantOfB));
    }

    public function test_sellers_only_see_and_open_their_own_orders(): void
    {
        [$userA, $businessA] = $this->makeSeller('A');
        [, $businessB]       = $this->makeSeller('B');

        $orderOfB = Order::create([
            'business_id'  => $businessB->id,
            'customer_id'  => $this->makeCustomer($businessB)->id,
            'total_amount' => 100,
        ]);
        $orderOfA = Order::create([
            'business_id'  => $businessA->id,
            'customer_id'  => $this->makeCustomer($businessA)->id,
            'total_amount' => 100,
        ]);
        Sanctum::actingAs($userA);

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $orderOfA->id);

        $this->getJson("/api/orders/{$orderOfB->id}")->assertForbidden();
    }
}
