<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Http\Resources\OrderResource;
use App\Notifications\OrderConfirmation;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    // POST /api/v1/checkout  (needs a login)
    public function store(CheckoutRequest $request, CheckoutService $checkout): JsonResponse
    {
        [$order, $created] = $checkout->placeOrder($request->user(), $request->validated());

        // The email goes out after the answer, so a slow mail server never slows the customer down.
        // rescue(): a mail problem is logged, and the order stays placed.
        if ($created) {
            $customer = $request->user();
            defer(fn () => rescue(fn () => $customer->notify(new OrderConfirmation($order))));
        }

        return response()->json([
            'message' => $created ? __('shop.checkout.placed') : __('shop.checkout.already_placed'),
            'data' => new OrderResource($order),
        ], $created ? 201 : 200);
    }
}
