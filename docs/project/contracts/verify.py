"""Run the frozen contracts against disposable, file-backed SQLite databases."""

import base64
import hashlib
import json
import sqlite3
import tempfile
from contextlib import closing
from pathlib import Path

HERE = Path(__file__).resolve().parent
TS = "2026-01-01 00:00:00"
HEX = "a" * 64
ALLOWED = 0
DENIED = 0
WITNESSED = set()

# Only the M1 parents required by these migrations. The applications retain the
# original Laravel migrations, including columns unrelated to this harness.
M1 = """
CREATE TABLE users (id INTEGER PRIMARY KEY);
INSERT INTO users VALUES (1), (2);
CREATE TABLE audit_events (
    id INTEGER PRIMARY KEY, subject_type TEXT NOT NULL, subject_public_id TEXT NOT NULL
);
CREATE TRIGGER audit_events_no_update BEFORE UPDATE ON audit_events BEGIN
    SELECT RAISE(ABORT, 'audit events are append-only');
END;
CREATE TRIGGER audit_events_no_replace BEFORE INSERT ON audit_events
WHEN EXISTS (SELECT 1 FROM audit_events WHERE id = NEW.id) BEGIN
    SELECT RAISE(ABORT, 'audit events are append-only');
END;
CREATE TRIGGER audit_events_no_delete BEFORE DELETE ON audit_events BEGIN
    SELECT RAISE(ABORT, 'audit events are append-only');
END;
CREATE TABLE idempotency_keys (
    id INTEGER PRIMARY KEY, principal_type TEXT NOT NULL, principal_id TEXT NOT NULL,
    action TEXT NOT NULL, resource_public_id TEXT NOT NULL, key TEXT NOT NULL,
    request_fingerprint TEXT NOT NULL, response TEXT, created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    UNIQUE (principal_type, principal_id, action, resource_public_id, key)
);
CREATE INDEX idempotency_keys_expires_at_index ON idempotency_keys(expires_at);
INSERT INTO idempotency_keys VALUES
    (1,'staff','actor','old','resource','completed',printf('%064d',0),'{}',unixepoch(),unixepoch()+86400),
    (2,'staff','actor','old','resource','pending',printf('%064d',0),NULL,unixepoch(),unixepoch()+86400);
"""


def connect(path):
    db = sqlite3.connect(path, isolation_level=None)
    for setting in (
        "journal_mode=WAL", "busy_timeout=5000", "foreign_keys=ON", "recursive_triggers=ON"
    ):
        db.execute(f"PRAGMA {setting}")
    assert db.execute("PRAGMA foreign_keys").fetchone() == (1,)
    assert db.execute("PRAGMA recursive_triggers").fetchone() == (1,)
    return db


def initialize(db, domain):
    db.executescript(M1)
    for name in ("idempotency-v1.sql", domain):
        db.executescript((HERE / name).read_text(encoding="utf-8"))
    assert db.execute("SELECT id,scope_version,response FROM idempotency_keys").fetchall() == [(1, 0, "{}")]


def probe(db, name, operation, *, error=None, trigger=None):
    global ALLOWED, DENIED
    db.execute("BEGIN IMMEDIATE")
    try:
        operation()
        db.commit()
    except sqlite3.IntegrityError as exc:
        db.rollback()
        if error is None or error not in str(exc):
            raise AssertionError(f"{name}: unexpected denial: {exc}") from exc
        DENIED += 1
        if trigger:
            WITNESSED.add(trigger)
    except BaseException:
        db.rollback()
        raise
    else:
        if error is not None:
            raise AssertionError(f"{name}: expected denial containing {error!r}")
        ALLOWED += 1


def sql(db, statement, values=(), *, error=None, trigger=None):
    probe(db, trigger or statement, lambda: db.execute(statement, values), error=error, trigger=trigger)


def uid(number):
    return f"{number:026d}"


def create_batch(db, batch_id, status="open"):
    db.execute(
        """INSERT INTO batches (id, public_id, code, title, report_heading, location_id, status, revision, prepared_at)
           VALUES (?, ?, ?, 'Fictional', 'Fictional report', 1, ?, 1, ?)""",
        (batch_id, uid(batch_id), uid(batch_id), status, None if status == "open" else TS),
    )


