<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryZoneResource;
use App\Models\DeliveryZone;
use App\Services\CartService;
use App\Services\DeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Services\CouponService;

class DeliveryController extends Controller
{
    // GET /api/v1/delivery/zones  (public): the active zones with their fees
    public function zones(): AnonymousResourceCollection
    {
        $zones = DeliveryZone::query()
            ->where('is_active', true)
            ->with('provinces')
            ->orderBy('sort_order')
            ->get();

        return DeliveryZoneResource::collection($zones);
    }

    // GET /api/v1/delivery/quote?address_id=3&coupon_code=WELCOME10  (needs a login)
    public function quote(
        Request $request,
        CartService $carts,
        DeliveryService $delivery,
        CouponService $coupons,
    ): JsonResponse {
        $request->validate([
            'address_id'  => ['required', 'integer'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
        ]);

        // Only one of the customer's own addresses. Anyone else's gives a 404.
        $address = $request->user()->addresses()->findOrFail($request->integer('address_id'));

        // The subtotal comes from the server cart, never from the browser
        $summary = $carts->summarize($request->user()->cart);
        $subtotalCents = (int) round($summary['subtotal'] * 100);

        // An optional coupon, checked by the same rules as the checkout
        $discountCents = 0;
        $discount = null;

        if ($code = trim((string) $request->query('coupon_code'))) {
            $result = $coupons->evaluate($request->user(), $code, $subtotalCents);
            $discountCents = $result['discount_cents'];

            $discount = [
                'code'        => $result['coupon']->code,
                'description' => $result['coupon']->description,
                'amount'      => $discountCents / 100,
            ];
        }

        // Free delivery is judged on the amount left after the discount
        $quote = $delivery->quote($address->province, $subtotalCents - $discountCents);

        if (! $quote) {
            return response()->json([
                'message' => 'We do not deliver to this province yet.',
            ], 422);
        }

        $feeCents = (int) round($quote['fee'] * 100);

        return response()->json([
            'data' => [
                'address_id' => $address->id,
                'province'   => $address->province,
                'subtotal'   => $summary['subtotal'],
                'discount'   => $discount, // null when no coupon was used
                'delivery'   => $quote,
                'total'      => ($subtotalCents - $discountCents + $feeCents) / 100,
            ],
        ]);
    }
}
