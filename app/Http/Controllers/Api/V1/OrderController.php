<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreReturnRequest;
use App\Http\Resources\OrderResource;
use App\Services\OrderService;
use App\Services\ReturnRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    // Everything one order's page shows
    private const DETAILS = [self::ITEMS, 'statusHistories', 'payments.refund', 'loyaltyTransactions', 'returnRequest'];

    // The items with their product, and what decides if the shop still shows it (for the product links)
    private const ITEMS = 'items.product.category.parent';

    // GET /api/v1/orders  (needs a login): the customer's own orders, newest first
    public function index(Request $request): AnonymousResourceCollection
    {
        // has_open_payment_flag: one query for the whole page, instead of one per order
        // (OrderResource needs it to decide "can_cancel")
        $orders = $request->user()->orders()
            ->with('items')
            ->withExists(['payments as has_open_payment_flag' => fn ($query) => $query->withOpenFlag()])
            ->latest('id')
            ->paginate(10);

        return OrderResource::collection($orders);
    }

    // GET /api/v1/orders/{order}  (needs a login)
    public function show(Request $request, int $order): OrderResource
    {
        // Only among the customer's own orders. Anyone else's gives a 404.
        $record = $request->user()->orders()
            ->with(self::DETAILS)
            ->findOrFail($order);

        return new OrderResource($record);
    }

    // POST /api/v1/orders/{order}/cancel  (needs a login)
    public function cancel(Request $request, OrderService $orders, int $order): JsonResponse
    {
        $cancelled = $orders->cancelByCustomer($request->user(), $order);

        return response()->json([
            'message' => __('shop.order.cancelled'),
            'data' => new OrderResource($cancelled->load(self::ITEMS)),
        ]);
    }

    // POST /api/v1/orders/{order}/return-request  (needs a login)
    public function requestReturn(StoreReturnRequest $request, ReturnRequestService $returns, int $order): JsonResponse
    {
        $data = $request->validated();
        $record = $returns->ask($request->user(), $order, $data['reason'], $data['note'] ?? null);

        return response()->json([
            'message' => __('shop.return.sent'),
            'data' => new OrderResource($record->load(self::DETAILS)),
        ], 201);
    }
}
