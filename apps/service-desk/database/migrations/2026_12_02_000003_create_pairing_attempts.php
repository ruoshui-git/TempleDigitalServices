<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE pairing_attempts (
                key TEXT NOT NULL PRIMARY KEY CHECK (length(key) = 64),
                hits INTEGER NOT NULL CHECK (hits > 0),
                expires_at INTEGER NOT NULL
            ) WITHOUT ROWID
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE pairing_attempts');
    }
};
