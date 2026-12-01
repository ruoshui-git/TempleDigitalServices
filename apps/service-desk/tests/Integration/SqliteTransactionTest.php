<?php

namespace Tests\Integration;

use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;

class SqliteTransactionTest extends FileBackedSqliteTestCase
{
    public function test_busy_at_begin_retries_before_mutating(): void
    {
        $connection = DB::connection();
        $other = new PDO('sqlite:' . $this->database);
        $other->exec('BEGIN IMMEDIATE');
        $connection->statement('PRAGMA busy_timeout=1');

        $attempts = 0;
        $connection->beforeStartingTransaction(static function () use (&$attempts, &$other): void {
            $attempts++;
            if ($attempts === 3) {
                $other->exec('ROLLBACK');
            }
        });

        $writes = 0;
        try {
            Tx::write(static function () use (&$writes): void {
                $writes++;
                DB::table('cache')->insert(['key' => 'smoke', 'value' => 'fictional', 'expiration' => 0]);
            });
        } finally {
            // Laravel keeps the before-start callback on the connection.
            $other = null;
        }

        self::assertSame(3, $attempts);
        self::assertSame(1, $writes);
    }

    public function test_busy_in_the_callback_rolls_back_then_retries(): void
    {
        $other = new PDO('sqlite:' . $this->database);
        $other->exec('PRAGMA busy_timeout=1');
        $attempts = 0;
        $commits = 0;

        try {
            Tx::write(static function () use (&$other, &$attempts, &$commits): void {
                self::assertTrue(DB::connection()->getPdo()->inTransaction());
                self::assertSame(0, DB::table('cache')->count());
                DB::afterCommit(static function () use (&$commits): void {
                    $commits++;
                });
                self::insertCacheRow('callback');
                if (++$attempts === 1) {
                    $other->exec("INSERT INTO cache VALUES ('blocked', 'fictional', 0)");
                }
            });
        } finally {
            $other = null;
        }

        self::assertSame(2, $attempts);
        self::assertSame(1, $commits);
        $this->assertDatabaseCount('cache', 1);
    }

    public function test_busy_at_commit_rolls_back_without_retrying(): void
    {
        $connection = DB::connection();
        // Rollback-journal mode lets a second connection's open read lock block COMMIT.
        self::assertSame('delete', $connection->scalar('PRAGMA journal_mode=DELETE'));
        $connection->statement('PRAGMA busy_timeout=1');

        $reader = new PDO('sqlite:' . $this->database);
        $reader->beginTransaction();
        $reader->query('SELECT count(*) FROM cache')->fetchColumn();

        $attempts = 0;
        try {
            Tx::write(static function () use (&$attempts): void {
                $attempts++;
                self::insertCacheRow('commit');
                DB::afterCommit(static fn() => self::fail('A failed commit ran its after-commit callback.'));
            });
            self::fail('Expected COMMIT to fail with SQLITE_BUSY.');
        } catch (PDOException $error) {
            self::assertSame(5, $error->errorInfo[1]);
        } finally {
            try {
                $reader->rollBack();
            } finally {
                $reader = null;
            }
        }

        self::assertSame(1, $attempts);
        self::assertSame(0, $connection->transactionLevel());
        self::assertFalse($connection->getPdo()->inTransaction());
        $this->assertDatabaseCount('cache', 0);
        Tx::write(static fn() => self::insertCacheRow('commit'));
        $this->assertDatabaseCount('cache', 1);
    }

    public function test_busy_after_commit_does_not_replay_the_mutation(): void
    {
        $error = new PDOException('Simulated SQLITE_BUSY in after-commit callback.');
        $error->errorInfo = ['HY000', 5, 'database is locked'];
        $attempts = 0;
        try {
            Tx::write(static function () use ($error, &$attempts): void {
                $attempts++;
                self::insertCacheRow('committed-' . $attempts);
                DB::afterCommit(static fn() => throw $error);
            });
            self::fail('Expected the after-commit error to propagate.');
        } catch (PDOException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertSame(1, $attempts);
        self::assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertDatabaseCount('cache', 1);
    }

    public function test_nested_savepoint_rollback_leaves_outer_transaction_intact(): void
    {
        $error = new RuntimeException('rollback nested write');
        Tx::write(static function () use ($error): void {
            self::insertCacheRow('outer');
            try {
                Tx::write(static function () use ($error): never {
                    self::assertSame(2, DB::transactionLevel());
                    self::insertCacheRow('nested');
                    throw $error;
                });
            } catch (RuntimeException $caught) {
                self::assertSame($error, $caught);
            }
            self::assertSame(1, DB::transactionLevel());
            self::assertSame(['outer'], DB::table('cache')->pluck('key')->all());
            self::insertCacheRow('after-savepoint');
        });

        $this->assertDatabaseHas('cache', ['key' => 'outer']);
        $this->assertDatabaseHas('cache', ['key' => 'after-savepoint']);
        $this->assertDatabaseMissing('cache', ['key' => 'nested']);
    }

    private static function insertCacheRow(string $key): void
    {
        DB::table('cache')->insert(['key' => $key, 'value' => 'fictional', 'expiration' => 0]);
    }
}
