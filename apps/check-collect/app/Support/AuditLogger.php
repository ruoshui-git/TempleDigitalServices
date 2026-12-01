<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class AuditLogger
{
    private const array REVISION_FIELDS = ['revision', 'report_revision', 'generation', 'version'];
    private const array FLAGS = ['paused', 'front_required', 'back_required'];
    private const array STATES = [
        'active',
        'ended',
        'collecting',
        'under_review',
        'correction_requested',
        'awaiting_confirmation',
        'confirmed',
        'agreement_prepared',
        'document_review',
        'awaiting_signature',
        'signed',
        'completed',
        'draft',
        'submitted',
        'on_hold',
        'correction_required',
        'replacement_required',
        'accepted',
        'returned',
        'cancelled',
        'open',
        'prepared',
        'amended',
        'superseded',
        'signed_superseded',
        'not_received',
        'received',
        'returned_to_member',
        'unverified',
        'verified',
        'discrepancy',
    ];

    /**
     * For caller-controlled action, type and reason codes. Never pass free-form notes.
     *
     * @param array{actor_type: string, actor_id: int|string, action: string, subject_type: string, subject_public_id: string} $event
     * @param array<string, mixed> $changes
     */
    public static function record(
        array $event,
        array $changes = [],
        ?string $reason = null,
        ?string $requestId = null,
    ): void {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Audit writes require the mutation transaction.');
        }

        [
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_public_id' => $subjectPublicId,
        ] = $event;

        $requestId ??= (string) Str::ulid();

        foreach (array_filter(
            [$actorType, $action, $subjectType, $reason],
            static fn($code) => $code !== null,
        ) as $code) {
            if (preg_match('/^[a-z][a-z_.-]{0,63}$/D', $code) !== 1) {
                throw new InvalidArgumentException('Invalid audit code.');
            }
        }

        if (!is_int($actorId) && !Str::isUlid($actorId) || !Str::isUlid($subjectPublicId) || !Str::isUlid($requestId)) {
            throw new InvalidArgumentException('Invalid audit identifier.');
        }

        $allowed = array_filter(
            $changes,
            static fn(mixed $value, string|int $field): bool => match (true) {
                in_array($field, self::REVISION_FIELDS, true) => is_int($value) && $value >= 0,
                in_array($field, self::FLAGS, true) => is_bool($value),
                in_array($field, ['status', 'state', 'custody', 'verification'], true) => in_array(
                    $value,
                    self::STATES,
                    true,
                ),
                default => false,
            },
            ARRAY_FILTER_USE_BOTH,
        );

        DB::table('audit_events')->insert([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_public_id' => $subjectPublicId,
            'changes' => CanonicalJson::encode((object) $allowed),
            'reason' => $reason,
            'request_id' => $requestId,
            'created_at' => now(),
        ]);
    }
}
