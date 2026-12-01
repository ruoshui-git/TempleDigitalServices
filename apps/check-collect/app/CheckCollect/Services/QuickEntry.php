<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\ContractError;
use App\CheckCollect\Data\Input;
use App\CheckCollect\Data\QuickEntryInput;
use App\Enums\PhotoSide;
use App\Models\Check;
use App\Models\Location;
use App\Models\User;
use App\Policies\CheckCollectPolicy;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

final class QuickEntry
{
    /** @param array<string, string> $imageBytes */
    public function quickEntry(
        User $actor,
        #[SensitiveParameter]
        mixed $input,
        #[SensitiveParameter]
        array $imageBytes = [],
    ): Check {
        CheckCollectPolicy::collector($actor);
        $entry = $input instanceof QuickEntryInput ? $input : QuickEntryInput::from($input);
        $paths = [];
        $photos = [];
        try {
            foreach ($imageBytes as $side => $raw) {
                if (PhotoSide::tryFrom($side) === null) {
                    Input::invalid('images');
                }
                $photo = ImageContent::normalizePhoto($raw);
                $paths[] = $path = PrivateAssets::store('images', $photo['bytes']);
                $photos[$side] = CheckCorrections::photoMetadata($photo, $path);
            }

            return Tx::write(static function () use ($actor, $entry, $photos): Check {
                $location = Location::query()
                    ->where('public_id', $entry->location)
                    ->where('active', true)
                    ->first() ?? ContractError::Scope->fail();
                $predecessor = $entry->predecessor === null
                    ? null
                    : CheckCollectPolicy::check($actor, $entry->predecessor);
                if ($predecessor !== null) {
                    CheckRecords::successorGuard($predecessor, issuedGrant: false);
                    if ($predecessor->location_id !== $location->id) {
                        ContractError::Transition->fail();
                    }
                }
                CheckCorrections::activePurpose($entry->values);
                $check = CheckRecords::create($location, $actor, (string) Str::ulid(), $entry->values, $predecessor);
                $version = CheckVersions::version($check);
                foreach ($photos as $side => $metadata) {
                    CheckVersions::replacePhoto($version, PhotoSide::from($side), $metadata, $actor);
                }
                $evidence = CheckEvidence::evidence(
                    $check,
                    $version,
                    CheckEvidence::acknowledgment($check, $version, $actor),
                    $actor,
                );
                $duplicates = CheckRecords::duplicate($check);
                if ($entry->duplicateReason !== null) {
                    if ($duplicates['possible_duplicate_of_id'] === null) {
                        ContractError::Transition->fail();
                    }
                    $duplicates['duplicate_dismissed_by'] = $actor->id;
                }
                DB::table('checks')
                    ->where('id', $check->id)
                    ->update([
                        ...$duplicates,
                        'custody' => $entry->custody->value,
                        'verification' => $entry->verification->value,
                        'verification_note' => $entry->note,
                        'current_evidence_id' => $evidence,
                        'submitted_at' => Input::now(),
                    ]);
                if ($entry->accept) {
                    DB::table('checks')
                        ->where('id', $check->id)
                        ->update(CheckTransitions::acceptance($check->refresh(), $actor));
                }
                $check->refresh();
                History::check($check, $actor, 'quick_entry', $entry->duplicateReason);

                return $check;
            });
        } finally {
            PrivateAssets::deleteUnreferenced($paths);
        }
    }
}
