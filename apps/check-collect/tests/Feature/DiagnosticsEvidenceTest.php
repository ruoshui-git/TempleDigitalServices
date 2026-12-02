<?php

use App\Enums\StaffRole;
use App\Models\User;
use App\Support\DiagnosticsEvidence;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    $this->scratch = sys_get_temp_dir() . '/tds-diagnostics-' . bin2hex(random_bytes(8));
    File::ensureDirectoryExists($this->scratch . '/storage/app/private');
    File::ensureDirectoryExists($this->scratch . '/apps/check-collect');
    $databasePath = database_path();
    app()->setBasePath($this->scratch . '/apps/check-collect');
    app()->useDatabasePath($databasePath);
    app()->useStoragePath($this->scratch . '/storage');
});

afterEach(function (): void {
    File::deleteDirectory($this->scratch);
});

it('adds a matching aggregate report to the private admin diagnostics response', function (): void {
    $sha = str_repeat('a', 40);
    config(['tds.build_sha' => $sha, 'tds.version' => 'v0.1.0-demo-7-gabcdeff']);
    $report = [
        'schema' => 1,
        'app' => 'check-collect',
        'source' => 'pest',
        'commit_sha' => $sha,
        'exit_code' => 0,
        'tests' => 12,
        'failures' => 0,
        'errors' => 0,
        'skipped' => 1,
    ];
    $path = storage_path('app/private/diagnostics-tests.json');
    File::put($path, json_encode($report, JSON_THROW_ON_ERROR));

    $this->getJson('/admin/diagnostics')->assertUnauthorized();
    $this->getJson('/up')->assertExactJson(['status' => 'ok']);

    $this->actingAs(User::factory()->create(['role' => StaffRole::Admin]));
    $response = $this->getJson('/admin/diagnostics')->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
    $response
        ->assertJsonPath('version', 'v0.1.0-demo-7-gabcdeff')
        ->assertJsonPath('app', 'check-collect')
        ->assertJsonPath('health', 'ok')
        ->assertJsonPath('provenance', ['source' => 'build_stamp', 'status' => 'stamped', 'commit_sha' => $sha])
        ->assertJsonPath('test_results', [
            'source' => 'pest',
            'commit_sha' => $sha,
            'status' => 'passed',
            'tests' => 12,
            'failures' => 0,
            'errors' => 0,
            'skipped' => 1,
        ]);

    File::put($path, json_encode(array_replace($report, ['exit_code' => 1, 'failures' => 1]), JSON_THROW_ON_ERROR));
    $this
        ->getJson('/admin/diagnostics')
        ->assertJsonPath('test_results.status', 'failed')
        ->assertJsonPath('test_results.failures', 1);
});

it('omits invalid evidence and unsafe configuration values', function (): void {
    $sha = str_repeat('a', 40);
    config(['tds.build_sha' => $sha, 'tds.version' => 'https://fictional-private-host.test/secret']);
    $provenance = DiagnosticsEvidence::provenance();
    $report = [
        'schema' => 1,
        'app' => 'check-collect',
        'source' => 'pest',
        'commit_sha' => $sha,
        'exit_code' => 0,
        'tests' => 12,
        'failures' => 0,
        'errors' => 0,
        'skipped' => 0,
    ];
    $path = storage_path('app/private/diagnostics-tests.json');
    expect(DiagnosticsEvidence::testResults('check-collect', $provenance))->toBeNull();
    foreach ([
        ['commit_sha' => str_repeat('b', 40)],
        ['app' => 'service-desk'],
        ['source' => 'fictional-private-command'],
        ['schema' => '1'],
        ['exit_code' => '0'],
        ['tests' => '12'],
        ['failures' => 1],
        ['tests' => 0],
        ['skipped' => 12],
        ['exit_code' => 2, 'failures' => 10, 'errors' => 3],
        ['skipped' => -1],
        ['message' => 'fictional-private-request-content'],
    ] as $overrides) {
        File::put($path, json_encode(array_replace($report, $overrides), JSON_THROW_ON_ERROR));
        expect(DiagnosticsEvidence::testResults('check-collect', $provenance))->toBeNull();
    }
    foreach (['{malformed', str_repeat('a', 4097)] as $invalidJson) {
        File::put($path, $invalidJson);
        expect(DiagnosticsEvidence::testResults('check-collect', $provenance))->toBeNull();
    }

    File::put($path, json_encode(array_replace($report, [
        'message' => 'fictional-private-request-content',
    ]), JSON_THROW_ON_ERROR));
    config(['tds.build_sha' => 'fictional-private-path']);
    $response = $this
        ->actingAs(User::factory()->create(['role' => StaffRole::Admin]))
        ->getJson('/admin/diagnostics')
        ->assertOk()
        ->assertJsonPath('provenance', ['source' => 'unknown', 'status' => 'unknown', 'commit_sha' => null])
        ->assertJsonPath('version', null)
        ->assertJsonPath('test_results', null);
    expect($response->getContent())->not->toContain('fictional-private');
    expect(DiagnosticsEvidence::frankenphpVersion('FrankenPHP v1.13.6 fictional-private-tail'))
        ->toBe('1.13.6')
        ->and(DiagnosticsEvidence::frankenphpVersion('fictional-private-tail'))
        ->toBeNull();
});

