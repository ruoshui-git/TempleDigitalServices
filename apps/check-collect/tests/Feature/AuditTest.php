<?php

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

it('lists paginated sanitized audit events using inclusive filters and stable ordering', function (): void {
    $admin = User::factory()->create(['role' => StaffRole::Admin]);
    $subject = strtoupper((string) Str::ulid());
    $stamp = '2026-01-02 10:00:00';
    $matching = [
        'actor_type' => 'staff',
        'actor_id' => strtoupper($admin->public_id),
        'subject_type' => 'session',
        'subject_public_id' => $subject,
        'action' => 'session.start',
        'changes' => '{"generation":1}',
        'reason' => null,
        'request_id' => strtoupper((string) Str::ulid()),
        'created_at' => $stamp,
    ];
    $lastRequest = strtoupper((string) Str::ulid());
    DB::table('audit_events')->insert([
        $matching,
        [...$matching, 'created_at' => '2026-01-01 10:00:00'],
        [...$matching, 'action' => 'session.end'],
        [...$matching, 'request_id' => $lastRequest],
    ]);
    $query = http_build_query([
        'filter' => ['action' => 'session.start', 'subject_public_id' => $subject, 'from' => $stamp, 'to' => $stamp],
        'page' => 1,
        'per_page' => 1,
        'sort' => 'created_at',
    ]);

    $this
        ->actingAs($admin)
        ->get('/admin/audit?' . $query)
        ->assertInertia(static fn(Assert $page) => $page
            ->component('Audit')
            ->where('page', 1)
            ->where('per_page', 1)
            ->where('total', 2)
            ->has('items', 1)
            ->has('items.0', static fn(Assert $event) => $event
                ->where('actor_type', 'staff')
                ->where('actor_public_id', strtoupper($admin->public_id))
                ->where('action', 'session.start')
                ->where('subject_type', 'session')
                ->where('subject_public_id', $subject)
                ->where('changes.generation', 1)
                ->where('reason_code', null)
                ->where('request_id', $lastRequest)
                ->where('created_at', $stamp)
                ->missing('id')
                ->missing('actor_id')));

    $this->getJson('/admin/audit?filter[unknown]=1')->assertUnprocessable();
    $this->getJson('/admin/audit?sort=id')->assertUnprocessable();
});
