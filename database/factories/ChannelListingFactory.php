<?php

namespace Database\Factories;

use App\Models\Channel;
use App\Models\ChannelListing;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChannelListing> */
class ChannelListingFactory extends Factory
{
    public function definition(): array
    {
        return ['channel_id' => Channel::factory(), 'variant_id' => Variant::factory(), 'external_variant_id' => fake()->unique()->numerify('##########')];
    }
}