it('uses the current checkout rather than the configured build stamp', function (): void {
    File::put($this->scratch . '/.git', 'gitdir: fictional test fixture');
    $sha = str_repeat('a', 40);
    $stamp = str_repeat('b', 40);
    config(['tds.build_sha' => $stamp]);
    Process::preventStrayProcesses();
    Process::fake([
        '*rev-parse*' => Process::result($sha . "\n"),
        '*cat-file*' => Process::result(),
        '*status*' => Process::sequence()
            ->push(Process::result())
            ->push(Process::result("?? fictional-private-file\n"))
            ->push(Process::result(exitCode: 1)),
    ]);

    expect(DiagnosticsEvidence::provenance())->toBe(['source' => 'git', 'status' => 'clean', 'commit_sha' => $sha]);
    $dirty = DiagnosticsEvidence::provenance();
    expect($dirty)->toBe(['source' => 'git', 'status' => 'dirty', 'commit_sha' => $sha]);
    File::put(
        storage_path('app/private/diagnostics-tests.json'),
        json_encode([
            'schema' => 1,
            'app' => 'check-collect',
            'source' => 'pest',
            'commit_sha' => $sha,
            'exit_code' => 0,
            'tests' => 12,
            'failures' => 0,
            'errors' => 0,
            'skipped' => 0,
        ], JSON_THROW_ON_ERROR),
    );
    expect(DiagnosticsEvidence::testResults('check-collect', $dirty))
        ->toBeNull()
        ->and(DiagnosticsEvidence::provenance())
        ->toBe(['source' => 'unknown', 'status' => 'unknown', 'commit_sha' => null]);
});

it('omits provenance if the Git head moves during inspection', function (): void {
    File::put($this->scratch . '/.git', 'gitdir: fictional test fixture');
    Process::preventStrayProcesses();
    Process::fake([
        '*rev-parse*' => Process::sequence()
            ->push(Process::result(str_repeat('a', 40)))
            ->push(Process::result(str_repeat('b', 40))),
        '*cat-file*' => Process::result(),
        '*status*' => Process::result(),
    ]);

    expect(DiagnosticsEvidence::provenance())->toBe([
        'source' => 'unknown',
        'status' => 'unknown',
        'commit_sha' => null,
    ]);
});

it('omits provenance from a repository that does not contain the app', function (): void {
    File::put($this->scratch . '/.git', 'gitdir: fictional test fixture');
    Process::preventStrayProcesses();
    Process::fake([
        '*rev-parse*' => Process::result(str_repeat('a', 40)),
        '*cat-file*' => Process::result(exitCode: 128),
    ]);

    expect(DiagnosticsEvidence::provenance())->toBe([
        'source' => 'unknown',
        'status' => 'unknown',
        'commit_sha' => null,
    ]);
});
