<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PaymentFlagDecisionRequest;
use App\Services\PaymentFlagService;
use Illuminate\Http\JsonResponse;

// The staff decisions on a flagged payment. Refunding one uses the normal refund route.
class PaymentFlagController extends Controller
{
    public function __construct(private PaymentFlagService $flags) {}

    /** POST /api/v1/admin/payments/{payment}/review (needs payments.verify) */
    public function review(PaymentFlagDecisionRequest $request, PaymentController $payments, int $payment): JsonResponse
    {
        $this->flags->review($request->user(), $payment, trim($request->validated('note')));

        return response()->json([
            'message' => __('shop.flag.reviewed'),
            'data' => $payments->show($payment),
        ]);
    }

    /** POST /api/v1/admin/payments/{payment}/confirm (needs payments.confirm_manual: super_admin) */
    public function confirm(PaymentFlagDecisionRequest $request, PaymentController $payments, int $payment): JsonResponse
    {
        $this->flags->confirm($request->user(), $payment, trim($request->validated('note')));

        return response()->json([
            'message' => __('shop.flag.confirmed'),
            'data' => $payments->show($payment),
        ]);
    }
}
