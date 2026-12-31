<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\ProductResource;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Support\Like;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function customers(): JsonResponse
    {
        return response()->json(CustomerResource::collection(Customer::query()->orderBy('id')->get())->resolve());
    }

    public function products(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $query = Product::query()->orderBy('id');
        if ($search = trim($data['search'] ?? '')) {
            $like = Like::contains($search);
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('sku', 'like', $like));
        }

        return response()->json(ProductResource::collection($query->get())->resolve());
    }

    public function summary(): JsonResponse
    {
        $counts = Order::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byStatus = [];
        foreach (OrderStatus::cases() as $status) {
            $byStatus[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        $lowStock = Product::query()->whereColumn('stock', '<=', 'low_stock_threshold')->orderBy('stock')->orderBy('id')->get();

        return response()->json([
            'byStatus' => $byStatus,
            'pendingTotalCents' => (int) Order::query()->where('status', OrderStatus::PendingApproval)->sum('total_cents'),
            'lowStock' => ProductResource::collection($lowStock)->resolve(),
        ]);
    }
}
