<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Events\AdminCountsChanged;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminReviewResource;
use App\Models\Review;
use App\Services\AuditLogger;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(private ReviewService $reviews) {}

    // GET /admin/reviews?status=pending&search=...
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', 'in:pending,approved,hidden'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = Review::query()->with(['user:id,name,email', 'product:id,name,name_km,slug']);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('search')) {
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('comment', 'like', $like)
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', $like))
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like));
            });
        }

        $reviews = $query
            ->latest()
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        // How many reviews wait in each status (for the tabs of the admin screen)
        $counts = Review::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return AdminReviewResource::collection($reviews)->additional([
            'counts' => [
                'pending' => (int) ($counts['pending'] ?? 0),
                'approved' => (int) ($counts['approved'] ?? 0),
                'hidden' => (int) ($counts['hidden'] ?? 0),
            ],
        ]);
    }

    // PATCH /admin/reviews/{review}/status: approve, hide or set back to pending
    public function updateStatus(Request $request, Review $review)
    {
        $data = $request->validate([
            'status' => ['required', 'in:pending,approved,hidden'],
        ]);

        $review->load(['user:id,name,email', 'product:id,name,name_km,slug']);
        $old = $review->status;

        // Saving the same status again changes nothing and is not logged
        if ($old !== $data['status']) {
            $review->update(['status' => $data['status']]);
            $this->reviews->refreshProductStats($review->product_id);

            app(AuditLogger::class)->record(
                $request->user(),
                'review.status_changed',
                "Changed review #{$review->id} of \"{$review->product?->name}\" from {$old} to {$data['status']}.",
                $review,
                ['from' => $old, 'to' => $data['status'], 'product_id' => $review->product_id],
            );

            // LIVE: the admin menu badge counts only the pending reviews
            if ($old === 'pending' || $data['status'] === 'pending') {
                AdminCountsChanged::dispatch();
            }
        }

        return new AdminReviewResource($review);
    }

    // DELETE /admin/reviews/{review}
    public function destroy(Request $request, Review $review): JsonResponse
    {
        $review->load('product:id,name');
        $productId = $review->product_id;

        app(AuditLogger::class)->record(
            $request->user(),
            'review.deleted',
            "Deleted review #{$review->id} of \"{$review->product?->name}\".",
            $review,
            ['product_id' => $productId, 'user_id' => $review->user_id, 'rating' => $review->rating],
        );

        $review->delete();
        $this->reviews->refreshProductStats($productId);

        // LIVE: one review less to check (the admin menu badge)
        if ($review->status === 'pending') {
            AdminCountsChanged::dispatch();
        }

        return response()->json(['message' => 'The review was deleted.']);
    }
}
