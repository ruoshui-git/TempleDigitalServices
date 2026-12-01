<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\CheckView;
use App\CheckCollect\Data\Input;
use App\Models\Location;
use App\Models\PurposeCategory;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Catalog
{
    /** @return array<string, mixed> */
    public function location(User $actor, mixed $input, ?string $id = null): array
    {
        CheckCollectPolicy::admin($actor);
        $input = Input::object($input, ['name', 'active', 'required']);
        $required = Input::object($input['required'], ['front', 'back'], field: 'required');
        $values = [
            'name' => Input::text($input['name'], 'name', 120),
            'active' => Input::bool($input['active'], 'active'),
            'front_required' => Input::bool($required['front'], 'required.front'),
            'back_required' => Input::bool($required['back'], 'required.back'),
        ];

        return Tx::write(static function () use ($actor, $values, $id): array {
            $rows = DB::table('locations');
            if ($id === null) {
                $id = (string) Str::ulid();
                do {
                    $slug = self::slug();
                } while ((clone $rows)->where('slug', $slug)->exists());
                $rows->insert(['public_id' => $id, 'slug' => $slug, ...$values]);
            } else {
                if (!(clone $rows)->where('public_id', $id)->exists()) {
                    ContractError::Scope->fail();
                }
                (clone $rows)->where('public_id', $id)->update($values);
            }
            $location = Location::query()->where('public_id', $id)->firstOrFail();
            History::audit($actor, 'location', $id, 'save', [
                'front_required' => $location->front_required,
                'back_required' => $location->back_required,
            ]);

            return [
                'public_id' => $id,
                'name' => $location->name,
                'slug' => $location->slug,
                'active' => $location->active,
                'required' => ['front' => $location->front_required, 'back' => $location->back_required],
            ];
        });
    }

    /** @return array<string, mixed> */
    public function purpose(User $actor, mixed $input, ?string $id = null): array
    {
        CheckCollectPolicy::admin($actor);
        $input = Input::object($input, ['name_zh', 'name_en', 'active', 'sort']);
        $values = [
            'name_zh' => Input::text($input['name_zh'], 'name_zh', 120),
            'name_en' => Input::text($input['name_en'], 'name_en', 120),
            'active' => Input::bool($input['active'], 'active'),
            'sort' => Input::integer($input['sort'], 'sort', 0),
        ];

        return Tx::write(static function () use ($actor, $values, $id): array {
            $rows = DB::table('purpose_categories');
            if ($id === null) {
                $id = (string) Str::ulid();
                $rows->insert(['public_id' => $id, ...$values]);
            } else {
                if (!$rows->where('public_id', $id)->exists()) {
                    ContractError::Scope->fail();
                }
                $rows->update($values);
            }
            History::audit($actor, 'purpose', $id, 'save');

            return CheckView::category(PurposeCategory::query()->where('public_id', $id)->firstOrFail());
        });
    }

    private static function slug(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz234567';
        $slug = '';
        foreach (unpack('C*', random_bytes(10)) ?: [] as $byte) {
            $slug .= $alphabet[$byte & 31];
        }

        return $slug;
    }
}