def create_check(db, value, batch=None, status="draft", custody="not_received", predecessor=None, *, replace=False):
    insert = "INSERT OR REPLACE" if replace else "INSERT"
    db.execute(
        f"""{insert} INTO checks (id,public_id,location_id,source,created_at,status,custody,
            verification,front_required,back_required,batch_id,replaces_check_id,revision)
            VALUES (?,?,1,'member',?,?,?,'unverified',0,0,?,?,1)""",
        (value, uid(value), TS, status, custody, batch, predecessor),
    )


def version(db, owner, number, status="current"):
    db.execute("INSERT INTO check_versions VALUES (?,?, '{}',?,'staff',?,?)",
               (owner, number, status, uid(1), TS))


def image(db, value, owner, number, side="front"):
    db.execute(
        """INSERT INTO check_images
           (id,check_id,check_version,uploaded_in_version,side,path,sha256,mime,width,height,bytes,status,
            uploaded_by_type,uploaded_by_id,created_at)
           VALUES (?,?,?,?,?,?,?,'image/jpeg',900,900,100,'current','staff',?,?)""",
        (value, owner, number, number, side, f"image/{value}.jpg", HEX, uid(1), TS),
    )


def evidence(db, value, owner, number):
    db.execute(
        """INSERT INTO evidence (id,public_id,check_id,version,type,review_digest,payload,signed_at,attested_by)
           VALUES (?,?,?,?,'staff_attestation',?,'{}',?,1)""",
        (value, uid(value), owner, number, HEX, TS),
    )


def report(db, batch, number, kind="original", base=None):
    db.execute(
        """INSERT INTO batch_reports
           (batch_id,report_revision,kind,base_report_revision,manifest,manifest_sha256,pdf_path,pdf_sha256,generated_at)
           VALUES (?,?,?,?,'{}',?,?,?,?)""",
        (batch, number, kind, base, HEX, f"pdf/{batch}-{number}.pdf", HEX, TS),
    )


def prepare(db, batch, number):
    report(db, batch, number)
    db.execute("UPDATE batches SET status='prepared',prepared_at=?,revision=revision+1 WHERE id=?", (TS, batch))


def handover(db, batch, number, kind="initial"):
    db.execute(
        """INSERT INTO batch_handovers
           (batch_id,report_revision,kind,submitted_by,submitted_at,confirmation_text_zh,confirmation_text_en)
           VALUES (?,?,?,1,?,'演示','Sample')""",
        (batch, number, kind, TS),
    )


def submit(db, batch, number):
    handover(db, batch, number)
    count = db.execute(
        """UPDATE batches SET status='submitted',submitted_report_revision=?,submitted_at=?,
           submitted_by=1,revision=revision+1 WHERE id=? AND status='prepared' AND revision=2""",
        (number, TS, batch),
    ).rowcount
    assert count == 1


def delta(db, batch, number, check_id):
    db.execute(
        """INSERT INTO batch_amendments VALUES (?, ?, 1, ?, 'amount_cents', '100', '200', 'Sample', 1, ?)""",
        (batch, number, check_id, TS),
    )


def amend(db, batch, number, base):
    delta(db, batch, number, 10)
    report(db, batch, number, "amended", base)


