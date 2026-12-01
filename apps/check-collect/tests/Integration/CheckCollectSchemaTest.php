<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Integration\FileBackedSqliteTestCase;

uses(FileBackedSqliteTestCase::class);

function checkCollectContractPath(string $filename): string
{
    return dirname(__DIR__, 4) . '/docs/project/contracts/' . $filename;
}

/** @return array<string, mixed> */
function checkCollectSchema(PDO $pdo, array $tables): array
{
    $objects = $pdo->query('SELECT type, name, tbl_name, sql FROM sqlite_master ORDER BY type, name')->fetchAll(
        PDO::FETCH_ASSOC,
    );
    $schema = [];
    foreach ($objects as $row) {
        if (in_array($row['tbl_name'], $tables, true)) {
            if ($row['sql'] !== null) {
                $row['sql'] = preg_replace('/\s+/', ' ', trim($row['sql']));
            }
            $schema['objects'][] = $row;
        }
    }
    foreach ($tables as $table) {
        foreach (['table_xinfo', 'foreign_key_list', 'index_list'] as $pragma) {
            $schema[$table][$pragma] = $pdo->query("PRAGMA $pragma('$table')")->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($schema[$table]['index_list'] as $index) {
            $name = $index['name'];
            $schema[$table]['indexes'][$name] = $pdo->query("PRAGMA index_xinfo('$name')")->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    return $schema;
}

it('matches frozen Check Collect DDL on a separate fresh file including lease schema', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'tds-cc-contract-');
    try {
        $reference = new PDO('sqlite:' . $path);
        $reference->exec('PRAGMA foreign_keys=ON; PRAGMA recursive_triggers=ON; PRAGMA journal_mode=WAL;');
        $reference->exec(
            'CREATE TABLE users(id INTEGER PRIMARY KEY); CREATE TABLE audit_events(id INTEGER PRIMARY KEY);',
        );
        $reference->exec(<<<'SQL'
            CREATE TABLE idempotency_keys (
                id INTEGER PRIMARY KEY, principal_type TEXT NOT NULL, principal_id TEXT NOT NULL,
                action TEXT NOT NULL, resource_public_id TEXT NOT NULL, key TEXT NOT NULL,
                request_fingerprint TEXT NOT NULL, response TEXT, created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                UNIQUE (principal_type, principal_id, action, resource_public_id, key)
            );
            CREATE INDEX idempotency_keys_expires_at_index ON idempotency_keys(expires_at);
            SQL);
        foreach (['idempotency-v1.sql', 'check-collect.sql'] as $file) {
            $reference->exec(file_get_contents(checkCollectContractPath($file)));
        }
        $tables = $reference
            ->query(
                "SELECT name FROM sqlite_master WHERE type='table' AND name NOT IN ('users','audit_events') ORDER BY name",
            )
            ->fetchAll(PDO::FETCH_COLUMN);
        $migrated = DB::connection()->getPdo();
        expect(checkCollectSchema($migrated, $tables))->toBe(checkCollectSchema($reference, $tables));
        expect($migrated->query('PRAGMA foreign_key_check')->fetchAll())->toBe([]);
    } finally {
        unset($reference);
        unlink($path);
    }
});

it('runs 28 allowed and 76 denied Check Collect operations on the migrated database with all trigger witnesses', function (): void {
    User::factory()->count(2)->create();
    $pdo = DB::connection()->getPdo();
    $fixture = file_get_contents(dirname(__DIR__) . '/Fixtures/check-collect-probes.json');
    $probes = json_decode($fixture, true, flags: JSON_THROW_ON_ERROR);
    $ts = '2026-01-01 00:00:00';
    $probes = [
        ...$probes,
        [
            'one category',
            [["INSERT INTO purpose_categories VALUES (1, '00000000000000000000000001', '样例', 'Fictional', 1, 0)"]],
            null,
            null,
            null,
        ],
        [
            'retain a previously staged image',
            [[
                "INSERT INTO check_images (id,check_id,check_version,uploaded_in_version,side,path,sha256,mime,width,height,bytes,status,uploaded_by_type,uploaded_by_id,created_at) SELECT 90,check_id,check_version,uploaded_in_version,side,path,sha256,mime,width,height,bytes,'superseded',uploaded_by_type,uploaded_by_id,created_at FROM check_images WHERE id=20",
            ]],
            null,
            null,
            null,
        ],
        [
            'partial index rejects duplicate live side',
            [[
                'INSERT INTO check_images (id,check_id,check_version,uploaded_in_version,side,path,sha256,mime,width,height,bytes,status,uploaded_by_type,uploaded_by_id,created_at) SELECT 91,check_id,check_version,uploaded_in_version,side,path,sha256,mime,width,height,bytes,status,uploaded_by_type,uploaded_by_id,created_at FROM check_images WHERE id=20',
            ]],
            'UNIQUE constraint failed: check_images.check_id, check_images.check_version, check_images.side',
            null,
            false,
        ],
        [
            'zero-padded check number',
            [["UPDATE checks SET check_number='000073',amount_cents=100,purpose_category_id=1 WHERE id=20"]],
            null,
            null,
            null,
        ],
        [
            'reject unicode check number',
            [["UPDATE checks SET check_number='００７３' WHERE id=20"]],
            'check_number NOT GLOB',
            null,
            false,
        ],
        [
            'reject fractional cents',
            [['UPDATE checks SET amount_cents=1.5 WHERE id=20']],
            'typeof(amount_cents)',
            null,
            false,
        ],
        [
            'reject dual purpose',
            [["UPDATE checks SET custom_purpose='Fictional' WHERE id=20"]],
            'purpose_category_id IS NULL OR custom_purpose IS NULL',
            null,
            false,
        ],
        [
            'no history on submitted batch member',
            [[
                "INSERT INTO audit_events (id,actor_type,actor_id,action,subject_type,subject_public_id,changes,request_id,created_at) VALUES (4,'staff','00000000000000000000000001','check.fixture','check','00000000000000000000000010','{}','00000000000000000000000001',?)",
                [$ts],
            ]],
            null,
            null,
            null,
        ],
        [
            'history explicitly denied after batch submission',
            [['INSERT INTO check_events VALUES (10,2,4,NULL,NULL)']],
            'invalid check history owner',
            'check_events_insert',
            false,
        ],
        [
            'second distinct grant allowed',
            [[
                "INSERT INTO member_grants (check_id,check_version,kind,lineage_id,token_hash,credential,expires_at) VALUES (40,2,'receipt','00000000000000000000000040',printf('%064d',0),'cookie',?)",
                [$ts],
            ]],
            null,
            null,
            null,
        ],
        [
            'can set a matching successor pointer',
            [
                [
                    'INSERT INTO check_versions VALUES (43,1,\'{}\',\'current\',\'member\',\'00000000000000000000000043\',?)',
                    [$ts],
                ],
                ['UPDATE checks SET current_version=1 WHERE id=43'],
            ],
            null,
            null,
            null,
        ],
        ['can move a check to another open batch', [['UPDATE checks SET batch_id=3 WHERE id=20']], null, null, null],
    ];

    $allowed = $denied = 0;
    $witnesses = [];
    foreach ($probes as [$name, $steps, $reason, $trigger, $commitFailure]) {
        $name ??= $steps[0][0];
        $pdo->exec('BEGIN IMMEDIATE');
        $atCommit = false;
        try {
            foreach ($steps as $step) {
                $statement = $pdo->prepare($step[0]);
                $statement->execute($step[1] ?? []);
            }
            $atCommit = true;
            $pdo->exec('COMMIT');
        } catch (PDOException $error) {
            $pdo->exec('ROLLBACK');
            expect($reason, $name)->not->toBeNull();
            expect($error->getMessage(), $name)->toContain($reason);
            expect($atCommit, $name)->toBe($commitFailure);
            if ($trigger !== null) {
                $witnesses[$trigger] = true;
            }
            $denied++;
            continue;
        }
        expect($reason, $name)->toBeNull();
        $allowed++;
    }

    $declared = $pdo->query("SELECT name FROM sqlite_master WHERE type='trigger' ORDER BY name")->fetchAll(
        PDO::FETCH_COLUMN,
    );
    $witnessed = array_keys($witnesses);
    sort($witnessed);
    expect($allowed)->toBe(28)->and($denied)->toBe(76)->and($witnessed)->toBe($declared);
    expect($pdo->query('PRAGMA foreign_key_check')->fetchAll())->toBe([]);
    expect($pdo->query('SELECT id FROM checks WHERE id=30')->fetchAll())->toBe([]);
    expect($pdo->query('SELECT MAX(report_revision) FROM batch_handovers WHERE batch_id=1')->fetchColumn())->toBe(3);
});
