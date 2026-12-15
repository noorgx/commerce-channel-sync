<?php

namespace Database\Factories;

use App\Models\Channel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Channel> */
class ChannelFactory extends Factory
{
    public function definition(): array
    {
        return ['code' => fake()->unique()->randomElement(['shopify', 'tiktok', 'amazon']), 'name' => fake()->company()];
    }
}
