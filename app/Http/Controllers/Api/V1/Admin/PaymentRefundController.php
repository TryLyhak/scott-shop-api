<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CompleteRefundRequest;
use App\Http\Requests\Admin\RefundPaymentRequest;
use App\Http\Resources\Admin\AdminOrderResource;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\RefundService;
use Illuminate\Http\JsonResponse;

class PaymentRefundController extends Controller
{
    // POST /api/v1/admin/payments/{payment}/refund  (needs payments.refund)
    public function store(RefundPaymentRequest $request, RefundService $refunds, int $payment): JsonResponse
    {
        $data = $request->validated();
        $refund = $refunds->refund(
            $request->user(),
            $payment,
            $data['reason'],
            isset($data['restock']) ? (bool) $data['restock'] : null,
        );

        return response()->json([
            'message' => __($refund->status === 'completed' ? 'shop.refund.done' : 'shop.refund.approved'),
            'data' => new AdminOrderResource(Order::with(OrderService::ADMIN_DETAILS)->findOrFail($refund->order_id)),
        ], 201);
    }

    // POST /api/v1/admin/payments/{payment}/refund/complete  (needs payments.refund)
    public function complete(CompleteRefundRequest $request, RefundService $refunds, int $payment): JsonResponse
    {
        $data = $request->validated();
        $refund = $refunds->complete(
            $request->user(),
            $payment,
            $data['portal_reference'] ?? null,
            $data['note'] ?? null,
        );

        return response()->json([
            'message' => __('shop.refund.completed'),
            'data' => new AdminOrderResource(Order::with(OrderService::ADMIN_DETAILS)->findOrFail($refund->order_id)),
        ]);
    }
}
