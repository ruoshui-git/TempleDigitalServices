<?php

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use League\Flysystem\UnableToWriteFile;

it('keeps fictional sensitive request and failure data out of JSON logs', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'tds-log-');
    config(['logging.channels.security.handler_with.stream' => $log]);
    Log::forgetChannel('security');

    Route::post('/log-sql', static fn(Request $request) => DB::table('no_such_table')->insert([
        'name' => $request->input('name'),
    ]));
    Route::post('/log-upload', static function (Request $request): never {
        $file = $request->file('file');
        throw UnableToWriteFile::atLocation($file->getClientOriginalName());
    });
    Route::post('/log-validation', static fn(Request $request) => $request->validate(['signature' => 'integer']));
    Route::post('/log-zip', static function (Request $request): void {
        $zip = new ZipArchive();
        $directory = $request->input('directory');
        // libzip can report a missing destination at open or at close.
        if ($zip->open(sys_get_temp_dir() . '/' . $directory . '/fictional.zip', ZipArchive::CREATE) !== true) {
            throw new RuntimeException('ZipArchive::open failed for ' . $directory);
        }
        $zip->addFromString('fictional.txt', 'fictional ZIP payload');
        if (!$zip->close()) {
            throw new RuntimeException('ZipArchive::close failed for ' . $directory);
        }
    });

    try {
        Log::warning('Fictional private message', ['token' => 'fictional-private-token']);
        $sql = $this->postJson('/log-sql', ['name' => 'Fictional Private SQL Name']);
        $sql->assertServerError()->assertJsonStructure(['error_id']);
        $this->post('/log-upload', [
            'file' => UploadedFile::fake()->create('fictional-private-front.jpg'),
        ])->assertServerError();
        $this->postJson('/log-validation', ['signature' => 'fictional-private-signature'])->assertUnprocessable();
        $this->postJson('/log-zip', ['directory' => 'fictional-private-nonexistent-directory'])->assertServerError();

        $raw = file_get_contents($log);
        expect($raw)
            ->toContain('E-SQL', 'E-FILESYSTEM', 'E-ZIP', $sql->json('error_id'))
            ->not->toContain(
                'Fictional Private SQL Name',
                'fictional-private',
                'Fictional private message',
                'no_such_table',
                'fictional ZIP payload',
            );

        $this
            ->actingAs(User::factory()->create(['role' => StaffRole::Admin]))
            ->getJson('/admin/diagnostics')
            ->assertOk()
            ->assertJsonFragment(['error_id' => $sql->json('error_id'), 'code' => 'E-SQL']);

        foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            expect(array_diff(array_keys($record['context']), ['error_id', 'class', 'code']))->toBeEmpty();
        }
    } finally {
        Log::forgetChannel('security');
        unlink($log);
    }
});
