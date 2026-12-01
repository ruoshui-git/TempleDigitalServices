<?php

namespace Database\Seeders;

use App\CheckCollect\Fixtures\CheckPhotoFixtures;
use App\CheckCollect\Fixtures\DemoDataset;
use App\Enums\ReportKind;
use App\Enums\StaffRole;
use App\Models\Batch;
use App\Models\BatchReport;
use App\Models\Location;
use App\Models\User;
use App\Support\Tx;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Spatie\TemporaryDirectory\TemporaryDirectory;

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

        $directory = Storage::disk('local')->path('');
        File::ensureDirectoryExists($directory, 0o700);
        $lock = fopen($directory . '/demo-seeder.lock', 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Unable to open the private demo seeder lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('A Check Collect demo seed is already running.');
            }
            $this->seedDemo(new DemoDataset(), $password);
        } finally {
            fclose($lock);
        }
    }

    private function seedDemo(DemoDataset $dataset, #[SensitiveParameter] string $password): void
    {
        [$collector, $admin] = self::staff($password);
        $location = self::location();
        $baseline = Batch::query()
            ->where('location_id', $location->id)
            ->where('title', $dataset->batches['baseline']['title'])
            ->first();
        if ($baseline !== null) {
            // The last operation publishes this append-only report, even if later handed over.
            if (BatchReport::query()->where('batch_id', $baseline->id)->where(
                'kind',
                ReportKind::Amended->value,
            )->exists()) {
                return;
            }

            throw new RuntimeException(
                'Check Collect demo seeding was interrupted. Reset the demo database and private storage before retrying.',
            );
        }

        $font = self::photoFont();
        $purposes = self::purposes($dataset);
        $photos = TemporaryDirectory::make();
        $displayTimezone = Config::string('app.display_timezone');
        try {
            Config::set('app.display_timezone', 'UTC');
            CheckPhotoFixtures::write($photos->path(), $font, DemoDataset::photoDetails($dataset->all()));
            $batches = app(DemoBatches::class);
            $checks = new DemoChecks($dataset, $location, $collector, $purposes, $photos->path());
            $baseline = Date::withTestNow(DemoDataset::FIRST_DAY . ' 14:00:00 UTC', function () use (
                $batches,
                $dataset,
                $collector,
                $admin,
                $location,
                $checks,
            ): Batch {
                $batch = $batches->create($dataset, 'baseline', $collector, $location);
                $checks->seedExamples($admin);

                return $batch;
            });
            $batches->seed($dataset, $collector, $admin, $baseline, $checks);
        } finally {
            Config::set('app.display_timezone', $displayTimezone);
            $photos->delete();
        }
    }

    /** @return array{User, User} Collector and admin. */
    private static function staff(#[SensitiveParameter] string $password): array
    {
        return Tx::write(static function () use ($password): array {
            $users = [];
            foreach (StaffRole::cases() as $role) {
                $user = User::query()->firstOrNew(['email' => $role->value . '@cc.example.test']);
                $user->name = __('security.demo.' . $role->value);
                $user->role = $role;
                $user->email_verified_at ??= Date::now();
                if (!$user->exists || !Hash::check($password, $user->getAuthPassword())) {
                    $user->password = $password;
                }
                $user->save();
                $users[$role->value] = $user;
            }

            return [$users[StaffRole::Collector->value], $users[StaffRole::Admin->value]];
        });
    }

    private static function location(): Location
    {
        return Tx::write(static function (): Location {
            DB::table('locations')->insertOrIgnore([
                'public_id' => (string) Str::ulid(),
                'slug' => self::MEMBER_SLUG,
                'name' => '演示收款点',
                'active' => true,
                'front_required' => true,
                'back_required' => true,
            ]);

            return Location::query()->where('slug', self::MEMBER_SLUG)->sole();
        });
    }

    /** @return array<string, string> */
    private static function purposes(DemoDataset $dataset): array
    {
        return Tx::write(static function () use ($dataset): array {
            $purposes = [];
            foreach ($dataset->categories as $key => $names) {
                $table = DB::table('purpose_categories');
                $id = (clone $table)->where($names)->value('public_id');
                if ($id === null) {
                    $id = (string) Str::ulid();
                    $table->insert([
                        ...$names,
                        'public_id' => $id,
                        'active' => true,
                        'sort' => count($purposes),
                    ]);
                }
                $purposes[$key] = $id;
            }

            return $purposes;
        });
    }

    private static function photoFont(): string
    {
        $fonts = [Config::string('laravel-pdf.fonts.regular'), Config::string('laravel-pdf.fonts.bold')];
        if (!function_exists('imagettftext') || count(array_filter($fonts, is_readable(...))) !== count($fonts)) {
            throw new RuntimeException(
                'Check Collect demo seeding requires GD with FreeType and both locked Noto Sans CJK SC fonts.',
            );
        }

        return $fonts[0];
    }
}