def check_collect(db):
    sql(db, "INSERT INTO locations VALUES (1, ?, 'Fictional', '0000000001', 1, 1, 1)", (uid(1),))
    probe(db, "new batch cannot start prepared", lambda: create_batch(db, 90, "prepared"),
          error="new batch must be open", trigger="batches_open_insert")

    def seed():
        for batch in (1, 2, 3):
            create_batch(db, batch)
        for check, batch in ((10, 1), (20, 2), (30, None), (40, None)):
            create_check(db, check, batch, "accepted" if batch else "draft",
                         "received" if batch else "not_received")
            version(db, check, 1)
            image(db, check, check, 1)
            evidence(db, check, check, 1)
            db.execute("UPDATE checks SET current_version=1,current_evidence_id=? WHERE id=?", (check, check))
        version(db, 20, 2, "pending")
        db.execute("INSERT INTO audit_events VALUES (1,'check',?),(2,'check',?),(3,'check',?)",
                   (uid(10), uid(20), uid(30)))
        db.execute("INSERT INTO check_events VALUES (10,1,1,'Sample',NULL)")

    probe(db, "create and point to owned versions, images and evidence", seed)
    fk = "FOREIGN KEY constraint failed"
    sql(db, "UPDATE checks SET current_version=2,current_evidence_id=NULL WHERE id=30", error=fk)
    sql(db, "UPDATE checks SET current_evidence_id=20 WHERE id=30", error=fk)
    sql(db, "UPDATE checks SET current_version=2 WHERE id=20", error=fk)
    sql(db, "UPDATE checks SET current_version=2,current_evidence_id=NULL WHERE id=20", error=fk)
    sql(db, "UPDATE checks SET current_evidence_id=20 WHERE id=20")
    probe(db, "image cannot borrow another check's version", lambda: image(db, 99, 30, 2), error=fk)
    probe(db, "evidence cannot borrow another check's version", lambda: evidence(db, 99, 30, 2), error=fk)
    sql(db, "UPDATE check_images SET check_version=2 WHERE id=30", error=fk)
    sql(db, "UPDATE evidence SET version=2 WHERE id=30", error=fk)
    sql(db, "UPDATE check_images SET check_id=40,check_version=2 WHERE id=20", error=fk)
    sql(db, "UPDATE evidence SET check_id=40,version=2 WHERE id=20", error=fk)
    probe(db, "second current version", lambda: version(db, 20, 3), error="UNIQUE constraint failed")
    probe(db, "second pending version", lambda: version(db, 20, 3, "pending"), error="UNIQUE constraint failed")

    def promote():
        version(db, 40, 2, "pending")
        evidence(db, 41, 40, 2)
        db.execute("UPDATE check_versions SET status='superseded' WHERE check_id=40 AND version=1")
        db.execute("UPDATE check_versions SET status='current' WHERE check_id=40 AND version=2")
        db.execute("UPDATE checks SET current_version=2,current_evidence_id=41 WHERE id=40")
    probe(db, "promote version and its own evidence together", promote)
    sql(db, "INSERT INTO check_events VALUES (30,1,3,NULL,NULL)", error="invalid check history owner",
        trigger="check_events_insert")
    sql(db, "UPDATE check_events SET reason='Other' WHERE check_id=10", error="is append-only",
        trigger="check_events_no_update")
    sql(db, "DELETE FROM check_events WHERE check_id=10", error="is append-only", trigger="check_events_no_delete")
    sql(db, "INSERT INTO check_events VALUES (20,1,2,'Sample',NULL)")
    sql(db, "UPDATE audit_events SET subject_type='other' WHERE id=1", error="are append-only",
        trigger="audit_events_no_update")
    sql(db, "INSERT OR REPLACE INTO audit_events VALUES (1,'check',?)", (uid(30),), error="are append-only",
        trigger="audit_events_no_replace")
    sql(db, "DELETE FROM audit_events WHERE id=1", error="are append-only", trigger="audit_events_no_delete")

    sql(db, "UPDATE batches SET status='prepared',prepared_at=? WHERE id=1", (TS,),
        error="prepare and reopen require matching report change", trigger="batches_prepare_reopen")
    probe(db, "prepare original", lambda: prepare(db, 1, 1))
    probe(db, "cannot amend an unsubmitted batch", lambda: report(db, 1, 2, "amended", 1),
          error="invalid report publication", trigger="batch_reports_insert")
    probe(db, "initial handover cannot commit alone", lambda: handover(db, 1, 1), error=fk)
    sql(db, "UPDATE batches SET status='submitted',submitted_by=1,submitted_at=?,submitted_report_revision=1 WHERE id=1",
        (TS,), error="submission requires matching initial handover", trigger="batches_submit")
    probe(db, "handover cannot select report from another batch", lambda: handover(db, 2, 1),
          error="eligible non-regressing report", trigger="batch_handovers_insert")
    report_fk = [row for row in db.execute("PRAGMA foreign_key_list(batch_handovers)") if row[2] == "batch_reports"]
    assert len(report_fk) == 2 and report_fk[0][0] == report_fk[1][0]
    assert {(row[3], row[4]) for row in report_fk} == {
        ("batch_id", "batch_id"), ("report_revision", "report_revision")
    }
    probe(db, "amended handover cannot select prepared original", lambda: handover(db, 1, 1, "amended"),
          error="eligible non-regressing report")
    probe(db, "atomic initial handover and submit", lambda: submit(db, 1, 1))

    sql(db, "UPDATE batches SET notes='Other' WHERE id=1", error="submitted batch is immutable",
        trigger="batches_freeze_update")
    sql(db, "DELETE FROM batches WHERE id=1", error="submitted batch is immutable", trigger="batches_freeze_delete")
    probe(db, "cannot insert original after submit", lambda: report(db, 1, 2), error="invalid report publication")
    probe(db, "prepare unrelated report", lambda: prepare(db, 2, 1))
    sql(db, "UPDATE batch_reports SET manifest='[]' WHERE batch_id=2",
        error="original report can only be invalidated once", trigger="batch_reports_invalidate_only")
    sql(db, "UPDATE batches SET status='open',prepared_at=NULL WHERE id=2",
        error="prepare and reopen require matching report change")
    sql(db, "UPDATE batch_reports SET batch_id=1,report_revision=7 WHERE batch_id=2",
        error="submitted report is immutable", trigger="batch_reports_freeze_update")
    sql(db, "UPDATE batch_reports SET generated_at=? WHERE batch_id=1", (TS,), error="submitted report is immutable")
    sql(db, "DELETE FROM batch_reports WHERE batch_id=1", error="published report cannot be deleted",
        trigger="batch_reports_freeze_delete")

    frozen = "submitted check ownership is immutable"
    probe(db, "insert a check into submitted batch", lambda: create_check(db, 11, 1),
          error=frozen, trigger="checks_owner_insert")
    sql(db, "UPDATE checks SET batch_id=1 WHERE id=20", error=frozen, trigger="checks_owner_update")
    sql(db, "UPDATE checks SET batch_id=NULL WHERE id=10", error=frozen)
    sql(db, "DELETE FROM checks WHERE id=10", error=frozen, trigger="checks_owner_delete")
    probe(db, "REPLACE submitted check from an unbatched NEW row",
          lambda: create_check(db, 10, replace=True), error=frozen)
    sql(db, """INSERT OR REPLACE INTO batch_reports
           SELECT * FROM batch_reports WHERE batch_id=1 AND report_revision=1""", error="invalid report publication")

    for name, insert, key in (
        ("check_versions", lambda: version(db, 10, 2, "pending"), "check_id"),
        ("check_images", lambda: image(db, 99, 10, 1, "back"), "check_id"),
        ("evidence", lambda: evidence(db, 99, 10, 1), "check_id"),
    ):
        probe(db, f"insert into submitted {name}", insert, error=frozen, trigger=f"{name}_owner_insert")
        sql(db, f"UPDATE {name} SET {key}=10 WHERE {key}=20", error=frozen, trigger=f"{name}_owner_update")
        sql(db, f"UPDATE {name} SET {key}=20 WHERE {key}=10", error=frozen)
        sql(db, f"DELETE FROM {name} WHERE {key}=10", error=frozen, trigger=f"{name}_owner_delete")
    sql(db, "INSERT OR REPLACE INTO check_images SELECT 10,check_id,check_version,uploaded_in_version,side,path,"
            "sha256,mime,width,height,bytes,status,uploaded_by_type,uploaded_by_id,created_at "
            "FROM check_images WHERE id=20", error=frozen)

    probe(db, "amendment cannot reference check in another batch", lambda: delta(db, 1, 2, 20),
          error="amendment requires a member", trigger="batch_amendments_insert")
    probe(db, "orphan amendment delta cannot commit", lambda: delta(db, 1, 2, 10), error=fk)
    probe(db, "gap in amendment allocation", lambda: report(db, 1, 5, "amended", 1),
          error="invalid report publication")
    probe(db, "amended report requires deltas", lambda: report(db, 1, 2, "amended", 1),
          error="invalid report publication")
    probe(db, "amend current original", lambda: amend(db, 1, 2, 1))
    probe(db, "cannot use stale base", lambda: amend(db, 1, 3, 1), error="invalid report publication")
    probe(db, "amend latest published pending revision", lambda: amend(db, 1, 3, 2))
    probe(db, "cannot allocate existing report ordinal", lambda: delta(db, 1, 3, 10),
          error="amendment requires a member")
    sql(db, "UPDATE batch_amendments SET reason='Other' WHERE batch_id=1", error="is append-only",
        trigger="batch_amendments_no_update")
    sql(db, "DELETE FROM batch_amendments WHERE batch_id=1", error="is append-only",
        trigger="batch_amendments_no_delete")
    assert db.execute("SELECT MAX(report_revision) FROM batch_handovers WHERE batch_id=1").fetchone() == (1,)
    probe(db, "handover latest amendment", lambda: handover(db, 1, 3, "amended"))
    assert db.execute("SELECT MAX(report_revision) FROM batch_handovers WHERE batch_id=1").fetchone() == (3,)
    probe(db, "amended handover regression", lambda: handover(db, 1, 2, "amended"),
          error="eligible non-regressing report")
    probe(db, "handover duplicate", lambda: handover(db, 1, 3, "amended"), error="eligible non-regressing report")
    sql(db, "UPDATE batch_handovers SET submitted_by=2 WHERE batch_id=1", error="is append-only",
        trigger="batch_handovers_no_update")
    sql(db, "DELETE FROM batch_handovers WHERE batch_id=1", error="is append-only",
        trigger="batch_handovers_no_delete")

    def reopen():
        db.execute("UPDATE batch_reports SET invalidated_at=?,invalidation_reason='Sample' WHERE batch_id=2", (TS,))
        db.execute("UPDATE batches SET status='open',prepared_at=NULL WHERE id=2")
    probe(db, "reopen and invalidate original", reopen)
    probe(db, "prepare at next ordinal after reopen", lambda: prepare(db, 2, 2))
    probe(db, "reject invalidated paper revision", lambda: handover(db, 2, 1), error="eligible non-regressing report")

    sql(db, """INSERT INTO member_grants (check_id,check_version,kind,lineage_id,token_hash,credential,expires_at)
            VALUES (30,1,'draft',?,?,'cookie',?)""", (uid(30), HEX, TS))
    sql(db, "UPDATE member_grants SET check_id=40 WHERE check_id=30",
        error="grant identity and version are immutable", trigger="member_grants_binding_update")
    sql(db, "UPDATE member_grants SET revoked_at=? WHERE check_id=30", (TS,))
    sql(db, "DELETE FROM check_versions WHERE check_id=30", error=fk)
    sql(db, "DELETE FROM evidence WHERE check_id=30", error=fk)

    def purge():
        db.execute("UPDATE checks SET current_evidence_id=NULL,current_version=NULL WHERE id=30 AND status='draft'")
        db.execute("DELETE FROM idempotency_keys WHERE resource_public_id=?", (uid(30),))
        db.execute("DELETE FROM member_grants WHERE check_id=30")
        db.execute("DELETE FROM check_images WHERE check_id=30")
        db.execute("DELETE FROM evidence WHERE check_id=30")
        db.execute("DELETE FROM check_versions WHERE check_id=30")
        db.execute("DELETE FROM checks WHERE id=30 AND status='draft'")
    probe(db, "purge in R11 order with nullable pointers cleared first", purge)
    assert db.execute("SELECT * FROM checks WHERE id=30").fetchall() == []

    probe(db, "replacement predecessor", lambda: create_check(db, 41, status="replacement_required", custody="received"))
    sql(db, "UPDATE checks SET status='returned' WHERE id=41", error="CHECK constraint failed")
    sql(db, "UPDATE checks SET status='cancelled' WHERE id=41", error="CHECK constraint failed")
    sql(db, "UPDATE checks SET status='returned',custody='returned_to_member' WHERE id=41")
    probe(db, "closed predecessor permits a successor", lambda: create_check(db, 42, predecessor=41))
    probe(db, "second live successor denied", lambda: create_check(db, 43, predecessor=41), error="UNIQUE constraint failed")
    sql(db, "UPDATE checks SET status='cancelled' WHERE id=42")
    probe(db, "cancelled successor releases index", lambda: create_check(db, 43, predecessor=41))

    declared = {row[0] for row in db.execute("SELECT name FROM sqlite_master WHERE type='trigger'")}
    assert WITNESSED == declared, (declared - WITNESSED, WITNESSED - declared)


