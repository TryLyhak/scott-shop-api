<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\AdminCountsChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReviewRequest;
use App\Http\Resources\ReviewResource;
use App\Models\Product;
use App\Models\Review;
use App\Notifications\NewReviewForStaff;
use App\Services\NotificationService;
use App\Services\ReviewService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(
        private ReviewService $reviews,
        private NotificationService $notifications,
    ) {}

    // GET /products/{slug}/reviews (public): the approved reviews of a product
    public function index(string $slug)
    {
        $product = Product::query()->visibleInShop()->where('slug', $slug)->firstOrFail();

        $list = Review::query()
            ->approved()
            ->where('product_id', $product->id)
            ->with('user:id,name')
            ->latest()
            ->orderByDesc('id')
            ->paginate(10);

        return ReviewResource::collection($list)->additional([
            'summary' => $this->reviews->summary($product->id),
        ]);
    }

    // GET /products/{product}/my-review: my own review (any status) and whether I may write one
    public function mine(Request $request, Product $product): JsonResponse
    {
        $user = $request->user();

        $review = Review::query()
            ->where('product_id', $product->id)
            ->where('user_id', $user->id)
            ->with('user:id,name')
            ->first();

        return response()->json([
            'data' => $review ? new ReviewResource($review) : null,
            'has_purchased' => $this->reviews->hasPurchased($user, $product),
        ]);
    }

    // POST /products/{product}/reviews: write a review
    public function store(ReviewRequest $request, Product $product): JsonResponse
    {
        abort_unless($product->isVisibleInShop(), 404);

        $user = $request->user();

        // Only customers who received the product can review it
        if (! $this->reviews->hasPurchased($user, $product)) {
            return response()->json([
                'message' => __('shop.review.not_delivered'),
            ], 403);
        }

        $alreadyReviewed = Review::query()
            ->where('product_id', $product->id)
            ->where('user_id', $user->id)
            ->exists();

        $conflict = response()->json([
            'message' => __('shop.review.already_reviewed'),
        ], 409);

        if ($alreadyReviewed) {
            return $conflict;
        }

        try {
            $review = Review::create([
                ...$request->validated(),
                'product_id' => $product->id,
                'user_id' => $user->id,
                'status' => 'pending', // staff approve it before the public sees it
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two requests at the same moment: the unique index stopped the second one
            return $conflict;
        }

        // Staff who moderate reviews see that a new one waits for their approval
        $this->notifications->toStaffWith('reviews.moderate', new NewReviewForStaff($review, $product));
        AdminCountsChanged::dispatch(); // LIVE: the admin menu badge

        return response()->json([
            'message' => __('shop.review.thanks'),
            'data' => new ReviewResource($review->load('user:id,name')),
        ], 201);
    }

    // PATCH /reviews/{review}: edit my own review (it goes back to pending)
    public function update(ReviewRequest $request, Review $review): JsonResponse
    {
        // Somebody else's review looks like a review that does not exist
        abort_unless($review->user_id === $request->user()->id, 404);

        $wasPending = $review->status === 'pending';

        $review->update([
            ...$request->validated(),
            'status' => 'pending',
        ]);

        $this->reviews->refreshProductStats($review->product_id);

        // LIVE: it waits for the staff again (the admin menu badge)
        if (! $wasPending) {
            AdminCountsChanged::dispatch();
        }

        return response()->json([
            'message' => __('shop.review.updated'),
            'data' => new ReviewResource($review->load('user:id,name')),
        ]);
    }

    // DELETE /reviews/{review}: delete my own review
    public function destroy(Request $request, Review $review): JsonResponse
    {
        abort_unless($review->user_id === $request->user()->id, 404);

        $review->delete();
        $this->reviews->refreshProductStats($review->product_id);

        // LIVE: one review less to check (the admin menu badge)
        if ($review->status === 'pending') {
            AdminCountsChanged::dispatch();
        }

        return response()->json(['message' => __('shop.review.deleted')]);
    }
}
