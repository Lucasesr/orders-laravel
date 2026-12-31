<?php

namespace App\Domain;

use App\Enums\OrderEventType;
use App\Enums\OrderStatus;
use App\Enums\OutboxType;
use App\Enums\ProblemCode;
use App\Models\Customer;
use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderDecision;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\Retry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras de negócio de pedidos. Controllers só chamam daqui.
 *
 * Ordem de decisão em approve/reject (importa para o replay offline):
 *   1. trava a linha do pedido e relê;
 *   2. actionId já usado? mesmo pedido e ação -> 200 sem efeito; outro -> 409;
 *   3. transição de estado;
 *   4. grava a decisão (UNIQUE action_id);
 *   5. trava produtos por id e baixa o estoque.
 * Falha de estoque desfaz tudo, inclusive a decisão: o actionId não é consumido.
 */
class OrderService
{
    public const ACTION_APPROVE = 'approve';

    public const ACTION_REJECT = 'reject';

    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @param  array<int, array{productId: string, quantity: int}>  $items
     * @return array{order: Order, created: bool}
     */
    public function create(User $actor, string $idempotencyKey, string $customerPublicId, array $items): array
    {
        $hash = $this->requestHash($customerPublicId, $items);

        $existing = $this->findIdempotent($actor, $idempotencyKey, $hash);
        if ($existing) {
            return ['order' => $existing, 'created' => false];
        }

        try {
            $order = Retry::onDeadlock(fn () => DB::transaction(fn () => $this->insertOrder($actor, $idempotencyKey, $hash, $customerPublicId, $items)));

            return ['order' => $order, 'created' => true];
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }
            // Corrida: outra requisição com a mesma chave venceu. Relê o original.
            $existing = $this->findIdempotent($actor, $idempotencyKey, $hash);
            if ($existing) {
                return ['order' => $existing, 'created' => false];
            }
            throw ApiProblem::conflict(ProblemCode::IdempotencyConflict, 'A Idempotency-Key já foi usada com outro corpo.');
        }
    }

    public function approve(string $orderPublicId, User $actor, string $actionId, ?string $note): Order
    {
        $orderId = $this->resolveOrderId($orderPublicId);
        try {
            [$order] = Retry::onDeadlock(fn () => DB::transaction(fn () => $this->decide($orderId, $actor, $actionId, self::ACTION_APPROVE, $note)));
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            return $this->resolveDuplicateAction($orderId, $actionId, self::ACTION_APPROVE);
        }

        return $order;
    }

    public function reject(string $orderPublicId, User $actor, string $actionId, string $note): Order
    {
        $orderId = $this->resolveOrderId($orderPublicId);
        try {
            [$order] = Retry::onDeadlock(fn () => DB::transaction(fn () => $this->decide($orderId, $actor, $actionId, self::ACTION_REJECT, $note)));
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            return $this->resolveDuplicateAction($orderId, $actionId, self::ACTION_REJECT);
        }

        return $order;
    }

    private function resolveOrderId(string $orderPublicId): int
    {
        $id = Order::query()->where('public_id', $orderPublicId)->value('id');
        if ($id === null) {
            throw new ApiProblem(404, ProblemCode::NotFound, 'Pedido não encontrado.');
        }

        return (int) $id;
    }

    /**
     * Carrega o pedido para a resposta ainda dentro da transação: a publicação no Redis só acontece depois do commit,
     * então a resposta mostra o estado da decisão, não o que o worker fez em seguida.
     *
     * @return array{0: Order, 1: bool} pedido e se foi replay
     */
    private function decide(int $orderId, User $actor, string $actionId, string $action, ?string $note): array
    {
        /** @var Order $order */
        $order = Order::query()->lockForUpdate()->findOrFail($orderId);

        $replay = OrderDecision::query()->where('action_id', $actionId)->first();
        if ($replay) {
            return [$this->replayOrFail($replay, $orderId, $action, $order)->load(['customer', 'items.product', 'events']), true];
        }

        $target = $action === self::ACTION_APPROVE ? OrderStatus::Approved : OrderStatus::Rejected;
        if (! $order->status->canTransitionTo($target)) {
            throw ApiProblem::conflict(ProblemCode::InvalidTransition, "Pedido em {$order->status->value} não pode ser ".($action === self::ACTION_APPROVE ? 'aprovado' : 'rejeitado').'.');
        }

        OrderDecision::create([
            'action_id' => $actionId,
            'order_id' => $order->id,
            'user_id' => $actor->id,
            'action' => $action,
            'note' => $note,
        ]);

        if ($action === self::ACTION_APPROVE) {
            $this->reserveStock($order);
        }

        $order->status = $target;
        $order->save();
        $this->event($order, $action === self::ACTION_APPROVE ? OrderEventType::Approved : OrderEventType::Rejected, $actor->name, $note);

        // Na mesma transação: a linha da outbox nasce junto com a decisão. Se algo falhar, a decisão inteira some.
        if ($action === self::ACTION_APPROVE) {
            $this->outbox->add(OutboxType::ProcessOrder, $order->id);
        }

        return [$order->load(['customer', 'items.product', 'events']), false];
    }

    /** Baixa o estoque com travas em ordem de id, para que duas aprovações nunca se bloqueiem em ciclo. */
    private function reserveStock(Order $order): void
    {
        $required = [];
        foreach ($order->items as $item) {
            $required[$item->product_id] = ($required[$item->product_id] ?? 0) + $item->quantity;
        }
        ksort($required);

        $products = Product::query()->whereIn('id', array_keys($required))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $shortages = [];
        foreach ($required as $productId => $quantity) {
            $product = $products[$productId] ?? null;
            if ($product && $product->stock < $quantity) {
                $shortages[] = "{$product->sku}: pedido {$quantity}, disponível {$product->stock}";
            }
        }
        if ($shortages) {
            throw ApiProblem::conflict(ProblemCode::InsufficientStock, 'Estoque insuficiente: '.implode('; ', $shortages).'.');
        }

        foreach ($required as $productId => $quantity) {
            Product::query()->whereKey($productId)->decrement('stock', $quantity);
        }
    }

    /**
     * Mesmo actionId: 200 se for a mesma decisão no mesmo pedido, 409 caso contrário.
     */
    private function replayOrFail(OrderDecision $decision, int $orderId, string $action, Order $order): Order
    {
        if ($decision->order_id !== $orderId || $decision->action !== $action) {
            throw ApiProblem::conflict(ProblemCode::ActionIdConflict, 'actionId já usado em outra decisão.');
        }

        return $order;
    }

    private function resolveDuplicateAction(int $orderId, string $actionId, string $action): Order
    {
        $decision = OrderDecision::query()->where('action_id', $actionId)->first();
        if (! $decision) {
            throw ApiProblem::conflict(ProblemCode::ActionIdConflict, 'actionId já usado.');
        }
        $order = Order::query()->findOrFail($orderId);

        return $this->replayOrFail($decision, $orderId, $action, $order)->load(['customer', 'items.product', 'events']);
    }

    /** @param  array<int, array{productId: string, quantity: int}>  $items */
    private function insertOrder(User $actor, string $idempotencyKey, string $hash, string $customerPublicId, array $items): Order
    {
        $customer = Customer::query()->where('public_id', $customerPublicId)->first();
        if (! $customer) {
            throw ValidationException::withMessages(['customerId' => ['Cliente não encontrado.']]);
        }

        $quantities = [];
        foreach ($items as $line) {
            $quantities[$line['productId']] = ($quantities[$line['productId']] ?? 0) + $line['quantity'];
        }
        $products = Product::query()->whereIn('public_id', array_keys($quantities))->get()->keyBy('public_id');
        $unknown = array_values(array_diff(array_keys($quantities), $products->keys()->all()));
        if ($unknown) {
            throw ValidationException::withMessages(['items' => ['Produto não encontrado: '.implode(', ', $unknown).'.']]);
        }

        // Número sequencial com trava de linha no contador.
        DB::table('counters')->where('name', 'order_number')->lockForUpdate()->first();
        DB::table('counters')->where('name', 'order_number')->increment('value');
        $number = (int) DB::table('counters')->where('name', 'order_number')->value('value');

        $total = 0;
        $order = Order::create([
            'public_id' => 'ord_'.$number,
            'number' => 'PED-'.$number,
            'customer_id' => $customer->id,
            'status' => OrderStatus::PendingApproval,
            'total_cents' => 0,
            'created_by_name' => $actor->name,
        ]);

        foreach ($quantities as $publicId => $quantity) {
            $product = $products[$publicId];
            $total += $quantity * $product->price_cents;
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'quantity' => $quantity,
                'unit_price_cents' => $product->price_cents,
            ]);
        }
        $order->update(['total_cents' => $total]);

        $this->event($order, OrderEventType::Created, $actor->name, null);

        IdempotencyKey::create([
            'user_id' => $actor->id,
            'idempotency_key' => $idempotencyKey,
            'request_hash' => $hash,
            'order_id' => $order->id,
        ]);

        return $order->load(['customer', 'items.product', 'events']);
    }

    private function findIdempotent(User $actor, string $key, string $hash): ?Order
    {
        $row = IdempotencyKey::query()->where('user_id', $actor->id)->where('idempotency_key', $key)->first();
        if (! $row) {
            return null;
        }
        if (! hash_equals($row->request_hash, $hash)) {
            throw ApiProblem::conflict(ProblemCode::IdempotencyConflict, 'A Idempotency-Key já foi usada com outro corpo.');
        }

        return Order::query()->with(['customer', 'items.product', 'events'])->findOrFail($row->order_id);
    }

    /** @param  array<int, array{productId: string, quantity: int}>  $items */
    private function requestHash(string $customerPublicId, array $items): string
    {
        $lines = array_map(fn ($i) => [$i['productId'], (int) $i['quantity']], $items);
        usort($lines, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return hash('sha256', json_encode(['customerId' => $customerPublicId, 'items' => $lines], JSON_THROW_ON_ERROR));
    }

    private function event(Order $order, OrderEventType $type, ?string $actor, ?string $note): void
    {
        OrderEvent::create([
            'order_id' => $order->id,
            'type' => $type->value,
            'actor' => $actor,
            'note' => $note,
            'occurred_at' => now()->startOfSecond(),
        ]);
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062;
    }
}
