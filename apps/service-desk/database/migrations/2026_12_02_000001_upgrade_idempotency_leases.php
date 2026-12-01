<?php

use App\Support\Tx;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Kept inline so an independently deployed app can run its migrations.
        Tx::write(static fn() => DB::unprepared(<<<'SQL'
            -- Apply to either app immediately after M1 security tables, within one write transaction.
            ALTER TABLE idempotency_keys RENAME TO idempotency_keys_m1;
            CREATE TABLE idempotency_keys (
                id INTEGER PRIMARY KEY,
                principal_type TEXT NOT NULL,
                principal_id TEXT NOT NULL,
                action TEXT NOT NULL,
                resource_public_id TEXT NOT NULL,
                scope_version INTEGER NOT NULL DEFAULT 0 CHECK (scope_version >= 0),
                key TEXT NOT NULL,
                request_fingerprint TEXT NOT NULL CHECK (length(request_fingerprint) = 64),
                response TEXT CHECK (response IS NULL OR (json_valid(response) AND length(CAST(response AS BLOB)) <= 65536)),
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL CHECK (expires_at > created_at),
                locked_until INTEGER,
                owner_token TEXT CHECK (owner_token IS NULL OR length(owner_token) = 64),
                CHECK ((response IS NULL AND locked_until IS NOT NULL AND owner_token IS NOT NULL)
                    OR (response IS NOT NULL AND locked_until IS NULL AND owner_token IS NULL)),
                UNIQUE (principal_type, principal_id, action, resource_public_id, scope_version, key)
            );
            -- No M1 application route used reservations. Discard unfenced pending rows.
            -- Keep eligible completed foundation rows at scope_version=0. V1 action DTOs are new.
            INSERT INTO idempotency_keys (
                id, principal_type, principal_id, action, resource_public_id, scope_version, key,
                request_fingerprint, response, created_at, expires_at
            )
            SELECT id, principal_type, principal_id, action, resource_public_id, 0, key,
                request_fingerprint, response, created_at, expires_at
            FROM idempotency_keys_m1
            WHERE response IS NOT NULL AND length(CAST(response AS BLOB)) <= 65536
                AND expires_at > unixepoch();
            DROP TABLE idempotency_keys_m1;
            CREATE INDEX idempotency_keys_expires_at_index ON idempotency_keys(expires_at);
            SQL));
    }

    public function down(): void
    {
        throw new LogicException('Restore the pre-upgrade database backup to roll back idempotency leases.');
    }
};
