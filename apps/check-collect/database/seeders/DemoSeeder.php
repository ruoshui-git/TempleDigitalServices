<?php

namespace Database\Seeders;

use App\Enums\StaffRole;
use App\Models\User;
use App\Support\Tx;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class DemoSeeder extends Seeder
{
    public const string MEMBER_SLUG = 'demochecks';

    public function run(): void
    {
        if (!app()->environment(['local', 'demo']) || config('tds.demo') !== true) {
            throw new RuntimeException('DemoSeeder requires APP_DEMO=true in a local or demo environment.');
        }

        $password = config('tds.demo_password');

        if (!is_string($password) || $password === '') {
            throw new RuntimeException('Set TDS_DEMO_PASSWORD before provisioning demo staff.');
        }

        Tx::write(static function () use ($password): void {
            foreach (StaffRole::cases() as $role) {
                $user = User::query()->firstOrNew(['email' => $role->value . '@cc.example.test']);
                $user->name = __('security.demo.' . $role->value);
                $user->role = $role;
                $user->email_verified_at = Date::now();
                $user->password = $password;
                $user->save();
            }

            DB::table('locations')->insertOrIgnore([
                'public_id' => (string) Str::ulid(),
                'slug' => self::MEMBER_SLUG,
                'name' => '演示收款点',
                'active' => true,
                'front_required' => true,
                'back_required' => true,
            ]);
            $purpose = ['name_zh' => '演示供养', 'name_en' => 'Sample offering'];
            if (!DB::table('purpose_categories')->where($purpose)->exists()) {
                DB::table('purpose_categories')->insert([
                    ...$purpose,
                    'public_id' => (string) Str::ulid(),
                    'active' => true,
                    'sort' => 0,
                ]);
            }
        });
    }
}
