<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

final class PairingAttemptsTest extends FileBackedSqliteTestCase
{
    public function test_only_five_pairing_attempts_are_allowed_across_concurrent_processes(): void
    {
        $worker = <<<'PHP_WORKER'
            require $argv[1] . '/vendor/autoload.php';
            $app = require $argv[1] . '/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(['database.connections.sqlite.database' => $argv[2]]);
            echo "ready\n";
            $results = [];
            for ($i = 0; $i < 5; ++$i) {
                $results[] = App\ServiceDesk\PairingAttempts::record('127.0.0.1');
            }
            echo json_encode($results, JSON_THROW_ON_ERROR);
            PHP_WORKER;

        $workers = [
            new Process([PHP_BINARY, '-r', $worker, base_path(), $this->database], base_path()),
            new Process([PHP_BINARY, '-r', $worker, base_path(), $this->database], base_path()),
        ];
        // Hold the writer lock until both workers are ready to enter the same window.
        DB::beginTransaction();
        try {
            foreach ($workers as $process) {
                $process->start();
                self::assertTrue($process->waitUntil(
                    static fn(string $_type, string $line): bool => str_contains($line, "ready\n"),
                ));
            }
            DB::rollBack();
            $results = [];
            foreach ($workers as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $results = [
                    ...$results,
                    ...json_decode(explode("\n", trim($process->getOutput()))[1], true, flags: JSON_THROW_ON_ERROR),
                ];
            }

            self::assertCount(5, array_filter($results, static fn(?int $delay): bool => $delay === null));
            self::assertCount(5, array_filter($results, static fn(?int $delay): bool => $delay > 0 && $delay <= 60));
            $this->assertDatabaseHas('pairing_attempts', ['hits' => 10]);
        } finally {
            if (DB::transactionLevel() !== 0) {
                DB::rollBack();
            }
            foreach ($workers as $process) {
                $process->stop();
            }
        }
    }
}
