<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdjustLoyaltyRequest;
use App\Http\Resources\LoyaltyTransactionResource;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class CustomerLoyaltyController extends Controller
{
    // GET /api/v1/admin/customers/{customer}/loyalty  (needs customers.view): balance and history
    public function index(Request $request, LoyaltyService $loyalty, int $customer): AnonymousResourceCollection
    {
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);

        // Only real customers: a staff account gives a 404
        $record = User::customers()->findOrFail($customer);

        $transactions = LoyaltyTransaction::query()
            ->whereIn('account_id', LoyaltyAccount::where('user_id', $record->id)->select('id'))
            ->with(['order:id,order_number', 'createdBy:id,name'])
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        return LoyaltyTransactionResource::collection($transactions)
            ->additional(['balance' => $loyalty->balanceOf($record)]);
    }

    // POST /api/v1/admin/customers/{customer}/loyalty/adjust  (needs loyalty.adjust)
    public function adjust(AdjustLoyaltyRequest $request, LoyaltyService $loyalty, AuditLogger $audit, int $customer): JsonResponse
    {
        $record = User::customers()->findOrFail($customer);
        $points = $request->integer('points');
        $note = trim($request->string('note'));

        // The change and its audit entry are saved together, or not at all
        $transaction = DB::transaction(function () use ($request, $loyalty, $audit, $record, $points, $note) {
            $transaction = $loyalty->adjust($request->user(), $record, $points, $note);

            $audit->record(
                $request->user(),
                'loyalty.adjusted',
                sprintf('Adjusted the points of %s by %+d.', $record->email, $points),
                $record,
                ['points' => $points, 'balance_after' => $transaction->balance_after, 'note' => $note],
            );

            return $transaction;
        });

        return response()->json([
            'message' => 'Points updated',
            'data' => [
                'balance' => $transaction->balance_after,
                'transaction' => new LoyaltyTransactionResource($transaction->load('createdBy:id,name')),
            ],
        ], 201);
    }
}
