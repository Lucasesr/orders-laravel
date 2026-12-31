<?php

namespace App\Http\Controllers\Api;

use App\Domain\OrderService;
use App\Enums\ProblemCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateOrderRequest;
use App\Http\Requests\ListOrdersRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Support\ApiProblem;
use App\Support\Like;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Controllers finos: validação em Form Request, regra no OrderService.
 * Ordem de erros: 401 (middleware) -> 403 -> 404 -> 422 -> 409.
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    public function index(ListOrdersRequest $request): JsonResponse
    {
        $query = Order::query()->with(['customer', 'items.product', 'events'])->orderByDesc('created_at')->orderByDesc('id');

        if ($status = $request->validated('status')) {
            $query->where('status', $status);
        }
        if ($search = $request->validated('search')) {
            $like = Like::contains($search);
            $query->where(fn ($q) => $q->where('number', 'like', $like)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)));
        }

        $page = $query->paginate(
            perPage: (int) $request->validated('perPage', 20),
            columns: ['*'],
            pageName: 'page',
            page: (int) $request->validated('page', 1),
        );

        return response()->json([
            'data' => OrderResource::collection($page->items())->resolve(),
            'meta' => ['page' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function store(CreateOrderRequest $request): JsonResponse
    {
        $result = $this->orders->create(
            $request->user(),
            $request->validated('Idempotency-Key'),
            $request->validated('customerId'),
            $request->validated('items'),
        );

        return (new OrderResource($result['order']))
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }

    public function show(string $id): OrderResource
    {
        return new OrderResource($this->find($id));
    }

    public function approve(Request $request, string $id): OrderResource
    {
        $this->requireManager($request);
        $this->find($id);
        $data = $this->decisionInput($request, false);

        return new OrderResource($this->orders->approve($id, $request->user(), $data['actionId'], $data['note'] ?? null));
    }

    public function reject(Request $request, string $id): OrderResource
    {
        $this->requireManager($request);
        $this->find($id);
        $data = $this->decisionInput($request, true);

        return new OrderResource($this->orders->reject($id, $request->user(), $data['actionId'], $data['note']));
    }

    private function find(string $id): Order
    {
        $order = Order::query()->with(['customer', 'items.product', 'events'])->where('public_id', $id)->first();
        if (! $order) {
            throw new ApiProblem(404, ProblemCode::NotFound, 'Pedido não encontrado.');
        }

        return $order;
    }

    private function requireManager(Request $request): void
    {
        if (! $request->user()->isManager()) {
            throw new ApiProblem(403, ProblemCode::Forbidden, 'Somente gerente pode decidir pedidos.');
        }
    }

    /** @return array{actionId: string, note?: ?string} */
    private function decisionInput(Request $request, bool $rejecting): array
    {
        $rules = [
            'actionId' => ['required', 'string', 'uuid'],
            'note' => $rejecting ? ['required', 'string', 'min:3', 'max:500'] : ['nullable', 'string', 'max:500'],
        ];
        $validator = validator($request->all(), $rules);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }
}
