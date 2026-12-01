<?php

namespace App\ServiceDesk;

use App\Models\ServiceSession;
use App\Models\User;
use App\Models\Workstation;
use Illuminate\Support\Facades\DB;

final class SessionEvents
{
    public static function sequence(ServiceSession $session): int
    {
        return (int) DB::table('session_events')->where('session_id', $session->id)->max('seq');
    }

    /** @param array<string, mixed> $data */
    public static function record(ServiceSession $session, User|Workstation $actor, string $type, array $data): void
    {
        DB::table('session_events')->insert([
            'session_id' => $session->id,
            'seq' => self::sequence($session) + 1,
            'actor_type' => $actor instanceof User ? 'staff' : 'kiosk',
            'actor_public_id' => strtoupper($actor->public_id),
            'type' => $type,
            'data' => json_encode((object) $data, JSON_THROW_ON_ERROR),
            'created_at' => DeskState::now(),
        ]);
    }
}
