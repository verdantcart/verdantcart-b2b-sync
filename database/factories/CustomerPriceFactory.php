<?php

namespace Database\Factories;

use App\Models\B2bCustomer;
use App\Models\CustomerPrice;
use App\Models\ProductSku;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerPrice>
 */
class CustomerPriceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'b2b_customer_id' => B2bCustomer::factory(),
            'product_sku_id' => ProductSku::factory(),
            'price' => fake()->randomFloat(2, 10, 500),
            'valid_from' => null,
            'valid_until' => null,
            'note' => null,
        ];
    }
}