def service_desk(db):
    sql(db, "INSERT INTO workstations (id,public_id,name,generation_changed_at) VALUES (1,?,'Sample',?),(2,?,'Sample',?)",
        (uid(1), TS, uid(2), TS))
    insert_session = """INSERT INTO service_sessions
        (id,public_id,workstation_id,generation,employee_id,status,revision,screen,started_at)
        VALUES (?,?,1,?,1,'active',1,'{}',?)"""
    sql(db, insert_session, (1, uid(1), 1, TS))
    sql(db, insert_session, (2, uid(2), 2, TS), error="UNIQUE constraint failed")
    sql(db, "UPDATE workstations SET session_generation=1,active_session_id=1 WHERE id=2",
        error="FOREIGN KEY constraint failed")
    sql(db, "UPDATE workstations SET session_generation=1,active_session_id=1 WHERE id=1")
    insert_registration = """INSERT INTO registrations (public_id,session_id,state,revision,created_at)
        VALUES (?,1,'collecting',1,?)"""
    sql(db, insert_registration, (uid(1), TS))
    sql(db, insert_registration, (uid(2), TS), error="UNIQUE constraint failed")
    sql(db, "UPDATE registrations SET cancel_reason=? WHERE public_id=?", ("样" * 500, uid(1)))
    sql(db, "UPDATE registrations SET cancel_reason=? WHERE public_id=?", ("样" * 501, uid(1)),
        error="CHECK constraint failed")
    sql(db, "UPDATE registrations SET cancel_reason=NULL WHERE public_id=?", (uid(1),))
    insert_external = """INSERT INTO external_apps (key,name_zh,name_en,mode,status,public_id)
        VALUES (?,'演示','Sample','iframe','blocked',?)"""
    sql(db, insert_external, ("chmeetings-test", uid(1)))
    sql(db, insert_external, ("sample", uid(1)), error="UNIQUE constraint failed")
    sql(db, insert_external, ("sample", None), error="NOT NULL constraint failed")
    sql(db, insert_external, ("sample", "8" + uid(1)[1:]), error="CHECK constraint failed")
    sql(db, insert_external, ("sample", uid(1)[:-1] + "I"), error="CHECK constraint failed")
    sql(db, insert_external, ("sample", uid(2)))
    sql(db, """UPDATE external_apps SET url='https://example.invalid/',origin='https://example.invalid'""",
        error="CHECK constraint failed")


