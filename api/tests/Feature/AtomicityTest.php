<?php

use App\Domain\Outbox;
use App\Enums\OrderStatus;
use App\Enums\OutboxType;
use App\Jobs\ProcessOrderJob;
use App\Models\Order;
use App\Models\OrderDecision;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('falha ao gravar na outbox desfaz decisão, estoque e status juntos', function () {
    Queue::fake();
    $manager = User::where('email', 'manager@example.com')->firstOrFail();
    $stockBefore = Product::where('public_id', 'prd_004')->value('stock');
    $action = (string) Str::uuid();

    // Força a falha exatamente na gravação da outbox: a tabela some durante a transação.
    DB::statement('RENAME TABLE outbox TO outbox_hidden');
    try {
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/orders/ord_036/approve', ['actionId' => $action])
            ->assertStatus(500)
            ->assertJsonPath('code', 'internal_error');
    } finally {
        DB::statement('RENAME TABLE outbox_hidden TO outbox');
    }

    expect(Order::where('public_id', 'ord_036')->value('status'))->toBe(OrderStatus::PendingApproval);
    expect(Product::where('public_id', 'prd_004')->value('stock'))->toBe($stockBefore);
    expect(OrderDecision::where('action_id', $action)->exists())->toBeFalse();
    expect(DB::table('outbox')->count())->toBe(0);
    Queue::assertNothingPushed();

    // Depois da recuperação, o mesmo actionId funciona normalmente.
    $this->actingAs($manager, 'sanctum')
        ->postJson('/api/orders/ord_036/approve', ['actionId' => $action])
        ->assertOk()->assertJsonPath('status', 'approved');
    expect(DB::table('outbox')->count())->toBe(1);
    Queue::assertPushed(ProcessOrderJob::class, 1);
});

it('estoque insuficiente não deixa linha na outbox nem job na fila', function () {
    Queue::fake();
    $manager = User::where('email', 'manager@example.com')->firstOrFail();

    $this->actingAs($manager, 'sanctum')
        ->postJson('/api/orders/ord_035/approve', ['actionId' => (string) Str::uuid()])
        ->assertStatus(409)->assertJsonPath('code', 'insufficient_stock');

    expect(DB::table('outbox')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('nada vai para a fila antes do commit, e rollback não publica', function () {
    Queue::fake();
    $orderId = Order::where('public_id', 'ord_036')->value('id');

    try {
        DB::transaction(function () use ($orderId) {
            app(Outbox::class)->add(OutboxType::ProcessOrder, $orderId);
            Queue::assertNothingPushed();
            throw new RuntimeException('desfaz');
        });
    } catch (RuntimeException) {
        // esperado: a transação é desfeita
    }

    expect(DB::table('outbox')->count())->toBe(0);
    Queue::assertNothingPushed();

    DB::transaction(fn () => app(Outbox::class)->add(OutboxType::ProcessOrder, $orderId));
    Queue::assertPushed(ProcessOrderJob::class, 1);
    expect(DB::table('outbox')->whereNotNull('published_at')->count())->toBe(1);
});
