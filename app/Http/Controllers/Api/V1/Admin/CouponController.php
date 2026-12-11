<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveCouponRequest;
use App\Http\Resources\AdminCouponResource;
use App\Models\Coupon;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CouponController extends Controller
{
    // GET /admin/coupons?search=...&status=active
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = Coupon::query()->withCount([
            // Only uses that still stand
            'usages as used_count' => fn ($usages) => $usages->whereNull('released_at'),
        ]);

        if ($search = $request->query('search')) {
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('code', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        if ($status = $request->query('status')) {
            $query->where('is_active', $status === 'active');
        }

        return AdminCouponResource::collection(
            $query->latest()->orderByDesc('id')->paginate($request->integer('per_page', 15))->withQueryString()
        );
    }

    // POST /admin/coupons
    public function store(SaveCouponRequest $request): JsonResponse
    {
        // A new coupon is active unless the form says otherwise
        $coupon = Coupon::create($this->cleanData($request->validated()) + ['is_active' => true]);

        app(AuditLogger::class)->record(
            $request->user(),
            'coupon.created',
            "Created coupon {$coupon->code}.",
            $coupon,
            ['type' => $coupon->type, 'value' => (float) $coupon->value],
        );

        return (new AdminCouponResource($coupon))->response()->setStatusCode(201);
    }

    // PATCH /admin/coupons/{coupon}
    public function update(SaveCouponRequest $request, Coupon $coupon): AdminCouponResource
    {
        $coupon->update($this->cleanData($request->validated()));

        app(AuditLogger::class)->record(
            $request->user(),
            'coupon.updated',
            "Updated coupon {$coupon->code}.",
            $coupon,
            ['changed' => array_keys($coupon->getChanges())],
        );

        return new AdminCouponResource($coupon);
    }

    // DELETE /admin/coupons/{coupon}: only a coupon that no order has used
    public function destroy(Request $request, Coupon $coupon): JsonResponse
    {
        if ($coupon->usages()->exists()) {
            return response()->json([
                'message' => 'This coupon was used by orders, so it cannot be deleted. Deactivate it instead.',
            ], 409);
        }

        app(AuditLogger::class)->record(
            $request->user(),
            'coupon.deleted',
            "Deleted coupon {$coupon->code}.",
            $coupon,
        );

        $coupon->delete();

        return response()->json(['message' => 'The coupon was deleted.']);
    }

    // A cap only makes sense for a percent discount
    private function cleanData(array $data): array
    {
        if (($data['type'] ?? null) === 'fixed') {
            $data['max_discount'] = null;
        }

        return $data;
    }
}
