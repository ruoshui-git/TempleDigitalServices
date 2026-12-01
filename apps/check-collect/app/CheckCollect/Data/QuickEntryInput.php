<?php

namespace App\CheckCollect\Data;

use App\CheckCollect\ContractError;
use App\Enums\Custody;
use App\Enums\Verification;
use SensitiveParameter;

final readonly class QuickEntryInput
{
    /** @param array<string, int|string|null> $values */
    // Keep the independently validated scope, revision, and payload explicit at this boundary.
    // @mago-expect lint:excessive-parameter-list
    private function __construct(
        public string $location,
        public array $values,
        public Custody $custody,
        public Verification $verification,
        public ?string $note,
        public bool $accept,
        public ?string $predecessor,
        public ?string $duplicateReason,
    ) {}

    public static function from(#[SensitiveParameter] mixed $input): self
    {
        $data = Input::object($input, [
            'location_public_id',
            'values',
            'custody',
            'verification',
            'accept',
            'replaces_check_id',
            'override',
            'attestation',
        ]);
        $custody = match ($data['custody']) {
            'not_received' => Custody::NotReceived,
            'received' => Custody::Received,
            default => Input::invalid('custody'),
        };
        [$verification, $note] = self::verification($data['verification'], true);
        if ($custody !== Custody::Received && $verification !== Verification::Unverified) {
            ContractError::Transition->fail();
        }
        Input::intent(Input::object($data['attestation'], ['intent'])['intent'], 'attestation.intent');

        return new self(
            Input::id($data['location_public_id'], 'location_public_id'),
            CheckValues::staff($data['values']),
            $custody,
            $verification,
            $note,
            Input::bool($data['accept'], 'accept'),
            $data['replaces_check_id'] === null ? null : Input::id($data['replaces_check_id'], 'replaces_check_id'),
            self::override($data['override']),
        );
    }

    private static function override(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $override = Input::object($value, ['warning', 'reason'], field: 'override');
        if ($override['warning'] !== 'possible_duplicate') {
            Input::invalid('override.warning');
        }

        return Input::text($override['reason'], 'reason', 500);
    }

    /** @return array{Verification, ?string} */
    public static function verification(mixed $input, bool $quick = false): array
    {
        $input = Input::object($input, ['verification', 'note'], field: 'verification');
        $value = match ($input['verification']) {
            'verified' => Verification::Verified,
            'discrepancy' => Verification::Discrepancy,
            'unverified' => $quick ? Verification::Unverified : Input::invalid('verification'),
            default => Input::invalid('verification'),
        };
        if ($value !== Verification::Discrepancy && $input['note'] !== null) {
            Input::invalid('note');
        }

        return [$value, $value === Verification::Discrepancy ? Input::text($input['note'], 'note', 500) : null];
    }
}
