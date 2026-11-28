<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Http\Resources\OrderResource;
use App\Services\CheckoutService;
use Illuminate\Http\JsonResponse;

class CheckoutController extends Controller
{
    // POST /api/v1/checkout  (needs a login)
    public function store(CheckoutRequest $request, CheckoutService $checkout): JsonResponse
    {
        [$order, $created] = $checkout->placeOrder($request->user(), $request->validated());

        return response()->json([
            'message' => $created ? 'Order placed successfully' : 'This order was already placed',
            'data'    => new OrderResource($order),
        ], $created ? 201 : 200);
    }
}
