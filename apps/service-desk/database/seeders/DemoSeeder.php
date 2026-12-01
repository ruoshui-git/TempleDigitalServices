<?php

namespace Database\Seeders;

use App\Enums\StaffRole;
use App\Models\User;
use App\Support\Tx;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Date;
use RuntimeException;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment(['local', 'demo']) || config('tds.demo') !== true) {
            throw new RuntimeException('DemoSeeder requires APP_DEMO=true in a local or demo environment.');
        }

        $password = config('tds.demo_password');

        if (!is_string($password) || $password === '') {
            throw new RuntimeException('Set TDS_DEMO_PASSWORD before provisioning demo staff.');
        }

        $employee = Tx::write(static function () use ($password): User {
            foreach (StaffRole::cases() as $role) {
                $user = User::query()->firstOrNew(['email' => $role->value . '@sd.example.test']);
                $user->name = __('security.demo.' . $role->value);
                $user->role = $role;
                $user->email_verified_at = Date::now();
                $user->password = $password;
                $user->save();
            }

            return User::query()->where('email', 'employee@sd.example.test')->sole();
        });

        ServiceDeskDemo::seed($employee);
    }
}
