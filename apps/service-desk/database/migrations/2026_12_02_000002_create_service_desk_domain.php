<?php

use App\Support\Tx;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Preserve the frozen SQLite checks, foreign keys and partial indexes verbatim.
        Tx::write(static fn() => DB::unprepared(<<<'SQL'
            CREATE TABLE workstations (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                name TEXT NOT NULL,
                device_token_hash TEXT UNIQUE CHECK (length(device_token_hash) = 64),
                paired_at TEXT,
                device_expires_at TEXT,
                last_seen_at TEXT,
                session_generation INTEGER NOT NULL DEFAULT 0 CHECK (session_generation >= 0),
                generation_changed_at TEXT NOT NULL,
                active_session_id INTEGER,
                CHECK ((device_token_hash IS NULL) = (device_expires_at IS NULL)),
                CHECK ((device_token_hash IS NULL) = (paired_at IS NULL)),
                FOREIGN KEY (id, session_generation, active_session_id) REFERENCES service_sessions(workstation_id, generation, id) ON DELETE RESTRICT
            );
            CREATE TABLE workstation_pairings (
                id INTEGER PRIMARY KEY,
                workstation_id INTEGER NOT NULL REFERENCES workstations(id) ON DELETE RESTRICT,
                code_hash TEXT NOT NULL UNIQUE CHECK (length(code_hash) = 64),
                expires_at TEXT NOT NULL,
                consumed_at TEXT
            );
            CREATE TABLE service_sessions (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                workstation_id INTEGER NOT NULL REFERENCES workstations(id) ON DELETE RESTRICT,
                generation INTEGER NOT NULL CHECK (generation > 0),
                employee_id INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                status TEXT NOT NULL CHECK (status IN ('active', 'ended')),
                revision INTEGER NOT NULL CHECK (revision >= 1),
                screen TEXT NOT NULL CHECK (json_valid(screen)),
                draft TEXT CHECK (draft IS NULL OR json_valid(draft)),
                draft_seq INTEGER NOT NULL DEFAULT 0 CHECK (draft_seq >= 0),
                response TEXT CHECK (response IS NULL OR json_valid(response)),
                last_response TEXT CHECK (last_response IS NULL OR json_valid(last_response)),
                started_at TEXT NOT NULL,
                ended_at TEXT,
                end_reason TEXT,
                CHECK ((status = 'ended') = (ended_at IS NOT NULL)),
                CHECK ((status = 'ended') = (end_reason IS NOT NULL)),
                UNIQUE (workstation_id, generation),
                UNIQUE (workstation_id, generation, id)
            );
            CREATE UNIQUE INDEX service_sessions_one_active ON service_sessions(workstation_id) WHERE status = 'active';

            CREATE TABLE session_events (
                session_id INTEGER NOT NULL REFERENCES service_sessions(id) ON DELETE RESTRICT,
                seq INTEGER NOT NULL CHECK (seq >= 1),
                actor_type TEXT NOT NULL CHECK (actor_type IN ('staff', 'kiosk', 'system')),
                actor_public_id TEXT CHECK (length(actor_public_id) = 26),
                type TEXT NOT NULL,
                data TEXT NOT NULL CHECK (json_valid(data)),
                created_at TEXT NOT NULL,
                PRIMARY KEY (session_id, seq)
            );

            CREATE TABLE registrations (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                session_id INTEGER NOT NULL REFERENCES service_sessions(id) ON DELETE RESTRICT,
                state TEXT NOT NULL CHECK (state IN (
                    'collecting', 'under_review', 'correction_requested', 'awaiting_confirmation', 'confirmed',
                    'agreement_prepared', 'document_review', 'awaiting_signature', 'signed', 'completed', 'cancelled'
                )),
                revision INTEGER NOT NULL CHECK (revision >= 1),
                paused INTEGER NOT NULL DEFAULT 0 CHECK (paused IN (0, 1)),
                paused_payload TEXT CHECK (paused_payload IS NULL OR json_valid(paused_payload)),
                previous_registration_id INTEGER REFERENCES registrations(id) ON DELETE RESTRICT,
                current_submission_version INTEGER,
                current_document_version INTEGER,
                created_at TEXT NOT NULL,
                ended_at TEXT,
                CHECK ((paused = 1) = (paused_payload IS NOT NULL)),
                CHECK (paused = 0 OR state IN ('collecting', 'correction_requested', 'awaiting_confirmation', 'document_review', 'awaiting_signature')),
                CHECK ((state IN ('completed', 'cancelled')) = (ended_at IS NOT NULL)),
                FOREIGN KEY (id, current_submission_version) REFERENCES registration_submissions(registration_id, version) ON DELETE RESTRICT,
                FOREIGN KEY (id, current_document_version) REFERENCES agreement_documents(registration_id, version) ON DELETE RESTRICT
            );
            CREATE UNIQUE INDEX registrations_one_open ON registrations(session_id) WHERE state NOT IN ('completed', 'cancelled');

            CREATE TABLE registration_submissions (
                registration_id INTEGER NOT NULL REFERENCES registrations(id) ON DELETE RESTRICT,
                version INTEGER NOT NULL CHECK (version >= 1),
                data TEXT NOT NULL CHECK (json_valid(data)),
                submitted_at TEXT NOT NULL,
                review_status TEXT NOT NULL CHECK (review_status IN ('pending', 'correction_requested', 'approved', 'confirmed')),
                review_note TEXT,
                PRIMARY KEY (registration_id, version)
            );
            CREATE TABLE agreement_documents (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                registration_id INTEGER NOT NULL,
                version INTEGER NOT NULL CHECK (version >= 1),
                submission_version INTEGER NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('prepared', 'superseded', 'signed', 'signed_superseded')),
                reviewed_pdf_path TEXT NOT NULL UNIQUE,
                reviewed_sha256 TEXT NOT NULL CHECK (length(reviewed_sha256) = 64),
                reviewed_pages INTEGER NOT NULL CHECK (reviewed_pages > 0),
                signed_pdf_path TEXT UNIQUE,
                signed_sha256 TEXT CHECK (length(signed_sha256) = 64),
                certificate TEXT CHECK (certificate IS NULL OR json_valid(certificate)),
                prepared_at TEXT NOT NULL,
                CHECK ((status IN ('signed', 'signed_superseded')) = (signed_pdf_path IS NOT NULL)),
                CHECK ((signed_pdf_path IS NULL) = (signed_sha256 IS NULL)),
                CHECK ((signed_pdf_path IS NULL) = (certificate IS NULL)),
                UNIQUE (registration_id, version),
                UNIQUE (id, reviewed_sha256),
                FOREIGN KEY (registration_id, submission_version) REFERENCES registration_submissions(registration_id, version) ON DELETE RESTRICT
            );
            CREATE TABLE signatures (
                document_id INTEGER PRIMARY KEY,
                document_sha256 TEXT NOT NULL,
                image_path TEXT NOT NULL UNIQUE,
                image_sha256 TEXT NOT NULL CHECK (length(image_sha256) = 64),
                intent TEXT NOT NULL CHECK (json_valid(intent)),
                signed_at TEXT NOT NULL,
                workstation_id INTEGER NOT NULL,
                session_id INTEGER NOT NULL,
                session_generation INTEGER NOT NULL,
                ua_hash TEXT NOT NULL CHECK (length(ua_hash) = 64),
                FOREIGN KEY (document_id, document_sha256) REFERENCES agreement_documents(id, reviewed_sha256) ON DELETE RESTRICT,
                FOREIGN KEY (workstation_id, session_generation, session_id)
                    REFERENCES service_sessions(workstation_id, generation, id) ON DELETE RESTRICT
            );
            CREATE TABLE external_apps (
                key TEXT PRIMARY KEY NOT NULL,
                name_zh TEXT NOT NULL,
                name_en TEXT NOT NULL,
                url TEXT,
                origin TEXT,
                mode TEXT NOT NULL CHECK (mode IN ('iframe', 'top_level')),
                status TEXT NOT NULL CHECK (status IN ('active', 'blocked')),
                note TEXT,
                CHECK (key <> 'chmeetings-test' OR (url IS NULL AND origin IS NULL AND mode = 'iframe')),
                CHECK ((url IS NULL) = (origin IS NULL))
            );
            CREATE TABLE manual_assets (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                path TEXT NOT NULL UNIQUE,
                sha256 TEXT NOT NULL CHECK (length(sha256) = 64),
                mime TEXT NOT NULL CHECK (mime IN ('application/pdf', 'image/jpeg', 'image/png')),
                pages INTEGER,
                CHECK ((mime = 'application/pdf' AND pages IS NOT NULL AND pages > 0)
                    OR (mime <> 'application/pdf' AND pages IS NULL))
            );
            SQL));
    }

    public function down(): void
    {
        Tx::write(static fn() => DB::unprepared(<<<'SQL'
            UPDATE workstations SET active_session_id = NULL;
            UPDATE registrations SET current_submission_version = NULL, current_document_version = NULL;
            UPDATE registrations SET previous_registration_id = NULL;
            DROP TABLE signatures;
            DROP TABLE agreement_documents;
            DROP TABLE registration_submissions;
            DROP TABLE registrations;
            DROP TABLE session_events;
            DROP TABLE workstation_pairings;
            DELETE FROM service_sessions;
            DROP TABLE service_sessions;
            DROP TABLE workstations;
            DROP TABLE external_apps;
            DROP TABLE manual_assets;
            SQL));
    }
};
