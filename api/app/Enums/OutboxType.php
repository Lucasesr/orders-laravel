<?php

namespace App\Enums;

use App\Jobs\ProcessOrderJob;
use App\Jobs\ShipOrderJob;

/** Tipos de mensagem da outbox. O valor é gravado no banco: não renomear. */
enum OutboxType: string
{
    case ProcessOrder = 'process_order';
    case ShipOrder = 'ship_order';

    public function job(int $orderId): ProcessOrderJob|ShipOrderJob
    {
        return match ($this) {
            self::ProcessOrder => new ProcessOrderJob($orderId),
            self::ShipOrder => new ShipOrderJob($orderId),
        };
    }
}
