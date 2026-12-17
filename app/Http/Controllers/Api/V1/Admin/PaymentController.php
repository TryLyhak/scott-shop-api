<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminPaymentIndexRequest;
use App\Http\Resources\Admin\AdminPaymentResource;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class PaymentController extends Controller
{
    /** GET /api/v1/admin/payments (needs payments.view) */
    public function index(AdminPaymentIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // Everything a row shows is loaded once for the whole page (no query per row)
        $query = Payment::query()->with([
            'order:id,order_number,status,payment_status,user_id',
            'order.user:id,name,email',
            'confirmedBy:id,name',
            'reviewedBy:id,name',
            'refund.createdBy:id,name',
            'refund.completedBy:id,name',
        ]);

        if (! empty($filters['search'])) {
            $search = trim($filters['search']);
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by staff are plain text
            $query->where(function ($q) use ($search, $like) {
                $q->where('merchant_reference', $search)
                    ->orWhere('provider_reference', $search)
                    ->orWhereHas('order', fn ($order) => $order
                        ->where('order_number', 'like', $like)
                        ->orWhereHas('user', fn ($user) => $user
                            ->where('name', 'like', $like)
                            ->orWhere('email', 'like', $like)));
            });
        }

        foreach (['status', 'method', 'gateway'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        // open = flagged and waiting for a staff decision; resolved = decided; any = ever flagged
        match ($filters['flag'] ?? null) {
            'open' => $query->withOpenFlag(),
            'resolved' => $query->whereNotNull('flagged_at')->whereNotNull('reviewed_at'),
            'any' => $query->whereNotNull('flagged_at'),
            default => null,
        };

        match ($filters['refund'] ?? null) {
            'none' => $query->doesntHave('refund'),
            'any' => $query->has('refund'),
            'awaiting_manual', 'completed' => $query->whereHas('refund', fn ($refund) => $refund->where('status', $filters['refund'])),
            default => null,
        };

        // The days are Phnom Penh days: turned into UTC times, like the database stores them
        $timezone = config('shop.timezone');
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'], $timezone)->startOfDay()->utc());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<', Carbon::parse($filters['date_to'], $timezone)->addDay()->startOfDay()->utc());
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'amount_desc' => $query->orderByDesc('amount')->orderByDesc('id'),
            'amount_asc' => $query->orderBy('amount')->orderBy('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        return AdminPaymentResource::collection($query->paginate($filters['per_page'] ?? 25)->withQueryString())
            ->additional(['meta' => [
                // Refunds approved but not sent in the PayWay portal yet: shown as a reminder on the page
                'awaiting_refunds' => Refund::where('status', 'awaiting_manual')->count(),
                // Flagged payments nobody decided on yet: shown as a warning on the page
                'open_flags' => Payment::withOpenFlag()->count(),
            ]]);
    }

    /** GET /api/v1/admin/payments/{payment} (needs payments.view) */
    public function show(int $payment): AdminPaymentResource
    {
        $record = Payment::with([
            'order:id,order_number,status,payment_status,user_id',
            'order.user:id,name,email',
            'confirmedBy:id,name',
            'reviewedBy:id,name',
            'refund.createdBy:id,name',
            'refund.completedBy:id,name',
            // The newest message first: a waiting payment can have many status checks
            'events' => fn ($events) => $events->orderByDesc('created_at')->orderByDesc('id'),
        ])->findOrFail($payment);

        return new AdminPaymentResource($record);
    }
}
