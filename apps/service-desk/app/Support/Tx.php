<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

final class Tx
{
    /**
     * The SQLite connection starts the outer transaction in IMMEDIATE mode.
     * Nested calls use Laravel savepoints and leave contention retries to the outer caller.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function write(Closure $callback): mixed
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() > 0) {
            return $connection->transaction($callback);
        }

        for ($attempt = 0;; $attempt++) {
            $started = false;
            try {
                $connection->beginTransaction();
                $started = true;
                $result = $callback();
            } catch (Throwable $error) {
                // An already-ended callback transaction cannot be confirmed as rolled back.
                $canRetry = !$started || $connection->getPdo()->inTransaction();
                $connection->rollBack(0);

                $cause = $error->getPrevious() ?? $error;
                $code = $cause instanceof PDOException ? $cause->errorInfo[1] ?? null : null;

                if (
                    !$canRetry
                    || !is_int($code)
                    || ($code & 255) !== 5
                    || $attempt >= 3
                    || $connection->getPdo()->inTransaction()
                ) {
                    throw $error;
                }

                usleep(25_000 * (2 ** $attempt));
                continue;
            }

            // Laravel's explicit commit leaves its transaction level intact on PDO failure.
            // A successful commit clears it before any after-commit callbacks run.
            try {
                $connection->commit();
            } catch (Throwable $error) {
                $connection->rollBack(0);
                throw $error;
            }

            return $result;
        }
    }
}
