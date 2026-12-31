<?php

namespace App\Support;

use Illuminate\Database\QueryException;

/**
 * Repete um bloco de transação quando o MySQL aborta por deadlock (1213) ou falha de serialização (40001).
 * Seguro porque o bloco inteiro roda numa transação nova: nada do tentativa anterior ficou gravado.
 */
final class Retry
{
    /** @param callable(): mixed $transaction */
    public static function onDeadlock(callable $transaction, int $attempts = 3): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $transaction();
            } catch (QueryException $e) {
                if ($attempt >= $attempts || ! self::isDeadlock($e)) {
                    throw $e;
                }
                usleep(random_int(10, 40) * 1000 * $attempt);
            }
        }
    }

    private static function isDeadlock(QueryException $e): bool
    {
        $info = $e->errorInfo ?? [];

        return ($info[1] ?? null) === 1213 || ($info[0] ?? null) === '40001';
    }
}
