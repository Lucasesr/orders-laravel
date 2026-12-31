<?php

use App\Support\Retry;
use Illuminate\Database\QueryException;

function deadlock(): QueryException
{
    $pdo = new PDOException('Deadlock found when trying to get lock');
    $pdo->errorInfo = ['40001', 1213, 'Deadlock found'];

    return new QueryException('mysql', 'update products', [], $pdo);
}

it('repete em deadlock e devolve o resultado da tentativa que deu certo', function () {
    $calls = 0;
    $result = Retry::onDeadlock(function () use (&$calls) {
        $calls++;
        if ($calls < 3) {
            throw deadlock();
        }

        return 'ok';
    });
    expect($result)->toBe('ok')->and($calls)->toBe(3);
});

it('desiste depois do limite de tentativas e não repete outros erros', function () {
    $calls = 0;
    $thrown = null;
    try {
        Retry::onDeadlock(function () use (&$calls) {
            $calls++;
            throw deadlock();
        });
    } catch (QueryException $e) {
        $thrown = $e;
    }
    expect($thrown)->toBeInstanceOf(QueryException::class)->and($calls)->toBe(3);

    $other = 0;
    $otherThrown = null;
    try {
        Retry::onDeadlock(function () use (&$other) {
            $other++;
            throw new RuntimeException('outro');
        });
    } catch (RuntimeException $e) {
        $otherThrown = $e;
    }
    expect($otherThrown)->toBeInstanceOf(RuntimeException::class)->and($other)->toBe(1);
});
