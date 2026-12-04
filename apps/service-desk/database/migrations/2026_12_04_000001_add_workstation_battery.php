<?php

use App\Support\Tx;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Attach the cross-column check to the last column so SQLite can add it in place.
        Tx::write(static fn() => DB::unprepared(<<<'SQL'
            ALTER TABLE workstations ADD COLUMN battery_level INTEGER CHECK (battery_level BETWEEN 0 AND 100);
            ALTER TABLE workstations ADD COLUMN battery_charging INTEGER CHECK (battery_charging IN (0, 1));
            ALTER TABLE workstations ADD COLUMN battery_reported_at TEXT
                CHECK ((battery_level IS NULL) = (battery_charging IS NULL) AND (battery_level IS NULL) = (battery_reported_at IS NULL));
            SQL));
    }

    public function down(): void
    {
        Tx::write(static fn() => DB::unprepared(<<<'SQL'
            ALTER TABLE workstations DROP COLUMN battery_reported_at;
            ALTER TABLE workstations DROP COLUMN battery_charging;
            ALTER TABLE workstations DROP COLUMN battery_level;
            SQL));
    }
};
