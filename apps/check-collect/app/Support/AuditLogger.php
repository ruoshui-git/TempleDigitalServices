<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class AuditLogger
{
    private const array ACTOR_TYPES = ['staff', 'member', 'system'];
    private const array SUBJECT_TYPES = ['session', 'check', 'batch', 'location', 'purpose'];
    private const array ACTIONS = [
        'session.start',
        'session.end',
        'session.takeover',
        'check.create',
        'check.edit',
        'check.photo',
        'check.submit',
        'check.quick_entry',
        'check.hold',
        'check.require_correction',
        'check.require_replacement',
        'check.stage',
        'check.promote',
        'check.accept',
        'check.return',
        'check.cancel',
        'check.receive',
        'check.verify',
        'check.dismiss_duplicate',
        'check.issue_grant',
        'check.redeem',
        'check.replacement_start',
        'check.purge',
        'check.membership',
        'batch.create',
        'batch.edit',
        'batch.membership',
        'batch.prepare',
        'batch.reopen',
        'batch.submit',
        'batch.amend',
        'batch.handover',
        'batch.archive',
        'location.save',
        'purpose.save',
    ];
    private const array REASON_CODES_BY_ACTION = [
        'session.end' => ['admin_intervention'],
        'session.takeover' => ['admin_intervention'],
    ];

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
     * Record an allowlisted reason code. Required human reasons belong in the protected domain record.
     *
     * @param array{actor_type: string, actor_id: int|string, action: string, subject_type: string, subject_public_id: string} $event
     * @param array<string, mixed> $changes
     */
    public static function record(
        array $event,
        array $changes = [],
        ?string $reason = null,
        ?string $requestId = null,
    ): int {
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

        if (
            !in_array($actorType, self::ACTOR_TYPES, true)
            || !in_array($subjectType, self::SUBJECT_TYPES, true)
            || !in_array($action, self::ACTIONS, true)
            || $reason !== null && !in_array($reason, self::REASON_CODES_BY_ACTION[$action] ?? [], true)
        ) {
            throw new InvalidArgumentException('Invalid audit code.');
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

        return (int) DB::table('audit_events')->insertGetId([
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
