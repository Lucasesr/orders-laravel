<?php

use App\Domain\Outbox;
use App\Enums\OutboxType;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
| Fila real (Redis DB 1). Os testes de Redis fora trocam a conexão da fila por uma porta fechada.
*/

function approveOrder(string $publicId)
{
    $manager = User::where('email', 'manager@example.com')->firstOrFail();

    return test()->actingAs($manager, 'sanctum')->postJson("/api/orders/{$publicId}/approve", ['actionId' => (string) Str::uuid()]);
}

function orderStatus(string $publicId): string
{
    return Order::where('public_id', $publicId)->value('status')->value;
}

function eventCount(string $publicId, string $type): int
{
    return DB::table('order_events')->where('order_id', Order::where('public_id', $publicId)->value('id'))->where('type', $type)->count();
}

function runWorker(): void
{
    Artisan::call('queue:work', ['connection' => 'redis', '--stop-when-empty' => true, '--sleep' => 0]);
}

function runRelayOnce(): void
{
    Artisan::call('outbox:relay', ['--once' => true]);
}

/** Aponta a fila para um Redis inexistente (porta fechada). Cada teste tem sua própria aplicação, então não precisa desfazer. */
function breakRedis(): void
{
    config([
        'database.redis.broken' => ['host' => '127.0.0.1', 'port' => 1, 'database' => '1', 'timeout' => 1.0, 'read_timeout' => 3.0, 'max_retries' => 0],
        'queue.connections.broken' => ['driver' => 'redis', 'connection' => 'broken', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null, 'after_commit' => false],
        'queue.default' => 'broken',
    ]);
    app()->forgetInstance('redis');
    app()->forgetInstance('queue');
}

function restoreRedis(): void
{
    config(['queue.default' => 'redis']);
    app()->forgetInstance('redis');
    app()->forgetInstance('queue');
}

it('com Redis fora, a aprovação responde 200 rápido, a linha fica pendente e o pedido anda quando o Redis volta', function () {
    config(['orders.ship_delay_seconds' => 0, 'orders.outbox.min_age_seconds' => 0]);
    breakRedis();

    $start = microtime(true);
    approveOrder('ord_036')->assertOk()->assertJsonPath('status', 'approved');
    expect(microtime(true) - $start)->toBeLessThan(3.0);

    expect(DB::table('outbox')->whereNull('published_at')->count())->toBe(1);
    expect(orderStatus('ord_036'))->toBe('approved');

    restoreRedis();
    runRelayOnce();
    expect(DB::table('outbox')->whereNull('published_at')->count())->toBe(0);

    // Um único worker processa approved -> processing e, com atraso zero, o envio na mesma passada.
    runWorker();
    expect(orderStatus('ord_036'))->toBe('shipped');
    expect(eventCount('ord_036', 'processing'))->toBe(1);
});

it('entrega duplicada não repete o efeito', function () {
    config(['orders.ship_delay_seconds' => 0, 'orders.outbox.min_age_seconds' => 0]);
    approveOrder('ord_036')->assertOk();

    // Simula falha ao marcar como publicada: a linha volta a pendente e o relay publica de novo.
    DB::table('outbox')->update(['published_at' => null]);
    runRelayOnce();
    expect(Redis::connection()->llen('queues:default'))->toBe(2);

    runWorker();
    expect(orderStatus('ord_036'))->toBe('shipped');
    expect(eventCount('ord_036', 'processing'))->toBe(1);
    expect(eventCount('ord_036', 'shipped'))->toBe(1);
});

it('o envio agendado mantém o atraso configurado mesmo publicado na hora', function () {
    config(['orders.ship_delay_seconds' => 30]);
    approveOrder('ord_036')->assertOk();
    runWorker();
    expect(orderStatus('ord_036'))->toBe('processing');

    // O job de envio fica no conjunto de agendados do Redis, com score perto de agora + 30 s.
    $delayed = Redis::connection()->zrange('queues:default:delayed', 0, -1, ['withscores' => true]);
    expect($delayed)->toHaveCount(1);
    $score = (int) array_values($delayed)[0];
    expect($score)->toBeGreaterThanOrEqual(time() + 25)->toBeLessThanOrEqual(time() + 35);

    // Antes do prazo, o worker não envia.
    runWorker();
    expect(orderStatus('ord_036'))->toBe('processing');
});

it('a limpeza apaga só linhas publicadas há mais tempo que a retenção', function () {
    $orderId = Order::where('public_id', 'ord_036')->value('id');
    $row = fn (?string $publishedAt) => ['type' => OutboxType::ProcessOrder->value, 'order_id' => $orderId, 'available_at' => now(), 'published_at' => $publishedAt, 'created_at' => now()];
    DB::table('outbox')->insert([
        $row(now()->subHours(48)->toDateTimeString()),
        $row(now()->subHour()->toDateTimeString()),
        $row(null),
    ]);

    expect(app(Outbox::class)->prune())->toBe(1);
    expect(DB::table('outbox')->count())->toBe(2);
    expect(DB::table('outbox')->whereNull('published_at')->count())->toBe(1);
});
