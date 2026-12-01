<?php

namespace App\Policies;

use App\Enums\StaffRole;
use App\Models\User;

class StaffPolicy
{
    public function dashboard(User $user): bool
    {
        return in_array($user->role, StaffRole::cases(), true);
    }

    public function audit(User $user): bool
    {
        return $user->role === StaffRole::Admin;
    }

    public function diagnostics(User $user): bool
    {
        return $user->role === StaffRole::Admin;
    }

    public function collector(User $user): bool
    {
        return $user->role === StaffRole::Collector;
    }

    public function secretary(User $user): bool
    {
        return $user->role === StaffRole::Secretary;
    }
}
