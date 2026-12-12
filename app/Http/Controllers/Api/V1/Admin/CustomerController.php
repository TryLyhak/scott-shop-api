<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminCustomerIndexRequest;
use App\Http\Requests\Admin\UpdateCustomerStatusRequest;
use App\Http\Resources\AddressResource;
use App\Http\Resources\Admin\AdminCustomerResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LoyaltyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CustomerController extends Controller
{
    // Orders with these statuses are left out of the money total
    private const NOT_COUNTED = ['cancelled', 'returned'];

    // GET /api/v1/admin/customers  (needs customers.view)
    public function index(AdminCustomerIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $query = $this->withFigures(User::customers());

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);
            });
        }

        // "false" and "0" are real filters, so this must not use empty()
        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('id'),
            'name' => $query->orderBy('name')->orderBy('id'),
            'ordered_desc' => $query->orderByDesc('total_ordered')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $customers = $query->paginate($filters['per_page'] ?? 15)->withQueryString();

        return AdminCustomerResource::collection($customers);
    }

    // GET /api/v1/admin/customers/{customer}  (needs customers.view)
    public function show(int $customer): JsonResponse
    {
        // Only real customers: a staff account gives a 404
        $record = $this->withFigures(User::customers())->with('addresses')->findOrFail($customer);

        $recentOrders = $record->orders()
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn ($order) => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
                'total' => (float) $order->total,
                'created_at' => $order->created_at,
            ])
            ->values();

        return response()->json([
            'data' => array_merge((new AdminCustomerResource($record))->resolve(), [
                'addresses' => AddressResource::collection($record->addresses)->resolve(),
                'recent_orders' => $recentOrders,
                // The points balance (the history is at /admin/customers/{id}/loyalty)
                'loyalty_balance' => app(LoyaltyService::class)->balanceOf($record),
            ]),
        ]);
    }

    // PATCH /api/v1/admin/customers/{customer}/status  (needs customers.update)
    public function updateStatus(UpdateCustomerStatusRequest $request, AuditLogger $audit, int $customer): JsonResponse
    {
        // Only real customers: a staff account gives a 404, so it can never be switched off here
        $record = User::customers()->findOrFail($customer);
        $active = $request->boolean('is_active');
        $changed = (bool) $record->is_active !== $active;

        $record->update(['is_active' => $active]);

        // A deactivated customer is signed out everywhere at once
        if (! $active) {
            $record->tokens()->delete();
        }

        // Only a real change is written to the audit trail
        if ($changed) {
            $audit->record(
                $request->user(),
                $active ? 'customer.activated' : 'customer.deactivated',
                ($active ? 'Activated' : 'Deactivated')." the customer account {$record->email}",
                $record,
            );
        }

        return response()->json([
            'message' => $active ? 'Account activated' : 'Account deactivated. The customer was signed out.',
            'data' => new AdminCustomerResource($this->withFigures(User::customers())->findOrFail($customer)),
        ]);
    }

    // Adds the order figures to a query of customers
    private function withFigures(Builder $query): Builder
    {
        return $query
            ->withCount('orders')
            ->withSum(
                ['orders as total_ordered' => fn ($orders) => $orders->whereNotIn('status', self::NOT_COUNTED)],
                'total'
            )
            ->withMax('orders as last_order_at', 'created_at')
            // A MAX() comes back as plain text with no time zone; as a date it is sent in UTC ("...Z")
            ->withCasts(['last_order_at' => 'datetime']);
    }
}
