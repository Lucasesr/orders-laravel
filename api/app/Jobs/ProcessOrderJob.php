<?php

namespace App\Jobs;

use App\Domain\Outbox;
use App\Enums\OrderEventType;
use App\Enums\OrderStatus;
use App\Enums\OutboxType;
use App\Models\Order;
use App\Models\OrderEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/** approved -> processing. Idempotente: se o estado já avançou, não faz nada. */
class ProcessOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        // O próximo passo entra na outbox da mesma transação: estado e envio agendado andam juntos.
        DB::transaction(function () {
            $order = Order::query()->lockForUpdate()->find($this->orderId);
            if (! $order || $order->status !== OrderStatus::Approved) {
                return;
            }
            $order->update(['status' => OrderStatus::Processing]);
            OrderEvent::create(['order_id' => $order->id, 'type' => OrderEventType::Processing->value, 'actor' => null, 'note' => null, 'occurred_at' => now()->startOfSecond()]);
            app(Outbox::class)->add(OutboxType::ShipOrder, $this->orderId, now()->addSeconds((int) config('orders.ship_delay_seconds')));
        });
    }
}
