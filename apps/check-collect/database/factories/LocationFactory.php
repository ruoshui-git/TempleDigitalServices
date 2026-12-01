<?php

namespace Database\Factories;

use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Location> */
final class LocationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'public_id' => (string) Str::ulid(),
            'name' => 'Fictional collection box',
            'slug' => fake()->unique()->regexify('[a-z2-7]{10}'),
            'active' => true,
            'front_required' => false,
            'back_required' => false,
        ];
    }
}
