<?php

namespace App\Http\Middleware;

use App\Enums\StaffRole;
use App\Models\User;
use App\ServiceDesk\DeskError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DeskStaff
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        self::actor($request);

        return $next($request);
    }

    public static function actor(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User || !$user->hasVerifiedEmail()) {
            throw new DeskError('E-AUTH');
        }

        return $user;
    }

    public static function admin(Request $request): User
    {
        $actor = self::actor($request);

        return $actor->role === StaffRole::Admin ? $actor : throw new DeskError('E-CAPABILITY');
    }
}
