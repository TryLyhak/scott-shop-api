<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Services\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshDatabase;

    // The customer receives the product: an order that reached "delivered"
    private function deliveredOrderFor(User $customer, Product $product): void
    {
        $order = $this->placeOrder($customer, $product);
        $order->update(['status' => 'delivered']);
    }

    private function makeReview(User $user, Product $product, array $attributes = []): Review
    {
        return Review::create(array_merge([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'rating' => 5,
            'title' => 'Great',
            'comment' => 'Loved it',
            'status' => 'approved',
        ], $attributes));
    }

    // ---- Public list ----

    public function test_the_public_list_shows_only_approved_reviews_with_a_summary(): void
    {
        $product = $this->makeProduct();
        $this->makeReview($this->makeCustomer(), $product, ['rating' => 5]);
        $this->makeReview($this->makeCustomer(), $product, ['rating' => 1, 'status' => 'pending']);
        $this->makeReview($this->makeCustomer(), $product, ['rating' => 1, 'status' => 'hidden']);

        $response = $this->getJson("/api/v1/products/{$product->slug}/reviews")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.count', 1)
            ->assertJsonPath('summary.distribution.5', 1)
            ->assertJsonMissingPath('data.0.user'); // no email or account data

        $this->assertEquals(5, $response->json('summary.average'));
    }

    public function test_reviews_of_an_unknown_product_give_404(): void
    {
        $this->getJson('/api/v1/products/does-not-exist/reviews')->assertStatus(404);
    }

    // ---- Writing a review ----

    public function test_guests_cannot_write_reviews(): void
    {
        $product = $this->makeProduct();

        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 5])->assertStatus(401);
    }

    public function test_a_customer_without_a_delivered_order_cannot_review(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();

        // An order that is still pending does not count
        $this->placeOrder($customer, $product);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 5])->assertStatus(403);

        $this->assertDatabaseCount('reviews', 0);
    }

    public function test_a_customer_with_a_delivered_order_can_review_and_it_starts_pending(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();
        $this->deliveredOrderFor($customer, $product);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/products/{$product->id}/reviews", [
            'rating' => 4,
            'title' => 'Good',
            'comment' => 'Nice product',
        ])->assertStatus(201)->assertJsonPath('data.status', 'pending');

        // Not public yet, and the product stats do not move
        $this->getJson("/api/v1/products/{$product->slug}/reviews")->assertJsonCount(0, 'data');
        $this->assertEquals(0, $product->fresh()->reviews_count);
    }

    public function test_a_customer_cannot_review_the_same_product_twice(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();
        $this->deliveredOrderFor($customer, $product);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 5])->assertStatus(201);
        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 1])->assertStatus(409);

        $this->assertDatabaseCount('reviews', 1);
    }

    public function test_the_rating_must_be_between_1_and_5(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();
        $this->deliveredOrderFor($customer, $product);

        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 0])->assertStatus(422);
        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 6])->assertStatus(422);
        $this->postJson("/api/v1/products/{$product->id}/reviews", [])->assertStatus(422);

        $this->assertDatabaseCount('reviews', 0);
    }

    // ---- My review ----

    public function test_my_review_endpoint_reports_purchase_and_review(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/products/{$product->id}/my-review")
            ->assertOk()
            ->assertJsonPath('has_purchased', false)
            ->assertJsonPath('data', null);

        $this->deliveredOrderFor($customer, $product);
        Sanctum::actingAs($customer);
        $this->makeReview($customer, $product, ['status' => 'pending']);

        $this->getJson("/api/v1/products/{$product->id}/my-review")
            ->assertOk()
            ->assertJsonPath('has_purchased', true)
            ->assertJsonPath('data.status', 'pending');
    }

    // ---- Editing and deleting ----

    public function test_editing_a_review_sends_it_back_to_pending(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();
        $review = $this->makeReview($customer, $product, ['status' => 'approved']);
        app(ReviewService::class)->refreshProductStats($product->id);

        Sanctum::actingAs($customer);
        $this->patchJson("/api/v1/reviews/{$review->id}", ['rating' => 2, 'comment' => 'Changed my mind'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.rating', 2);

        // It left the public list, so the product has no rating again
        $this->assertEquals(0, $product->fresh()->reviews_count);
    }

    public function test_customers_cannot_change_or_delete_other_peoples_reviews(): void
    {
        $product = $this->makeProduct();
        $review = $this->makeReview($this->makeCustomer(), $product);

        Sanctum::actingAs($this->makeCustomer());

        $this->patchJson("/api/v1/reviews/{$review->id}", ['rating' => 1])->assertStatus(404);
        $this->deleteJson("/api/v1/reviews/{$review->id}")->assertStatus(404);

        $this->assertDatabaseHas('reviews', ['id' => $review->id, 'rating' => 5]);
    }

    public function test_a_customer_can_delete_their_own_review(): void
    {
        $product = $this->makeProduct();
        $customer = $this->makeCustomer();
        $review = $this->makeReview($customer, $product);
        app(ReviewService::class)->refreshProductStats($product->id);
        $this->assertEquals(1, $product->fresh()->reviews_count);

        Sanctum::actingAs($customer);
        $this->deleteJson("/api/v1/reviews/{$review->id}")->assertOk();

        $this->assertDatabaseCount('reviews', 0);
        $this->assertEquals(0, $product->fresh()->reviews_count);
    }

    // ---- Moderation ----

    public function test_only_staff_with_the_permission_can_moderate(): void
    {
        $product = $this->makeProduct();
        $review = $this->makeReview($this->makeCustomer(), $product, ['status' => 'pending']);

        // Order staff do not have reviews.moderate
        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson('/api/v1/admin/reviews')->assertStatus(403);
        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'approved'])->assertStatus(403);

        // A customer is not staff at all
        Sanctum::actingAs($this->makeCustomer());
        $this->getJson('/api/v1/admin/reviews')->assertStatus(403);

        // A store manager is allowed
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->getJson('/api/v1/admin/reviews')->assertOk();
    }

    public function test_the_admin_list_filters_by_status_and_counts_each_status(): void
    {
        $product = $this->makeProduct();
        $this->makeReview($this->makeCustomer(), $product, ['status' => 'pending']);
        $this->makeReview($this->makeCustomer(), $product, ['status' => 'pending']);
        $this->makeReview($this->makeCustomer(), $product, ['status' => 'approved']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->getJson('/api/v1/admin/reviews?status=pending')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('counts.pending', 2)
            ->assertJsonPath('counts.approved', 1)
            ->assertJsonPath('counts.hidden', 0);
    }

    public function test_approving_reviews_updates_the_product_rating_and_is_audited(): void
    {
        $product = $this->makeProduct();
        $first = $this->makeReview($this->makeCustomer(), $product, ['rating' => 5, 'status' => 'pending']);
        $second = $this->makeReview($this->makeCustomer(), $product, ['rating' => 4, 'status' => 'pending']);

        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->patchJson("/api/v1/admin/reviews/{$first->id}/status", ['status' => 'approved'])->assertOk();
        $this->patchJson("/api/v1/admin/reviews/{$second->id}/status", ['status' => 'approved'])->assertOk();

        // The catalog shows 4.5 stars from 2 reviews
        $response = $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.reviews_count', 2);
        $this->assertEquals(4.5, $response->json('data.rating_average'));

        $this->assertDatabaseHas('audit_logs', ['action' => 'review.status_changed']);
    }

    public function test_hiding_a_review_removes_it_from_the_public_and_the_rating(): void
    {
        $product = $this->makeProduct();
        $review = $this->makeReview($this->makeCustomer(), $product, ['rating' => 5]);
        app(ReviewService::class)->refreshProductStats($product->id);

        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'hidden'])->assertOk();

        $this->getJson("/api/v1/products/{$product->slug}/reviews")->assertJsonCount(0, 'data');
        $this->assertEquals(0, $product->fresh()->reviews_count);
    }

    public function test_an_invalid_status_is_rejected_and_the_same_status_is_not_logged_again(): void
    {
        $product = $this->makeProduct();
        $review = $this->makeReview($this->makeCustomer(), $product, ['status' => 'approved']);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'banana'])->assertStatus(422);

        // Approving an approved review changes nothing
        $this->patchJson("/api/v1/admin/reviews/{$review->id}/status", ['status' => 'approved'])->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'review.status_changed']);
    }

    public function test_staff_can_delete_a_review_and_it_is_audited(): void
    {
        $product = $this->makeProduct();
        $review = $this->makeReview($this->makeCustomer(), $product);
        app(ReviewService::class)->refreshProductStats($product->id);

        Sanctum::actingAs($this->makeStaff('store_manager'));
        $this->deleteJson("/api/v1/admin/reviews/{$review->id}")->assertOk();

        $this->assertDatabaseCount('reviews', 0);
        $this->assertEquals(0, $product->fresh()->reviews_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'review.deleted']);
    }

    /**
     * Name in the account => name shown with the public review.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function reviewerNames(): array
    {
        return [
            'first and last name' => ['Dara Sok', 'Dara S.'],
            'three words: the initial of the last one' => ['Sok Dara Chan', 'Sok C.'],
            'one word' => ['Dara', 'Dara'],
            'extra spaces' => ["  Dara \t  Sok  ", 'Dara S.'],
            'lower case last name' => ['dara sok', 'dara S.'],
            'Khmer name' => ['សុខ ដារ៉ា', 'សុខ ដ.'],
            'Khmer name with a zero-width space' => ["សុខ\u{200B}ដារ៉ា", 'សុខ ដ.'],
            'Khmer one word' => ['ដារ៉ា', 'ដារ៉ា'],
            'a note in brackets is skipped' => ['QA Tester One (edited)', 'QA O.'],
            'a number at the end is skipped' => ['Dara 2', 'Dara'],
            'a dash alone is not a word' => ['Dara - Sok', 'Dara S.'],
            'accented letters' => ['Élodie ångström', 'Élodie Å.'],
            'empty name' => ['', 'Customer'],
            'only spaces' => ['   ', 'Customer'],
            'only symbols' => ['- ()', 'Customer'],
        ];
    }

    #[DataProvider('reviewerNames')]
    public function test_the_public_list_shows_a_short_private_reviewer_name(string $accountName, string $shown): void
    {
        $product = $this->makeProduct();
        $this->makeReview($this->makeCustomer(['name' => $accountName]), $product);

        $this->getJson("/api/v1/products/{$product->slug}/reviews")
            ->assertOk()
            ->assertJsonPath('data.0.reviewer', $shown);
    }

    public function test_a_reviewer_without_a_name_is_called_customer_in_khmer_too(): void
    {
        $product = $this->makeProduct();
        $this->makeReview($this->makeCustomer(['name' => '']), $product);

        $this->getJson("/api/v1/products/{$product->slug}/reviews", ['Accept-Language' => 'km'])
            ->assertOk()
            ->assertJsonPath('data.0.reviewer', 'អតិថិជន');
    }
}
