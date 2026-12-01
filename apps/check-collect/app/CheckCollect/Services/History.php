<?php

namespace App\CheckCollect\Services;

use App\CheckCollect\Data\CheckValues;
use App\Enums\CheckStatus;
use App\Models\Check;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;

final class History
{
    /** @return list<string> */
    public static function correctionFields(Check $check): array
    {
        $fields = DB::table('check_events')
            ->join('audit_events', 'audit_events.id', '=', 'check_events.audit_event_id')
            ->where('check_events.check_id', $check->id)
            ->where('audit_events.action', 'check.require_correction')
            ->orderByDesc('check_events.seq')
            ->value('check_events.affected_fields');

        return (
            is_string($fields)
                ? array_values(array_intersect(CheckValues::MATERIAL, (array) json_decode($fields, true)))
                : []
        );
    }

    /** @param list<string>|null $fields */
    public static function check(
        Check $check,
        User|string $actor,
        string $action,
        ?string $reason = null,
        ?array $fields = null,
    ): void {
        $audit = self::audit($actor, 'check', $check->public_id, $action, [
            'status' => $check->status->value,
            'custody' => $check->custody->value,
            'verification' => $check->verification->value,
            'revision' => $check->revision,
            'version' => $check->current_version,
        ]);
        if ($check->status !== CheckStatus::Draft) {
            $events = DB::table('check_events')->where('check_id', $check->id);
            $events->insert([
                'check_id' => $check->id,
                'seq' => (int) $events->max('seq') + 1,
                'audit_event_id' => $audit,
                'reason' => $reason,
                'affected_fields' => $fields === null ? null : CanonicalJson::encode($fields),
            ]);
        }
    }

    /** @param array<string, mixed> $changes */
    public static function audit(
        User|string $actor,
        string $subject,
        string $publicId,
        string $action,
        array $changes = [],
    ): int {
        return AuditLogger::record([
            'actor_type' => $actor instanceof User ? 'staff' : 'member',
            'actor_id' => $actor instanceof User ? strtoupper($actor->public_id) : $actor,
            'action' => $subject . '.' . $action,
            'subject_type' => $subject,
            'subject_public_id' => $publicId,
        ], $changes);
    }
}
