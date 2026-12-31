<?php

namespace App\Jobs;

use App\Enums\OrderEventType;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/** processing -> shipped. Idempotente pelo mesmo motivo de ProcessOrderJob. */
class ShipOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        DB::transaction(function () {
            $order = Order::query()->lockForUpdate()->find($this->orderId);
            if (! $order || $order->status !== OrderStatus::Processing) {
                return;
            }
            $order->update(['status' => OrderStatus::Shipped]);
            OrderEvent::create(['order_id' => $order->id, 'type' => OrderEventType::Shipped->value, 'actor' => null, 'note' => null, 'occurred_at' => now()->startOfSecond()]);
        });
    }
}
