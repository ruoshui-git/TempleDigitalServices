<?php

use App\Support\Tx;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // The domain uses SQLite's exact generated, partial and deferred constraints.
        // Keep this app deployable without the repository's contract documents.
        Tx::write(static fn() => DB::unprepared(<<<'SQL'
            -- M2 domain. Apply after idempotency-v1.sql with both required pragmas enabled.
            CREATE TABLE locations (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                name TEXT NOT NULL,
                slug TEXT NOT NULL UNIQUE CHECK (length(slug) = 10),
                active INTEGER NOT NULL CHECK (active IN (0, 1)),
                front_required INTEGER NOT NULL CHECK (front_required IN (0, 1)),
                back_required INTEGER NOT NULL CHECK (back_required IN (0, 1))
            );
            CREATE TABLE purpose_categories (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                name_zh TEXT NOT NULL,
                name_en TEXT NOT NULL,
                active INTEGER NOT NULL CHECK (active IN (0, 1)),
                sort INTEGER NOT NULL
            );
            CREATE TABLE batches (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                code TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                report_heading TEXT NOT NULL,
                notes TEXT,
                location_id INTEGER NOT NULL REFERENCES locations(id) ON DELETE RESTRICT,
                status TEXT NOT NULL CHECK (status IN ('open', 'prepared', 'submitted')),
                revision INTEGER NOT NULL CHECK (revision >= 1),
                prepared_at TEXT,
                submitted_at TEXT,
                submitted_by INTEGER REFERENCES users(id) ON DELETE RESTRICT,
                submitted_report_revision INTEGER,
                CHECK ((status = 'open') = (prepared_at IS NULL)),
                CHECK ((status = 'submitted') = (submitted_at IS NOT NULL)),
                CHECK ((status = 'submitted') = (submitted_by IS NOT NULL)),
                CHECK ((status = 'submitted') = (submitted_report_revision IS NOT NULL)),
                UNIQUE (id, submitted_report_revision),
                FOREIGN KEY (id, submitted_report_revision)
                    REFERENCES batch_handovers(batch_id, report_revision) ON DELETE RESTRICT
            );
            CREATE TABLE checks (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                location_id INTEGER NOT NULL REFERENCES locations(id) ON DELETE RESTRICT,
                source TEXT NOT NULL CHECK (source IN ('member', 'staff')),
                created_by_user_id INTEGER REFERENCES users(id) ON DELETE RESTRICT,
                created_at TEXT NOT NULL,
                status TEXT NOT NULL CHECK (status IN (
                    'draft', 'submitted', 'on_hold', 'correction_required', 'replacement_required',
                    'accepted', 'returned', 'cancelled'
                )),
                custody TEXT NOT NULL CHECK (custody IN ('not_received', 'received', 'returned_to_member')),
                verification TEXT NOT NULL CHECK (verification IN ('unverified', 'verified', 'discrepancy')),
                verification_note TEXT,
                member_name TEXT,
                payer_name TEXT,
                contact TEXT,
                check_number TEXT CHECK (length(check_number) BETWEEN 1 AND 15 AND check_number NOT GLOB '*[^0-9]*'),
                check_number_sort TEXT,
                check_date TEXT,
                amount_cents INTEGER CHECK (typeof(amount_cents) = 'integer' AND amount_cents BETWEEN 1 AND 100000000 OR amount_cents IS NULL),
                purpose_category_id INTEGER REFERENCES purpose_categories(id) ON DELETE RESTRICT,
                custom_purpose TEXT,
                notes TEXT,
                staff_notes TEXT,
                batch_id INTEGER REFERENCES batches(id) ON DELETE RESTRICT,
                replaces_check_id INTEGER REFERENCES checks(id) ON DELETE RESTRICT,
                possible_duplicate_of_id INTEGER REFERENCES checks(id) ON DELETE RESTRICT,
                duplicate_dismissed_by INTEGER REFERENCES users(id) ON DELETE RESTRICT,
                front_required INTEGER NOT NULL CHECK (front_required IN (0, 1)),
                back_required INTEGER NOT NULL CHECK (back_required IN (0, 1)),
                current_version INTEGER,
                current_version_state TEXT GENERATED ALWAYS AS ('current') STORED,
                current_evidence_id INTEGER,
                submitted_at TEXT,
                accepted_at TEXT,
                accepted_by INTEGER REFERENCES users(id) ON DELETE RESTRICT,
                revision INTEGER NOT NULL CHECK (revision >= 1),
                CHECK ((source = 'staff') = (created_by_user_id IS NOT NULL)),
                CHECK ((status = 'returned') = (custody = 'returned_to_member')),
                CHECK (status <> 'cancelled' OR custody = 'not_received'),
                CHECK (replaces_check_id IS NULL OR replaces_check_id <> id),
                CHECK (purpose_category_id IS NULL OR custom_purpose IS NULL),
                CHECK (current_evidence_id IS NULL OR current_version IS NOT NULL),
                FOREIGN KEY (id, current_version, current_version_state)
                    REFERENCES check_versions(check_id, version, status) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED,
                FOREIGN KEY (id, current_version, current_evidence_id) REFERENCES evidence(check_id, version, id) ON DELETE RESTRICT
            );
            CREATE INDEX checks_batch ON checks(batch_id);
            CREATE INDEX checks_duplicate ON checks(location_id, check_number, amount_cents, check_date);
            CREATE UNIQUE INDEX checks_live_successor ON checks(replaces_check_id)
            WHERE replaces_check_id IS NOT NULL AND status <> 'cancelled';

            CREATE TABLE check_versions (
                check_id INTEGER NOT NULL REFERENCES checks(id) ON DELETE RESTRICT,
                version INTEGER NOT NULL CHECK (version >= 1),
                data TEXT NOT NULL CHECK (json_valid(data)),
                status TEXT NOT NULL CHECK (status IN ('pending', 'current', 'superseded')),
                created_by_type TEXT NOT NULL CHECK (created_by_type IN ('member', 'staff')),
                created_by_id TEXT NOT NULL CHECK (length(created_by_id) = 26),
                created_at TEXT NOT NULL,
                PRIMARY KEY (check_id, version),
                UNIQUE (check_id, version, status)
            );
            CREATE UNIQUE INDEX check_versions_one_current ON check_versions(check_id) WHERE status = 'current';
            CREATE UNIQUE INDEX check_versions_one_pending ON check_versions(check_id) WHERE status = 'pending';

            CREATE TABLE check_images (
                id INTEGER PRIMARY KEY,
                check_id INTEGER NOT NULL,
                check_version INTEGER NOT NULL,
                uploaded_in_version INTEGER NOT NULL CHECK (uploaded_in_version <= check_version),
                side TEXT NOT NULL CHECK (side IN ('front', 'back')),
                path TEXT NOT NULL,
                sha256 TEXT NOT NULL CHECK (length(sha256) = 64),
                mime TEXT NOT NULL CHECK (mime = 'image/jpeg'),
                width INTEGER NOT NULL CHECK (width > 0),
                height INTEGER NOT NULL CHECK (height > 0),
                bytes INTEGER NOT NULL CHECK (bytes > 0),
                status TEXT NOT NULL CHECK (status IN ('pending', 'current', 'superseded')),
                uploaded_by_type TEXT NOT NULL CHECK (uploaded_by_type IN ('member', 'staff')),
                uploaded_by_id TEXT NOT NULL CHECK (length(uploaded_by_id) = 26),
                created_at TEXT NOT NULL,
                FOREIGN KEY (check_id, check_version) REFERENCES check_versions(check_id, version) ON DELETE RESTRICT,
                FOREIGN KEY (check_id, uploaded_in_version) REFERENCES check_versions(check_id, version) ON DELETE RESTRICT
            );
            CREATE UNIQUE INDEX check_images_one_live_side ON check_images(check_id, check_version, side)
            WHERE status <> 'superseded';

            CREATE TABLE evidence (
                id INTEGER PRIMARY KEY,
                public_id TEXT NOT NULL UNIQUE CHECK (length(public_id) = 26),
                check_id INTEGER NOT NULL,
                version INTEGER NOT NULL,
                type TEXT NOT NULL CHECK (type IN ('member_ack', 'staff_attestation')),
                review_digest TEXT NOT NULL CHECK (length(review_digest) = 64),
                payload TEXT NOT NULL CHECK (json_valid(payload)),
                signature_path TEXT,
                signature_sha256 TEXT CHECK (length(signature_sha256) = 64),
                signed_at TEXT NOT NULL,
                attested_by INTEGER REFERENCES users(id) ON DELETE RESTRICT,
                superseded_at TEXT,
                superseded_reason TEXT,
                CHECK ((type = 'member_ack') = (signature_path IS NOT NULL)),
                CHECK ((type = 'member_ack') = (signature_sha256 IS NOT NULL)),
                CHECK ((type = 'staff_attestation') = (attested_by IS NOT NULL)),
                CHECK ((superseded_at IS NULL) = (superseded_reason IS NULL)),
                UNIQUE (check_id, version),
                UNIQUE (check_id, version, id),
                FOREIGN KEY (check_id, version) REFERENCES check_versions(check_id, version) ON DELETE RESTRICT
            );

            CREATE TABLE member_grants (
                id INTEGER PRIMARY KEY,
                check_id INTEGER NOT NULL,
                check_version INTEGER NOT NULL,
                kind TEXT NOT NULL CHECK (kind IN ('draft', 'receipt', 'correction', 'replacement')),
                lineage_id TEXT NOT NULL CHECK (length(lineage_id) = 26),
                token_hash TEXT NOT NULL UNIQUE CHECK (length(token_hash) = 64),
                credential TEXT NOT NULL CHECK (credential IN ('link', 'cookie')),
                expires_at TEXT NOT NULL,
                redeemed_at TEXT,
                revoked_at TEXT,
                replay_until TEXT,
                CHECK (credential = 'cookie' OR kind IN ('correction', 'replacement')),
                CHECK (replay_until IS NULL OR (credential = 'cookie' AND kind IN ('draft', 'correction'))),
                FOREIGN KEY (check_id, check_version) REFERENCES check_versions(check_id, version) ON DELETE RESTRICT
            );
            CREATE INDEX member_grants_lineage ON member_grants(lineage_id, check_id, check_version);

            CREATE TABLE check_events (
                check_id INTEGER NOT NULL REFERENCES checks(id) ON DELETE RESTRICT,
                seq INTEGER NOT NULL CHECK (seq >= 1),
                audit_event_id INTEGER NOT NULL UNIQUE REFERENCES audit_events(id) ON DELETE RESTRICT,
                reason TEXT,
                affected_fields TEXT CHECK (affected_fields IS NULL OR json_valid(affected_fields)),
                PRIMARY KEY (check_id, seq)
            );

            CREATE TABLE batch_reports (
                batch_id INTEGER NOT NULL REFERENCES batches(id) ON DELETE RESTRICT,
                report_revision INTEGER NOT NULL CHECK (report_revision >= 1),
                kind TEXT NOT NULL CHECK (kind IN ('original', 'amended')),
                base_report_revision INTEGER,
                manifest TEXT NOT NULL CHECK (json_valid(manifest)),
                manifest_sha256 TEXT NOT NULL CHECK (length(manifest_sha256) = 64),
                pdf_path TEXT NOT NULL UNIQUE,
                pdf_sha256 TEXT NOT NULL CHECK (length(pdf_sha256) = 64),
                generated_at TEXT NOT NULL,
                invalidated_at TEXT,
                invalidation_reason TEXT,
                CHECK ((kind = 'original') = (base_report_revision IS NULL)),
                CHECK ((invalidated_at IS NULL) = (invalidation_reason IS NULL)),
                CHECK (kind = 'original' OR invalidated_at IS NULL),
                PRIMARY KEY (batch_id, report_revision),
                FOREIGN KEY (batch_id, base_report_revision) REFERENCES batch_reports(batch_id, report_revision) ON DELETE RESTRICT
            );
            CREATE UNIQUE INDEX batch_reports_valid_original ON batch_reports(batch_id)
            WHERE kind = 'original' AND invalidated_at IS NULL;

            CREATE TABLE batch_amendments (
                batch_id INTEGER NOT NULL,
                report_revision INTEGER NOT NULL,
                position INTEGER NOT NULL CHECK (position >= 1),
                check_id INTEGER NOT NULL REFERENCES checks(id) ON DELETE RESTRICT,
                field TEXT NOT NULL CHECK (field IN ('amount_cents', 'purpose', 'notes')),
                before_json TEXT NOT NULL CHECK (json_valid(before_json)),
                after_json TEXT NOT NULL CHECK (json_valid(after_json)),
                reason TEXT NOT NULL,
                amended_by INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                amended_at TEXT NOT NULL,
                PRIMARY KEY (batch_id, report_revision, position),
                UNIQUE (batch_id, report_revision, check_id, field),
                FOREIGN KEY (batch_id, report_revision) REFERENCES batch_reports(batch_id, report_revision)
                    ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED
            );
            CREATE TABLE batch_handovers (
                batch_id INTEGER NOT NULL,
                report_revision INTEGER NOT NULL,
                kind TEXT NOT NULL CHECK (kind IN ('initial', 'amended')),
                initial_report_revision INTEGER GENERATED ALWAYS AS (
                    CASE WHEN kind = 'initial' THEN report_revision END
                ) STORED,
                submitted_by INTEGER NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                submitted_at TEXT NOT NULL,
                confirmation_text_zh TEXT NOT NULL,
                confirmation_text_en TEXT NOT NULL,
                PRIMARY KEY (batch_id, report_revision),
                FOREIGN KEY (batch_id, report_revision) REFERENCES batch_reports(batch_id, report_revision) ON DELETE RESTRICT,
                FOREIGN KEY (batch_id, initial_report_revision) REFERENCES batches(id, submitted_report_revision)
                    ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED
            );

            CREATE TRIGGER batches_open_insert BEFORE INSERT ON batches
            WHEN NEW.status <> 'open'
            BEGIN
                SELECT RAISE(ABORT, 'new batch must be open');
            END;
            CREATE TRIGGER batches_freeze_update BEFORE UPDATE ON batches
            WHEN OLD.status = 'submitted'
            BEGIN
                SELECT RAISE(ABORT, 'submitted batch is immutable');
            END;
            CREATE TRIGGER batches_freeze_delete BEFORE DELETE ON batches
            WHEN OLD.status = 'submitted'
            BEGIN
                SELECT RAISE(ABORT, 'submitted batch is immutable');
            END;
            CREATE TRIGGER batches_submit BEFORE UPDATE ON batches
            WHEN NEW.status = 'submitted' AND OLD.status <> 'submitted'
                AND (OLD.status <> 'prepared' OR NOT EXISTS (
                    SELECT 1 FROM batch_handovers AS h JOIN batch_reports AS r USING (batch_id, report_revision)
                    WHERE h.batch_id = OLD.id AND h.report_revision = NEW.submitted_report_revision AND h.kind = 'initial'
                    AND h.submitted_at = NEW.submitted_at AND h.submitted_by = NEW.submitted_by
                    AND r.kind = 'original' AND r.invalidated_at IS NULL
                ))
            BEGIN
                SELECT RAISE(ABORT, 'submission requires matching initial handover');
            END;
            CREATE TRIGGER batches_prepare_reopen BEFORE UPDATE ON batches
            WHEN (OLD.status = 'open' AND NEW.status = 'prepared' AND NOT EXISTS (
                SELECT 1 FROM batch_reports
                WHERE batch_id = OLD.id AND kind = 'original' AND invalidated_at IS NULL
            )) OR (OLD.status = 'prepared' AND NEW.status = 'open' AND EXISTS (
                SELECT 1 FROM batch_reports
                WHERE batch_id = OLD.id AND kind = 'original' AND invalidated_at IS NULL
            ))
            BEGIN
                SELECT RAISE(ABORT, 'prepare and reopen require matching report change');
            END;
            CREATE TRIGGER batch_reports_insert BEFORE INSERT ON batch_reports
            WHEN NEW.invalidated_at IS NOT NULL
                OR NEW.report_revision <> COALESCE((
                    SELECT MAX(report_revision) FROM batch_reports WHERE batch_id = NEW.batch_id
                ), 0) + 1
                OR (NEW.kind = 'original' AND NOT EXISTS (
                    SELECT 1 FROM batches WHERE id = NEW.batch_id AND status = 'open'
                ))
                OR (NEW.kind = 'amended' AND (
                    NOT EXISTS (SELECT 1 FROM batches WHERE id = NEW.batch_id AND status = 'submitted')
                    OR NEW.base_report_revision IS NOT (
                        SELECT MAX(report_revision) FROM batch_reports WHERE batch_id = NEW.batch_id AND invalidated_at IS NULL
                    )
                    OR NOT EXISTS (
                        SELECT 1 FROM batch_amendments WHERE batch_id = NEW.batch_id AND report_revision = NEW.report_revision
                    )
                ))
            BEGIN
                SELECT RAISE(ABORT, 'invalid report publication');
            END;
            CREATE TRIGGER batch_reports_freeze_update BEFORE UPDATE ON batch_reports
            WHEN EXISTS (
                SELECT 1 FROM batches WHERE id IN (OLD.batch_id, NEW.batch_id) AND status = 'submitted'
            )
            BEGIN
                SELECT RAISE(ABORT, 'submitted report is immutable');
            END;
            CREATE TRIGGER batch_reports_freeze_delete BEFORE DELETE ON batch_reports
            BEGIN
                SELECT RAISE(ABORT, 'published report cannot be deleted');
            END;
            CREATE TRIGGER batch_reports_invalidate_only BEFORE UPDATE ON batch_reports
            WHEN NOT EXISTS (SELECT 1 FROM batches WHERE id IN (OLD.batch_id, NEW.batch_id) AND status = 'submitted')
                AND (
                    NOT EXISTS (SELECT 1 FROM batches WHERE id = OLD.batch_id AND status = 'prepared')
                    OR OLD.kind <> 'original' OR OLD.invalidated_at IS NOT NULL OR NEW.invalidated_at IS NULL
                    OR NEW.batch_id IS NOT OLD.batch_id OR NEW.report_revision IS NOT OLD.report_revision
                    OR NEW.kind IS NOT OLD.kind OR NEW.base_report_revision IS NOT OLD.base_report_revision
                    OR NEW.manifest IS NOT OLD.manifest OR NEW.manifest_sha256 IS NOT OLD.manifest_sha256
                    OR NEW.pdf_path IS NOT OLD.pdf_path OR NEW.pdf_sha256 IS NOT OLD.pdf_sha256
                    OR NEW.generated_at IS NOT OLD.generated_at
                )
            BEGIN
                SELECT RAISE(ABORT, 'original report can only be invalidated once');
            END;
            CREATE TRIGGER batch_amendments_insert BEFORE INSERT ON batch_amendments
            WHEN NOT EXISTS (
                SELECT 1 FROM checks JOIN batches ON batches.id = checks.batch_id
                WHERE checks.id = NEW.check_id AND batches.id = NEW.batch_id AND batches.status = 'submitted'
            )
            OR NEW.report_revision <> COALESCE((
                SELECT MAX(report_revision) FROM batch_reports WHERE batch_id = NEW.batch_id
            ), 0) + 1
            BEGIN
                SELECT RAISE(ABORT, 'amendment requires a member of the submitted batch and an unpublished revision');
            END;
            CREATE TRIGGER batch_handovers_insert BEFORE INSERT ON batch_handovers
            WHEN NOT EXISTS (
                SELECT 1 FROM batches JOIN batch_reports ON batch_reports.batch_id = batches.id
                WHERE batches.id = NEW.batch_id AND batch_reports.report_revision = NEW.report_revision
                AND batch_reports.invalidated_at IS NULL AND (
                    (NEW.kind = 'initial' AND batches.status = 'prepared' AND batch_reports.kind = 'original')
                    OR (NEW.kind = 'amended' AND batches.status = 'submitted' AND batch_reports.kind = 'amended')
                )
            )
            OR EXISTS (
                SELECT 1 FROM batch_handovers WHERE batch_id = NEW.batch_id AND report_revision >= NEW.report_revision
            )
            BEGIN
                SELECT RAISE(ABORT, 'handover requires eligible non-regressing report');
            END;

            CREATE TRIGGER checks_owner_insert BEFORE INSERT ON checks
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN (NEW.batch_id) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER checks_owner_update BEFORE UPDATE ON checks
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN (OLD.batch_id, NEW.batch_id) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER checks_owner_delete BEFORE DELETE ON checks
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN (OLD.batch_id) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER check_versions_owner_insert BEFORE INSERT ON check_versions
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = NEW.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER check_versions_owner_update BEFORE UPDATE ON check_versions
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = OLD.check_id), (SELECT batch_id FROM checks WHERE id = NEW.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER check_versions_owner_delete BEFORE DELETE ON check_versions
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = OLD.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER check_images_owner_insert BEFORE INSERT ON check_images
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = NEW.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER check_images_owner_update BEFORE UPDATE ON check_images
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = OLD.check_id), (SELECT batch_id FROM checks WHERE id = NEW.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER check_images_owner_delete BEFORE DELETE ON check_images
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = OLD.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER evidence_owner_insert BEFORE INSERT ON evidence
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = NEW.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER evidence_owner_update BEFORE UPDATE ON evidence
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = OLD.check_id), (SELECT batch_id FROM checks WHERE id = NEW.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER evidence_owner_delete BEFORE DELETE ON evidence
            WHEN EXISTS (SELECT 1 FROM batches WHERE id IN ((SELECT batch_id FROM checks WHERE id = OLD.check_id)) AND status = 'submitted')
            BEGIN
                SELECT RAISE(ABORT, 'submitted check ownership is immutable');
            END;

            CREATE TRIGGER batch_amendments_no_update BEFORE UPDATE ON batch_amendments
            BEGIN
                SELECT RAISE(ABORT, 'batch_amendments is append-only');
            END;

            CREATE TRIGGER batch_amendments_no_delete BEFORE DELETE ON batch_amendments
            BEGIN
                SELECT RAISE(ABORT, 'batch_amendments is append-only');
            END;

            CREATE TRIGGER batch_handovers_no_update BEFORE UPDATE ON batch_handovers
            BEGIN
                SELECT RAISE(ABORT, 'batch_handovers is append-only');
            END;

            CREATE TRIGGER batch_handovers_no_delete BEFORE DELETE ON batch_handovers
            BEGIN
                SELECT RAISE(ABORT, 'batch_handovers is append-only');
            END;

            CREATE TRIGGER check_events_insert BEFORE INSERT ON check_events
            WHEN NOT EXISTS (
                SELECT 1 FROM checks LEFT JOIN batches ON batches.id = checks.batch_id
                JOIN audit_events ON audit_events.id = NEW.audit_event_id
                WHERE checks.id = NEW.check_id AND checks.status <> 'draft'
                AND COALESCE(batches.status, 'open') <> 'submitted'
                AND audit_events.subject_type = 'check' AND audit_events.subject_public_id = checks.public_id
            )
            BEGIN
                SELECT RAISE(ABORT, 'invalid check history owner');
            END;
            CREATE TRIGGER check_events_no_update BEFORE UPDATE ON check_events
            BEGIN
                SELECT RAISE(ABORT, 'check_events is append-only');
            END;
            CREATE TRIGGER check_events_no_delete BEFORE DELETE ON check_events
            BEGIN
                SELECT RAISE(ABORT, 'check_events is append-only');
            END;
            CREATE TRIGGER member_grants_binding_update BEFORE UPDATE ON member_grants
            WHEN NEW.id IS NOT OLD.id OR NEW.check_id IS NOT OLD.check_id OR NEW.check_version IS NOT OLD.check_version
                OR NEW.kind IS NOT OLD.kind OR NEW.lineage_id IS NOT OLD.lineage_id
                OR NEW.token_hash IS NOT OLD.token_hash OR NEW.credential IS NOT OLD.credential
            BEGIN
                SELECT RAISE(ABORT, 'grant identity and version are immutable');
            END;
            SQL));
    }

    public function down(): void
    {
        throw new LogicException('Restore the pre-upgrade backup to remove the Check Collect domain.');
    }
};
