<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeliveryZoneResource;
use App\Models\DeliveryZone;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\DeliveryService;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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

    // GET /api/v1/delivery/quote?address_id=3&coupon_code=WELCOME10&redeem_points=200  (needs a login)
    public function quote(
        Request $request,
        CartService $carts,
        DeliveryService $delivery,
        CouponService $coupons,
        LoyaltyService $loyalty,
    ): JsonResponse {
        $request->validate([
            'address_id' => ['required', 'integer'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:100000000'],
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
                'code' => $result['coupon']->code,
                'description' => $result['coupon']->description,
                'amount' => $discountCents / 100,
            ];
        }

        // Loyalty points, checked by the same rules as the checkout (after flash prices and coupon)
        $eligibleCents = $subtotalCents - $discountCents;
        $points = $loyalty->evaluate($request->user(), $request->integer('redeem_points'), $eligibleCents);

        // Free delivery is judged on the amount left after the coupon (points do not change it)
        $quote = $delivery->quote($address->province, $eligibleCents);

        if (! $quote) {
            return response()->json([
                'message' => 'We do not deliver to this province yet.',
            ], 422);
        }

        $feeCents = (int) round($quote['fee'] * 100);

        return response()->json([
            'data' => [
                'address_id' => $address->id,
                'province' => $address->province,
                'subtotal' => $summary['subtotal'],
                'discount' => $discount, // null when no coupon was used
                // The balance and limits for the "Use points" box, plus what is used now
                'loyalty' => $loyalty->summaryFor($request->user(), $eligibleCents) + [
                    'points' => $points['points'],
                    'amount' => $points['discount_cents'] / 100,
                ],
                'delivery' => $quote,
                'total' => ($eligibleCents - $points['discount_cents'] + $feeCents) / 100,
            ],
        ]);
    }
}
