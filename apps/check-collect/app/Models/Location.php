<?php

namespace App\Models;

use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read string $name
 * @property-read string $slug
 * @property-read bool $active
 * @property-read bool $front_required
 * @property-read bool $back_required
 */
final class Location extends DomainRecord
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $table = 'locations';

    protected $hidden = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'front_required' => 'boolean',
            'back_required' => 'boolean',
        ];
    }
}
