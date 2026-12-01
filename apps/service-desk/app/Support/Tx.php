<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;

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
            try {
                return $connection->transaction($callback);
            } catch (PDOException $error) {
                $cause = $error->getPrevious() ?? $error;
                $code = $cause instanceof PDOException ? $cause->errorInfo[1] ?? null : null;

                if (!is_int($code) || ($code & 255) !== 5 || $attempt >= 3) {
                    throw $error;
                }

                usleep(25_000 * (2 ** $attempt));
            }
        }
    }
}
