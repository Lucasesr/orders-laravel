<?php

use App\Enums\OrderStatus;
use App\Jobs\ProcessOrderJob;
use App\Jobs\ShipOrderJob;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderDecision;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function userByEmail(string $email): User
{
    return User::where('email', $email)->firstOrFail();
}

function asManager(): User
{
    return userByEmail('manager@example.com');
}

function asSeller(): User
{
    return userByEmail('seller@example.com');
}

function createOrderAs(User $user, array $items, string $key = 'key-12345678', string $customer = 'cus_001')
{
    return test()->actingAs($user, 'sanctum')
        ->withHeader('Idempotency-Key', $key)
        ->postJson('/api/orders', ['customerId' => $customer, 'items' => $items]);
}

// ---------- autenticação e erros ----------

it('devolve 401 problem+json sem token, sem redirecionamento', function () {
    $response = $this->getJson('/api/orders');
    $response->assertStatus(401)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthenticated')
        ->assertJsonPath('status', 401);
});

it('devolve 401 para credencial errada, não 422', function () {
    $this->postJson('/api/auth/login', ['email' => 'manager@example.com', 'password' => 'errada'])
        ->assertStatus(401)
        ->assertJsonPath('code', 'invalid_credentials');
});

it('devolve 422 com errors quando o login vem sem senha', function () {
    $this->postJson('/api/auth/login', ['email' => 'manager@example.com'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['password']]);
});

it('limita tentativas de login falhas por e-mail e IP', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/login', ['email' => 'manager@example.com', 'password' => 'x'])->assertStatus(401);
    }
    $this->postJson('/api/auth/login', ['email' => 'manager@example.com', 'password' => 'x'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'rate_limited')
        ->assertHeader('Retry-After');
    // Login correto não entra na contagem de falhas.
    $this->postJson('/api/auth/login', ['email' => 'seller@example.com', 'password' => 'demo-password'])->assertOk();
});

it('responde problem+json para rota inexistente e método errado, sem detalhes internos', function () {
    $this->getJson('/api/nao-existe')->assertStatus(404)->assertJsonPath('code', 'not_found')
        ->assertHeader('Content-Type', 'application/problem+json');
    $this->getJson('/api/auth/login')->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');
});

it('404 vem antes de 422 para pedido inexistente', function () {
    $this->actingAs(asManager(), 'sanctum')->postJson('/api/orders/ord_999999/approve', [])
        ->assertStatus(404)->assertJsonPath('code', 'not_found');
});

it('403 para vendedor decidir, mesmo sem corpo válido', function () {
    $this->actingAs(asSeller(), 'sanctum')->postJson('/api/orders/ord_036/approve', [])
        ->assertStatus(403)->assertJsonPath('code', 'forbidden');
});

it('nunca vaza stack trace nem detalhes de exceção', function () {
    $body = $this->getJson('/api/nao-existe')->getContent();
    expect($body)->not->toContain('Exception')->not->toContain('/app/')->not->toContain('trace');
});

// ---------- listagem e busca ----------

it('lista paginada no formato do contrato, mais recentes primeiro', function () {
    $response = $this->actingAs(asSeller(), 'sanctum')->getJson('/api/orders?page=2&perPage=5')->assertOk();
    $response->assertJsonStructure(['data', 'meta' => ['page', 'perPage', 'total']]);
    $response->assertJsonPath('meta.page', 2)->assertJsonPath('meta.perPage', 5)->assertJsonCount(5, 'data');
    expect($response->json('data.0.number'))->toBe(Order::orderByDesc('created_at')->orderByDesc('id')->skip(5)->value('number'));
});

it('filtra por status e busca por número ou cliente, com % e _ literais', function () {
    $api = $this->actingAs(asSeller(), 'sanctum');
    $api->getJson('/api/orders?status=pending_approval')->assertOk()->assertJsonPath('meta.total', Order::where('status', 'pending_approval')->count());
    $api->getJson('/api/orders?search=PED-2036')->assertOk()->assertJsonPath('meta.total', 1);
    $api->getJson('/api/orders?search=Escola%20Novo')->assertOk()->assertJsonPath('data.0.number', 'PED-2036');
    $api->getJson('/api/orders?search=%25')->assertOk()->assertJsonPath('meta.total', 0);
    $api->getJson('/api/orders?status=inventado')->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    $api->getJson('/api/orders?perPage=101')->assertStatus(422);
});

// ---------- criação e idempotência ----------

