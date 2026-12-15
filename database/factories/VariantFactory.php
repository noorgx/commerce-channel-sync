<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Variant> */
class VariantFactory extends Factory
{
    public function definition(): array
    {
        return ['product_id' => Product::factory(), 'sku' => strtoupper(fake()->unique()->bothify('SKU-####-??')), 'title' => fake()->word()];
    }
}
