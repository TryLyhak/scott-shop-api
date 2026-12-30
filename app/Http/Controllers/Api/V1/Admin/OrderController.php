<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminOrderIndexRequest;
use App\Http\Requests\Admin\AnswerReturnRequest;
use App\Http\Requests\Admin\RecordCodPaymentRequest;
use App\Http\Requests\Admin\UpdateOrderStatusRequest;
use App\Http\Resources\Admin\AdminOrderResource;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\ReturnRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class OrderController extends Controller
{
    // GET /api/v1/admin/orders  (needs orders.view)
    public function index(AdminOrderIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // The customer is loaded once for all rows, and the items are only counted
        $query = Order::query()->with(['user', 'returnRequest'])->withCount('items');

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('order_number', 'like', $like)
                    ->orWhere('shipping_name', 'like', $like)
                    ->orWhere('shipping_phone', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u
                        ->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like));
            });
        }

        foreach (['status', 'payment_status', 'payment_method'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        // return_request=requested: they wait for an answer. approved: the goods are on their way back.
        if (! empty($filters['return_request'])) {
            $query->withOpenReturn($filters['return_request']);
        }

        // attention=1: exactly the orders counted by the badge in the admin menu
        if (! empty($filters['attention'])) {
            $query->needsAttention();
        }

        // The days are Phnom Penh days: turned into UTC times, like the database stores them
        $timezone = config('shop.timezone');
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'], $timezone)->startOfDay()->utc());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<', Carbon::parse($filters['date_to'], $timezone)->addDay()->startOfDay()->utc());
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('id'),
            'total_desc' => $query->orderByDesc('total')->orderByDesc('id'),
            'total_asc' => $query->orderBy('total')->orderBy('id'),
            default => $query->orderByDesc('id'),
        };

        $orders = $query->paginate($filters['per_page'] ?? 15)->withQueryString();

        return AdminOrderResource::collection($orders);
    }

    // GET /api/v1/admin/orders/{order}  (needs orders.view)
    public function show(int $order): AdminOrderResource
    {
        $record = Order::with(OrderService::ADMIN_DETAILS)->findOrFail($order);

        return new AdminOrderResource($record);
    }

    // PATCH /api/v1/admin/orders/{order}/status  (needs orders.update_status)
    public function updateStatus(UpdateOrderStatusRequest $request, OrderService $orders, int $order): JsonResponse
    {
        $data = $request->validated();

        // Cancelling is a stronger action: it needs its own permission as well
        if ($data['status'] === 'cancelled' && ! $request->user()->hasPermission('orders.cancel')) {
            return response()->json(['message' => 'You do not have permission to cancel orders.'], 403);
        }

        $updated = $orders->changeStatus($request->user(), $order, $data['status'], $data['note'] ?? null);

        return response()->json([
            'message' => 'Order status updated',
            'data' => new AdminOrderResource($updated),
        ]);
    }

    // PATCH /api/v1/admin/orders/{order}/return-request  (needs orders.update_status)
    public function answerReturn(AnswerReturnRequest $request, ReturnRequestService $returns, int $order): JsonResponse
    {
        $data = $request->validated();
        $updated = $returns->answer($request->user(), $order, $data['decision'], $data['message']);

        return response()->json([
            'message' => __('shop.return.answered'),
            'data' => new AdminOrderResource($updated),
        ]);
    }

    // POST /api/v1/admin/orders/{order}/payments/cod  (needs payments.verify)
    public function recordCodPayment(RecordCodPaymentRequest $request, OrderService $orders, int $order): JsonResponse
    {
        $data = $request->validated();

        $updated = $orders->recordCodPayment(
            $request->user(),
            $order,
            (float) $data['amount'],
            $data['note'] ?? null,
        );

        return response()->json([
            'message' => 'Cash payment recorded',
            'data' => new AdminOrderResource($updated),
        ]);
    }
}