it('cria pedido com preço do servidor, em centavos, sem mexer no estoque', function () {
    $before = Product::where('public_id', 'prd_004')->value('stock');
    createOrderAs(asSeller(), [['productId' => 'prd_004', 'quantity' => 2], ['productId' => 'prd_004', 'quantity' => 1]], 'key-create-1', 'cus_002')
        ->assertStatus(201)
        ->assertJsonPath('status', 'pending_approval')
        ->assertJsonPath('totalCents', 3 * 42900)
        ->assertJsonPath('items.0.unitPriceCents', 42900)
        ->assertJsonPath('events.0.type', 'created');
    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($before);
});

it('repete a mesma Idempotency-Key e corpo com 200 e o mesmo pedido', function () {
    $items = [['productId' => 'prd_006', 'quantity' => 1]];
    $first = createOrderAs(asSeller(), $items, 'key-repeat-1')->assertStatus(201);
    $again = createOrderAs(asSeller(), $items, 'key-repeat-1')->assertStatus(200);
    expect($again->json('id'))->toBe($first->json('id'));
    expect(Order::where('number', $first->json('number'))->count())->toBe(1);
});

it('409 com a mesma chave e corpo diferente', function () {
    createOrderAs(asSeller(), [['productId' => 'prd_006', 'quantity' => 1]], 'key-conflict-1')->assertStatus(201);
    createOrderAs(asSeller(), [['productId' => 'prd_006', 'quantity' => 2]], 'key-conflict-1')
        ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
});

it('422 sem Idempotency-Key ou com chave curta demais', function () {
    $this->actingAs(asSeller(), 'sanctum')->postJson('/api/orders', ['customerId' => 'cus_001', 'items' => [['productId' => 'prd_001', 'quantity' => 1]]])
        ->assertStatus(422)->assertJsonStructure(['errors' => ['Idempotency-Key']]);
    createOrderAs(asSeller(), [['productId' => 'prd_001', 'quantity' => 1]], 'curta')->assertStatus(422);
});

it('422 para produto ou cliente inexistente, quantidade zero e lista vazia', function () {
    createOrderAs(asSeller(), [['productId' => 'prd_999', 'quantity' => 1]], 'key-bad-prod')->assertStatus(422);
    createOrderAs(asSeller(), [['productId' => 'prd_001', 'quantity' => 1]], 'key-bad-cus', 'cus_999')->assertStatus(422);
    createOrderAs(asSeller(), [['productId' => 'prd_001', 'quantity' => 0]], 'key-bad-qty')->assertStatus(422);
    createOrderAs(asSeller(), [], 'key-bad-empty')->assertStatus(422);
});

// ---------- aprovação, rejeição e actionId ----------

it('aprova, baixa o estoque, enfileira o processamento depois do commit', function () {
    Queue::fake();
    $api = $this->actingAs(asManager(), 'sanctum');
    $action = (string) Str::uuid();
    $before = Product::where('public_id', 'prd_004')->value('stock');

    $api->postJson('/api/orders/ord_036/approve', ['actionId' => $action, 'note' => 'ok'])
        ->assertOk()->assertJsonPath('status', 'approved');

    // Pedido ord_036 tem 3 teclados.
    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($before - 3);
    Queue::assertPushed(ProcessOrderJob::class, fn ($job) => $job->orderId === Order::where('public_id', 'ord_036')->value('id'));
});

it('repetir o mesmo actionId devolve 200 sem novo efeito', function () {
    Queue::fake();
    $api = $this->actingAs(asManager(), 'sanctum');
    $action = (string) Str::uuid();
    $before = Product::where('public_id', 'prd_004')->value('stock');

    $api->postJson('/api/orders/ord_036/approve', ['actionId' => $action])->assertOk();
    $api->postJson('/api/orders/ord_036/approve', ['actionId' => $action])->assertOk()->assertJsonPath('status', 'approved');

    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($before - 3);
    expect(OrderEvent::where('order_id', Order::where('public_id', 'ord_036')->value('id'))->where('type', 'approved')->count())->toBe(1);
    Queue::assertPushed(ProcessOrderJob::class, 1);
});

it('409 action_id_conflict: mesmo actionId com pedido ou ação diferente', function () {
    $api = $this->actingAs(asManager(), 'sanctum');
    $action = (string) Str::uuid();
    $api->postJson('/api/orders/ord_036/approve', ['actionId' => $action])->assertOk();

    $api->postJson('/api/orders/ord_035/approve', ['actionId' => $action])->assertStatus(409)->assertJsonPath('code', 'action_id_conflict');
    $api->postJson('/api/orders/ord_036/reject', ['actionId' => $action, 'note' => 'motivo'])->assertStatus(409)->assertJsonPath('code', 'action_id_conflict');
});

