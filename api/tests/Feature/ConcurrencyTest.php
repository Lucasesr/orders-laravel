<?php

use App\Domain\OrderService;
use App\Models\Order;
use App\Models\OrderDecision;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
| Servidor HTTP real em outro processo, com PHP_CLI_SERVER_WORKERS, sobre o banco orders_test.
| Os dados precisam estar confirmados (sem transação de teste), por isso cada teste recria o banco.
*/

const CONCURRENCY_BASE = 'http://127.0.0.1:8099';

/** Sobe o servidor uma vez, sob demanda, no próprio diretório da API. */
function concurrencyServer(): void
{
    static $process = null;
    if ($process !== null) {
        return;
    }
    $process = new Process(
        ['php', '-S', '127.0.0.1:8099', '-t', 'public'],
        dirname(__DIR__, 2),
        // Ambiente do processo de teste: banco e Redis de teste explícitos (as chaves à esquerda vencem).
        ['PHP_CLI_SERVER_WORKERS' => '8', 'DB_DATABASE' => 'orders_test', 'QUEUE_CONNECTION' => 'redis', 'REDIS_DB' => '1', 'REDIS_PREFIX' => 'orders_test_'] + getenv(),
    );
    $process->start();
    register_shutdown_function(fn () => $process->stop());
    for ($i = 0; $i < 50; $i++) {
        if (@file_get_contents(CONCURRENCY_BASE.'/up') !== false) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Servidor de teste não subiu.');
}

function token(string $email): string
{
    return User::where('email', $email)->firstOrFail()->createToken('concurrency')->plainTextToken;
}

/** @return array<int, Response> */
function parallel(array $requests): array
{
    concurrencyServer();

    return Http::pool(fn (Pool $pool) => array_map(fn ($r) => $pool->as((string) $r['key'])
        ->withToken($r['token'])->acceptJson()->withHeaders($r['headers'] ?? [])->post(CONCURRENCY_BASE.$r['path'], $r['body']), $requests));
}

it('último item de estoque: duas aprovações simultâneas, uma vence e o estoque nunca fica negativo', function () {
    Product::where('public_id', 'prd_010')->update(['stock' => 1]);
    $orders = ['ord_036', 'ord_035'];
    Order::whereIn('public_id', $orders)->each(fn ($o) => $o->items()->update(['product_id' => Product::where('public_id', 'prd_010')->value('id'), 'quantity' => 1]));

    $mgr = token('manager@example.com');
    $requests = [];
    foreach ($orders as $i => $pub) {
        $requests[] = ['key' => "o$i", 'token' => $mgr, 'path' => "/api/orders/$pub/approve", 'body' => ['actionId' => (string) Str::uuid()]];
    }
    $responses = parallel($requests);
    $statuses = array_map(fn ($r) => $r->status(), [$responses['o0'], $responses['o1']]);
    sort($statuses);
    expect($statuses)->toBe([200, 409]);
    expect($responses['o1']->status() === 409 || $responses['o0']->status() === 409)->toBeTrue();
    expect(Product::where('public_id', 'prd_010')->value('stock'))->toBe(0);
});

it('produtos em ordem oposta nunca travam em ciclo (sem deadlock), e o estoque fecha certo', function () {
    Product::where('public_id', 'prd_001')->update(['stock' => 20]);
    Product::where('public_id', 'prd_002')->update(['stock' => 20]);
    // Dez pedidos: metade pede A-B, metade B-A, cada um com 1 unidade de cada.
    $mgr = token('manager@example.com');
    $seller = User::where('email', 'seller@example.com')->firstOrFail();
    $orderIds = [];
    for ($i = 0; $i < 10; $i++) {
        $first = $i % 2 === 0 ? 'prd_001' : 'prd_002';
        $second = $i % 2 === 0 ? 'prd_002' : 'prd_001';
        $created = app(OrderService::class)->create($seller, "concurrency-$i-key", 'cus_001', [['productId' => $first, 'quantity' => 1], ['productId' => $second, 'quantity' => 1]])['order'];
        $orderIds[] = $created->public_id;
    }
    $requests = [];
    foreach ($orderIds as $i => $pub) {
        $requests[] = ['key' => "p$i", 'token' => $mgr, 'path' => "/api/orders/$pub/approve", 'body' => ['actionId' => (string) Str::uuid()]];
    }
    $responses = parallel($requests);
    foreach ($responses as $r) {
        expect($r->status())->toBe(200);
    }
    expect(Product::where('public_id', 'prd_001')->value('stock'))->toBe(10);
    expect(Product::where('public_id', 'prd_002')->value('stock'))->toBe(10);
});

it('mesmo actionId em paralelo: todas 200, uma decisão, estoque baixado uma vez', function () {
    $mgr = token('manager@example.com');
    $action = (string) Str::uuid();
    $before = Product::where('public_id', 'prd_004')->value('stock');
    $requests = [];
    for ($i = 0; $i < 6; $i++) {
        $requests[] = ['key' => "r$i", 'token' => $mgr, 'path' => '/api/orders/ord_036/approve', 'body' => ['actionId' => $action]];
    }
    foreach (parallel($requests) as $r) {
        expect($r->status())->toBe(200);
    }
    expect(OrderDecision::where('action_id', $action)->count())->toBe(1);
    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($before - 3);
});

it('mesma Idempotency-Key em criações paralelas: um pedido, respostas 201 ou 200', function () {
    $seller = token('seller@example.com');
    $requests = [];
    for ($i = 0; $i < 5; $i++) {
        $requests[] = ['key' => "c$i", 'token' => $seller, 'path' => '/api/orders', 'body' => ['customerId' => 'cus_001', 'items' => [['productId' => 'prd_008', 'quantity' => 1]]], 'headers' => ['Idempotency-Key' => 'parallel-create-key-1']];
    }
    $before = Order::count();
    $codes = array_map(fn ($r) => $r->status(), parallel($requests));
    sort($codes);
    expect(collect($codes)->every(fn ($c) => in_array($c, [200, 201], true)))->toBeTrue();
    expect(collect($codes)->filter(fn ($c) => $c === 201))->toHaveCount(1);
    // Um pedido novo e só um, mesmo com cinco requisições simultâneas.
    expect(Order::count() - $before)->toBe(1);
});
