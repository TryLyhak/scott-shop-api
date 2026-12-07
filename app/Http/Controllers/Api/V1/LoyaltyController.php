<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\LoyaltyTransactionResource;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class LoyaltyController extends Controller
{
    // GET /api/v1/loyalty  (needs a login): the balance and the rules, for display
    public function show(Request $request, LoyaltyService $loyalty): JsonResponse
    {
        return response()->json([
            'data' => [
                'enabled' => $loyalty->enabled(),
                'balance' => $loyalty->balanceOf($request->user()),
                'earn_rate' => (float) config('loyalty.earn_rate'),
                'point_value' => (float) config('loyalty.point_value'),
                'min_redeem' => (int) config('loyalty.min_redeem'),
                'max_redeem_percent' => (int) config('loyalty.max_redeem_percent'),
                'expiry_months' => config('loyalty.expiry_months'),
            ],
        ]);
    }

    // GET /api/v1/loyalty/transactions  (needs a login): the customer's own history, newest first
    public function transactions(Request $request): AnonymousResourceCollection
    {
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);

        // Only this customer's account. No account yet = an empty list (nothing is created here).
        $accountIds = LoyaltyAccount::where('user_id', $request->user()->id)->select('id');

        $transactions = LoyaltyTransaction::query()
            ->whereIn('account_id', $accountIds)
            ->with('order:id,order_number')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        return LoyaltyTransactionResource::collection($transactions);
    }
}
