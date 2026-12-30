<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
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
            ->with([self::ITEMS, 'statusHistories', 'payments.refund', 'loyaltyTransactions'])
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
}
