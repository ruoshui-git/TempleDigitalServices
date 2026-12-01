<?php

namespace App\Models;

use Database\Factories\PurposeCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read string $name_zh
 * @property-read string $name_en
 * @property-read bool $active
 * @property-read int $sort
 */
final class PurposeCategory extends DomainRecord
{
    /** @use HasFactory<PurposeCategoryFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'purpose_categories';

    protected $hidden = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }
}
