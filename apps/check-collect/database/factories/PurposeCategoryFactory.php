<?php

namespace Database\Factories;

use App\Models\PurposeCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PurposeCategory> */
final class PurposeCategoryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'public_id' => (string) Str::ulid(),
            'name_zh' => '演示捐款',
            'name_en' => 'Fictional donation',
            'active' => true,
            'sort' => 0,
        ];
    }
}
