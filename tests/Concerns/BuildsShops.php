<?php

namespace Tests\Concerns;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;

/**
 * Builds the rows a test needs: a seller with a business, their customers,
 * and products/variants with stock. Everything is created for ONE business at
 * a time so cross-seller tests can build two shops side by side.
 */
trait BuildsShops
{
    /** @return array{0: User, 1: Business} */
    protected function makeSeller(string $name = 'Shop'): array
    {
        $user = User::factory()->create();
        $business = Business::create([
            'user_id' => $user->id,
            'name'    => $name,
        ]);

        return [$user, $business];
    }

    protected function makeCustomer(Business $business, array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'business_id'      => $business->id,
            'name'             => 'Rahim Uddin',
            'phone'            => '01711111111',
            'email'            => null,
            'delivery_address' => 'House 1, Road 2, Dhanmondi, Dhaka',
        ], $overrides));
    }

    /** A product with one variant holding $stock units. */
    protected function makeVariant(Business $business, int $stock = 10, float $price = 500, string $name = 'T-Shirt'): ProductVariant
    {
        $product = Product::create([
            'business_id' => $business->id,
            'name'        => $name,
            'base_price'  => $price,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'color'      => 'Black',
            'size'       => 'M',
            'price'      => $price,
        ]);

        Inventory::create([
            'product_variant_id' => $variant->id,
            'quantity'           => $stock,
        ]);

        return $variant;
    }

    /** Save one courier's settings for a business, as Settings → Couriers would. */
    protected function setCourier(Business $business, string $courier, array $config): Business
    {
        $all = $business->courier_credentials ?? [];
        $all[$courier] = $config;
        $business->courier_credentials = $all;
        $business->save();

        return $business;
    }

    /** A pending order with one line item, ready to be booked with a courier. */
    protected function makeOrder(Business $business, ?string $courier = 'steadfast', array $overrides = []): Order
    {
        $variant = $this->makeVariant($business, stock: 5, price: 500);

        $order = Order::create(array_merge([
            'business_id'  => $business->id,
            'customer_id'  => $this->makeCustomer($business)->id,
            'courier_name' => $courier,
            'subtotal'     => 1000,
            'total_amount' => 1000,
        ], $overrides));

        $order->items()->create([
            'product_variant_id' => $variant->id,
            'quantity'           => 2,
            'unit_price'         => 500,
            'subtotal'           => 1000,
        ]);

        return $order;
    }

    protected function stockOf(ProductVariant $variant): int
    {
        return (int) Inventory::where('product_variant_id', $variant->id)->value('quantity');
    }

    /** One line item in the shape the frontend sends. */
    protected function line(ProductVariant $variant, int $quantity, ?float $unitPrice = null): array
    {
        $unitPrice ??= (float) $variant->price;

        return [
            'product_variant_id' => $variant->id,
            'quantity'           => $quantity,
            'unit_price'         => $unitPrice,
            'subtotal'           => $unitPrice * $quantity,
        ];
    }
}
