<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Testes rodam no banco orders_test (MySQL) e no Redis DB 1 com prefixo orders_test_.
| Cada teste recria o banco com a fixture e zera o Redis de teste.
| Sem RefreshDatabase: os testes de concorrência precisam de dados confirmados.
*/

pest()->extend(TestCase::class)->beforeEach(function () {
    assertTestInfrastructure();
    freshDemo();
    Redis::connection()->flushdb();
})->in('Feature');

/** Recusa rodar se algo apontar para o banco ou o Redis da demonstração. */
function assertTestInfrastructure(): void
{
    if (! str_ends_with((string) config('database.connections.mysql.database'), '_test')) {
        throw new RuntimeException('Os testes só podem rodar no banco *_test.');
    }
    if (config('queue.default') !== 'redis'
        || (string) config('database.redis.default.database') !== '1'
        || ! str_starts_with((string) config('database.redis.options.prefix'), 'orders_test_')) {
        throw new RuntimeException('Testes precisam do Redis DB 1 com prefixo orders_test_ (não o da demonstração).');
    }
}

function freshDemo(): void
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('db:seed', ['--force' => true]);
}
