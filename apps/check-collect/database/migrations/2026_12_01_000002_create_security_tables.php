<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('idempotency_keys', static function (Blueprint $table): void {
            $table->id();
            $table->string('principal_type');
            $table->string('principal_id');
            $table->string('action');
            $table->string('resource_public_id');
            $table->string('key');
            $table->char('request_fingerprint', 64);
            $table->json('response')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at')->index();
            $table->unique([
                'principal_type',
                'principal_id',
                'action',
                'resource_public_id',
                'key',
            ], 'idempotency_scope_key_unique');
        });

        Schema::create('audit_events', static function (Blueprint $table): void {
            $table->id();
            $table->string('actor_type');
            $table->string('actor_id');
            $table->string('action');
            $table->string('subject_type');
            $table->char('subject_public_id', 26);
            $table->json('changes');
            $table->string('reason')->nullable();
            $table->char('request_id', 26);
            $table->timestamp('created_at');
            $table->index(['subject_type', 'subject_public_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_events_no_update
            BEFORE UPDATE ON audit_events BEGIN
                SELECT RAISE(ABORT, 'audit events are append-only');
            END;
            CREATE TRIGGER audit_events_no_replace
            BEFORE INSERT ON audit_events
            WHEN EXISTS (SELECT 1 FROM audit_events WHERE id = NEW.id) BEGIN
                SELECT RAISE(ABORT, 'audit events are append-only');
            END;
            CREATE TRIGGER audit_events_no_delete
            BEFORE DELETE ON audit_events BEGIN
                SELECT RAISE(ABORT, 'audit events are append-only');
            END;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('idempotency_keys');
    }
};