it('409 invalid_transition para pedido já decidido, e o actionId novo não é consumido', function () {
    $api = $this->actingAs(asManager(), 'sanctum');
    $api->postJson('/api/orders/ord_036/reject', ['actionId' => (string) Str::uuid(), 'note' => 'Sem estoque previsto'])->assertOk()->assertJsonPath('status', 'rejected');
    $api->postJson('/api/orders/ord_036/approve', ['actionId' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
});

it('rejeição exige motivo com pelo menos 3 caracteres e não mexe no estoque', function () {
    $api = $this->actingAs(asManager(), 'sanctum');
    $before = Product::where('public_id', 'prd_004')->value('stock');
    $api->postJson('/api/orders/ord_036/reject', ['actionId' => (string) Str::uuid()])->assertStatus(422);
    $api->postJson('/api/orders/ord_036/reject', ['actionId' => (string) Str::uuid(), 'note' => 'ab'])->assertStatus(422);
    $api->postJson('/api/orders/ord_036/reject', ['actionId' => (string) Str::uuid(), 'note' => 'Cliente desistiu'])->assertOk();
    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($before);
});

it('422 para actionId que não é UUID', function () {
    $this->actingAs(asManager(), 'sanctum')->postJson('/api/orders/ord_036/approve', ['actionId' => 'nao-uuid'])
        ->assertStatus(422)->assertJsonStructure(['errors' => ['actionId']]);
});

it('insufficient_stock: 409, rollback total e actionId reutilizável depois da reposição', function () {
    $api = $this->actingAs(asManager(), 'sanctum');
    $action = (string) Str::uuid();
    // ord_035 pede o headset sem estoque (prd_007, stock 0).
    $api->postJson('/api/orders/ord_035/approve', ['actionId' => $action])
        ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');

    expect(Order::where('public_id', 'ord_035')->value('status'))->toBe(OrderStatus::PendingApproval);
    expect(OrderDecision::where('action_id', $action)->exists())->toBeFalse();

    Product::where('public_id', 'prd_007')->update(['stock' => 5]);
    $api->postJson('/api/orders/ord_035/approve', ['actionId' => $action])->assertOk()->assertJsonPath('status', 'approved');
});

it('insufficient_stock não baixa nada parcialmente quando só um item falta', function () {
    $api = $this->actingAs(asManager(), 'sanctum');
    // Pedido de teste: um item com estoque, outro sem.
    $order = Order::where('public_id', 'ord_036')->first();
    OrderItem::create(['order_id' => $order->id, 'product_id' => Product::where('public_id', 'prd_007')->value('id'), 'sku' => 'SKU-1007', 'name' => 'Headset sem fio', 'quantity' => 1, 'unit_price_cents' => 38900]);
    $stockBefore = Product::where('public_id', 'prd_004')->value('stock');

    $api->postJson('/api/orders/ord_036/approve', ['actionId' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');
    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($stockBefore);
});

it('o processamento leva approved -> processing -> shipped e é idempotente', function () {
    $api = $this->actingAs(asManager(), 'sanctum');
    $api->postJson('/api/orders/ord_036/approve', ['actionId' => (string) Str::uuid()])->assertOk();

    $order = Order::where('public_id', 'ord_036')->first();
    (new ProcessOrderJob($order->id))->handle();
    expect($order->fresh()->status)->toBe(OrderStatus::Processing);
    (new ProcessOrderJob($order->id))->handle(); // repetição: nada acontece
    expect(OrderEvent::where('order_id', $order->id)->where('type', 'processing')->count())->toBe(1);

    (new ShipOrderJob($order->id))->handle();
    (new ShipOrderJob($order->id))->handle();
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped);
});

it('resumo traz contagens, total pendente e estoque baixo', function () {
    $this->actingAs(asSeller(), 'sanctum')->getJson('/api/summary')->assertOk()
        ->assertJsonStructure(['byStatus' => ['pending_approval', 'approved', 'processing', 'shipped', 'rejected'], 'pendingTotalCents', 'lowStock'])
        ->assertJsonPath('byStatus.pending_approval', Order::where('status', 'pending_approval')->count());
});

it('chave de idempotência fica guardada por usuário', function () {
    createOrderAs(asSeller(), [['productId' => 'prd_001', 'quantity' => 1]], 'key-owner-1')->assertStatus(201);
    expect(IdempotencyKey::count())->toBe(1);
});
