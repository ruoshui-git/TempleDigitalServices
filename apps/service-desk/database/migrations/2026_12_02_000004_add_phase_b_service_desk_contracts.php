<?php

use App\Support\Tx;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class() extends Migration {
    public $withinTransaction = false;

    private const string EXTERNAL_COLUMNS = 'key, name_zh, name_en, url, origin, mode, status, note';

    public function up(): void
    {
        Tx::write(static function (): void {
            DB::statement(
                'ALTER TABLE registrations ADD COLUMN cancel_reason TEXT CHECK (length(cancel_reason) <= 500)',
            );
            DB::statement('ALTER TABLE external_apps RENAME TO external_apps_legacy');
            self::createExternalApps(<<<'SQL'
                ,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26
                    AND substr(public_id, 1, 1) GLOB '[0-7]'
                    AND public_id NOT GLOB '*[^0-9A-HJKMNP-TV-Z]*')
                SQL);

            foreach (DB::table('external_apps_legacy')->orderBy('key')->cursor() as $entry) {
                DB::table('external_apps')->insert([
                    ...((array) $entry),
                    'public_id' => strtoupper((string) Str::ulid()),
                ]);
            }
            DB::statement('DROP TABLE external_apps_legacy');
        });
    }

    public function down(): void
    {
        Tx::write(static function (): void {
            DB::statement('ALTER TABLE registrations DROP COLUMN cancel_reason');
            DB::statement('ALTER TABLE external_apps RENAME TO external_apps_v13');
            self::createExternalApps('');
            $columns = self::EXTERNAL_COLUMNS;
            DB::statement("INSERT INTO external_apps ($columns) SELECT $columns FROM external_apps_v13");
            DB::statement('DROP TABLE external_apps_v13');
        });
    }

    private static function createExternalApps(string $publicId): void
    {
        DB::statement(<<<SQL
            CREATE TABLE external_apps (
                key TEXT PRIMARY KEY NOT NULL,
                name_zh TEXT NOT NULL,
                name_en TEXT NOT NULL,
                url TEXT,
                origin TEXT,
                mode TEXT NOT NULL CHECK (mode IN ('iframe', 'top_level')),
                status TEXT NOT NULL CHECK (status IN ('active', 'blocked')),
                note TEXT$publicId,
                CHECK (key <> 'chmeetings-test' OR (url IS NULL AND origin IS NULL AND mode = 'iframe')),
                CHECK ((url IS NULL) = (origin IS NULL))
            )
            SQL);
    }
};
