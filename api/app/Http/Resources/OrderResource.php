<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $customer = $this->customer;

        return [
            'id' => $this->public_id,
            'number' => $this->number,
            'status' => $this->status->value,
            'customer' => ['id' => $customer->public_id, 'name' => $customer->name, 'city' => $customer->city],
            'items' => $this->items->map(fn ($item) => [
                'productId' => $item->product->public_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unitPriceCents' => $item->unit_price_cents,
            ])->values(),
            'totalCents' => $this->total_cents,
            'createdAt' => $this->created_at->utc()->toIso8601ZuluString(),
            'events' => $this->events->map(fn ($e) => [
                'type' => $e->type,
                'at' => $e->occurred_at->utc()->toIso8601ZuluString(),
                'actor' => $e->actor,
                'note' => $e->note,
            ])->values(),
        ];
    }
}