def leases(db, contender):
    reserve = """INSERT INTO idempotency_keys
        (principal_type,principal_id,action,resource_public_id,scope_version,key,request_fingerprint,
         created_at,expires_at,locked_until,owner_token)
        VALUES ('member',?,'member.submit',?,?,'sample1234567890',?,1,86401,121,?)"""
    a = "b" * 64
    b = "c" * 64
    sql(db, reserve, (uid(1), uid(30), 1, HEX, a))
    sql(db, reserve, (uid(1), uid(30), 2, HEX, a))
    sql(db, reserve, (uid(1), uid(30), 1, HEX, b), error="UNIQUE constraint failed")
    takeover = """UPDATE idempotency_keys SET owner_token=?,locked_until=?
        WHERE scope_version=1 AND owner_token=? AND request_fingerprint=? AND response IS NULL
        AND locked_until<=? AND expires_at>?"""
    assert contender.execute(takeover, (b, 240, a, HEX, 120, 120)).rowcount == 0
    assert contender.execute(takeover, (b, 241, a, HEX, 121, 121)).rowcount == 1
    assert db.execute("DELETE FROM idempotency_keys WHERE scope_version=1 AND owner_token=? AND response IS NULL", (a,)).rowcount == 0
    complete = """UPDATE idempotency_keys SET response='{"status":200}',owner_token=NULL,locked_until=NULL
        WHERE scope_version=1 AND owner_token=? AND response IS NULL AND locked_until>? AND expires_at>?"""
    try:
        db.execute("BEGIN IMMEDIATE")
        db.execute("INSERT INTO users VALUES (90)")
        if db.execute(complete, (a, 122, 122)).rowcount != 1:
            raise sqlite3.IntegrityError("attempt lost fence")
        db.commit()
    except sqlite3.IntegrityError:
        db.rollback()
    assert db.execute("SELECT * FROM users WHERE id=90").fetchall() == []
    assert contender.execute(complete, (b, 122, 122)).rowcount == 1


