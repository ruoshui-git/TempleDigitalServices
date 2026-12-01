<?php

namespace App\ServiceDesk;

use App\Enums\RegistrationState;
use App\Enums\ScreenType;
use App\Enums\StaffRole;
use App\Models\Registration;
use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Support\Facades\Date;
use stdClass;

final class DeskState
{
    public static function now(): string
    {
        return Date::now()->utc()->format('Y-m-d H:i:s');
    }

    public static function canRead(User $user, ServiceSession $session): bool
    {
        return $user->id === $session->employee_id || $user->role === StaffRole::Admin;
    }

    /** @return array<string, mixed> */
    public static function workstation(Workstation $station, User $staff): array
    {
        $age = $station->last_seen_at === null
            ? INF
            : Date::now()->getTimestamp() - Date::parse($station->last_seen_at, 'UTC')->getTimestamp();
        $session = $station->activeSession;
        $canRead = $session !== null && self::canRead($staff, $session);

        return [
            'public_id' => $station->public_id,
            'name' => $station->name,
            'generation' => $station->session_generation,
            'last_seen_at' => $station->last_seen_at,
            'presence' => match (true) {
                $age <= 5 => 'online',
                $age <= 30 => 'stale',
                default => 'offline',
            },
            'paired' => $station->device_expires_at !== null && $station->device_expires_at > self::now(),
            'active_session' => $session === null
                ? null
                : [
                    'public_id' => $canRead ? $session->public_id : null,
                    'revision' => $canRead ? $session->revision : null,
                    'own' => $session->employee_id === $staff->id,
                ],
        ];
    }

    /** @return array<string, mixed> */
    public static function conflict(Workstation $station, User $staff): array
    {
        $session = $station->activeSession;

        return [
            'workstation' => self::workstation($station, $staff),
            'state' => $session !== null && self::canRead($staff, $session) ? self::staff($session) : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function result(Workstation $station, User $staff): array
    {
        return ['workstation' => self::workstation($station, $staff), 'kiosk' => self::idle($station)];
    }

    /** @return array<string, mixed> */
    public static function kiosk(Workstation $station): array
    {
        return $station->activeSession === null ? self::idle($station) : self::active($station->activeSession);
    }

    /** @return array<string, mixed> */
    public static function idle(Workstation $station): array
    {
        return [
            'generation' => $station->session_generation,
            'screen' => Presentations::manual(
                ScreenType::Welcome,
                new stdClass(),
                $station->public_id,
                $station->generation_changed_at,
            ),
        ];
    }

    /** @return array<string, mixed> */
    public static function active(ServiceSession $session): array
    {
        $screen = $session->screen;
        $wire = (object) [
            'screen_id' => $screen->screen_id,
            'type' => $screen->type,
            'origin' => $screen->origin,
            'payload' => $screen->payload,
            'presented_at' => $screen->presented_at,
        ];
        if ($screen->type === ScreenType::ExternalApp->value) {
            /** @var stdClass $payload */
            $payload = $screen->payload;
            $wire->payload = (object) [
                ...((array) $payload),
                'phase' => ($screen->launch_consumed_at ?? null) === null ? 'ready' : 'return_pending',
                'return_requested' => ($screen->return_requested_at ?? null) !== null,
            ];
        }

        return [
            'generation' => $session->generation,
            'revision' => $session->revision,
            'screen' => $wire,
            'draft_seq' => $session->draft_seq,
            'answered' => $session->response !== null,
        ];
    }

    /** @return array<string, mixed> */
    public static function draft(ServiceSession $session): array
    {
        return [
            'screen_id' => $session->screen->screen_id,
            'draft_seq' => $session->draft_seq,
            'draft' => $session->draft,
        ];
    }

    /** @return array<string, mixed> */
    public static function staff(ServiceSession $session): array
    {
        $registration = Registration::query()
            ->where('session_id', $session->id)
            ->where('state', '<>', RegistrationState::Cancelled->value)
            ->orderByRaw("state = 'completed'")
            ->latest('id')
            ->first();

        return [
            'kiosk' => self::active($session),
            'session' => [
                'public_id' => $session->public_id,
                'workstation_public_id' => $session->workstation->public_id,
                'employee_public_id' => strtoupper($session->employee->public_id),
                'generation' => $session->generation,
                'status' => $session->status->value,
                'revision' => $session->revision,
                'started_at' => $session->started_at,
                'ended_at' => $session->ended_at,
                'end_reason' => $session->end_reason,
            ],
            'registration' => $registration === null ? null : RegistrationView::summary($registration),
            'draft' => self::draft($session),
            'response' => $session->last_response,
            'event_seq' => SessionEvents::sequence($session),
        ];
    }
}
