<?php

namespace App\Notifications;

use App\Models\Product;
use App\Models\Review;

// STAFF (reviews.moderate): "A new review of Silver Ring waits for approval"
class NewReviewForStaff extends ShopNotification
{
    public function __construct(
        public Review $review,
        public Product $product,
    ) {}

    public function key(): string
    {
        return 'staff.review.new';
    }

    public function params(): array
    {
        return [
            'review_id' => $this->review->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'rating' => (int) $this->review->rating,
        ];
    }
}