def sha(value):
    return hashlib.sha256(value).hexdigest()


def canonical(value):
    def validate(item):
        if isinstance(item, bool) or item is None or isinstance(item, str):
            return
        if isinstance(item, int) and abs(item) <= 9007199254740991:
            return
        if isinstance(item, (dict, list)):
            for child in item.values() if isinstance(item, dict) else item:
                validate(child)
            return
        raise ValueError("invalid canonical value")
    validate(value)
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"), sort_keys=True).encode("utf-8")


def no_duplicate_keys(entries):
    value = {}
    for key, entry in entries:
        if key in value:
            raise ValueError("duplicate key")
        value[key] = entry
    return value


def vectors():
    lines = (HERE.parent / "CONTRACTS.md").read_text(encoding="utf-8").splitlines()
    parsed = [line.split(" | ") for line in lines if line.startswith('| {"')]
    assert len(parsed) == 3
    for source, expected_bytes, digest in parsed:
        result = canonical(json.loads(source[2:], object_pairs_hook=no_duplicate_keys))
        assert result == expected_bytes.encode(), result
        assert sha(result) == digest.removesuffix(" |"), result
        print(f"Canonical vector: {sha(result)}")
    for invalid in ('{"x":0,"x":1}', '1.0', '9007199254740992', '"\\ud800"'):
        try:
            canonical(json.loads(invalid, object_pairs_hook=no_duplicate_keys))
        except ValueError:
            continue
        raise AssertionError(f"invalid canonical vector accepted: {invalid}")
    fixture = b"fictional fingerprint bytes"
    signature = canonical({"signature_sha256": sha(base64.b64decode(base64.b64encode(fixture))), "intent": True})
    part = {"field": "front", "sha256": sha(fixture), "size": len(fixture)}
    files = [part, {**part, "field": "back"}, part]
    multipart = canonical({"fields": {"expected_revision": 1}, "files": sorted(
        files, key=lambda item: (item["field"], item["sha256"], item["size"])
    )})
    assert len(json.loads(multipart)["files"]) == 3
    assert sha(signature) == "3e070a6234622ddc6b01f5346ac8fbb080a8c3be02c1bfde008756473077cf2b"
    assert sha(multipart) == "155809a7ed4a86154edf939268e6899a79967f3b24b808796e8c351a3527012b"
    print(f"Decoded signature fingerprint fixture: {sha(signature)}")
    print(f"Multipart duplicate fixture: {sha(multipart)}")


def main():
    with tempfile.TemporaryDirectory() as directory:
        cc = Path(directory) / "check-collect.sqlite"
        sd = Path(directory) / "service-desk.sqlite"
        with closing(connect(cc)) as db:
            initialize(db, "check-collect.sql")
            with closing(connect(cc)) as contender:
                leases(db, contender)
            check_collect(db)
            assert not db.execute("PRAGMA foreign_key_check").fetchall()
        with closing(connect(sd)) as db:
            initialize(db, "service-desk.sql")
            service_desk(db)
            assert not db.execute("PRAGMA foreign_key_check").fetchall()
    print(f"SQLite probes: {ALLOWED} allowed, {DENIED} denied, {len(WITNESSED)} trigger witnesses; 0 failed")
    print("Lease takeover, release and commit fencing passed on two connections")
    vectors()


if __name__ == "__main__":
    main()
