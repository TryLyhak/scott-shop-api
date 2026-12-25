<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PromotionalBanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->travelTo('2026-12-17 03:00:00'); // UTC = 10:00 in Phnom Penh
    }

    private function signInManager(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
    }

    // A wide picture that passes the rules (1600 x 600)
    private function picture(int $width = 1600, string $name = 'banner.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, $width, 600);
    }

    // A banner saved straight in the database (the picture file is not needed for most tests)
    private function makeBanner(array $attributes = []): PromotionalBanner
    {
        static $counter = 0;
        $counter++;

        return PromotionalBanner::create($attributes + [
            'title' => "Banner {$counter}",
            'image_path' => "banners/x/{$counter}.jpg",
            'sort_order' => $counter,
            'is_active' => true,
        ]);
    }

    private function lastAudit(string $action): AuditLog
    {
        return AuditLog::where('action', $action)->latest('id')->firstOrFail();
    }

    public function test_a_store_manager_creates_a_banner_with_its_picture_and_phnom_penh_dates(): void
    {
        $this->signInManager();

        $banner = $this->post('/api/v1/admin/banners', [
            'title' => 'Rainy season sale',
            'title_km' => 'ការលក់រដូវវស្សា',
            'button_text' => 'Shop now',
            'link_url' => '/product-page?category=phones',
            'starts_at' => '2026-12-20T09:00', // Phnom Penh time
            'ends_at' => '2026-12-31T23:30',
            'image' => $this->picture(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        // Saved in UTC (Phnom Penh is UTC+7)
        $this->assertSame('2026-12-20T02:00:00+00:00', $banner['starts_at']);
        $this->assertSame('2026-12-31T16:30:00+00:00', $banner['ends_at']);
        $this->assertSame('scheduled', $banner['state']);
        $this->assertTrue($banner['is_active']);

        $saved = PromotionalBanner::findOrFail($banner['id']);
        $this->assertStringStartsWith("banners/{$saved->id}/", $saved->image_path);
        Storage::disk('public')->assertExists($saved->image_path);
        $this->assertStringEndsWith('/storage/'.$saved->image_path, $banner['image_url']);

        $log = $this->lastAudit('banner.created');
        $this->assertSame($saved->id, $log->subject_id);
        $this->assertSame('/product-page?category=phones', $log->metadata['link_url']);
    }

    public function test_a_banner_can_be_created_and_edited_without_a_title(): void
    {
        $this->signInManager();

        // Created with only a picture: no title
        $banner = $this->post('/api/v1/admin/banners', [
            'image' => $this->picture(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertNull($banner['title']);
        $this->assertSame("Created the banner #{$banner['id']}.", $this->lastAudit('banner.created')->description);

        // A title added, then removed again with spaces only: saved as "no title" (null), never "   "
        $this->patchJson("/api/v1/admin/banners/{$banner['id']}", ['title' => 'Rainy season sale'])->assertOk();
        $this->patchJson("/api/v1/admin/banners/{$banner['id']}", ['title' => '   '])
            ->assertOk()
            ->assertJsonPath('data.title', null);
        $this->assertNull(PromotionalBanner::findOrFail($banner['id'])->title);
        $this->assertSame("Updated the banner #{$banner['id']}.", $this->lastAudit('banner.updated')->description);

        // The home page sends it with an empty title
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('data.banners.0.title', null);
    }

    public function test_an_optional_title_still_has_at_most_120_characters(): void
    {
        $this->signInManager();

        $this->post('/api/v1/admin/banners', [
            'title' => str_repeat('a', 121),
            'image' => $this->picture(),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_only_staff_with_promotions_manage_can_use_the_banner_admin(): void
    {
        $this->getJson('/api/v1/admin/banners')->assertUnauthorized();

        foreach ([$this->makeCustomer(), $this->makeStaff('product_manager'), $this->makeStaff('order_staff')] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/admin/banners')->assertForbidden();
            $this->post('/api/v1/admin/banners', ['title' => 'X', 'image' => $this->picture()], ['Accept' => 'application/json'])
                ->assertForbidden();
        }

        Sanctum::actingAs($this->makeStaff('super_admin'));
        $this->getJson('/api/v1/admin/banners')->assertOk()->assertJsonPath('meta.max_active', 5);
    }

    public function test_the_link_must_be_a_page_of_the_shop(): void
    {
        $this->signInManager();
        $banner = $this->makeBanner();

        $refused = ['https://evil.com', 'http://evil.com/x', '//evil.com', '/\\evil.com', 'javascript:alert(1)',
            'product-page', '/product page', "/product\n-page", "/product-page\t/x", '/ok'.chr(0).'x', "/caf\u{e9}"];
        foreach ($refused as $link) {
            $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['link_url' => $link])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('link_url');
        }

        foreach (['/', '/product-page?category=phones&sort=newest', '/product/silver-chain-necklace'] as $link) {
            $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['link_url' => $link])->assertOk();
            $this->assertSame($link, $banner->refresh()->link_url);
        }

        // Spaces and new lines around the link are trimmed by the server before the check
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['link_url' => " /product-page\n"])->assertOk();
        $this->assertSame('/product-page', $banner->refresh()->link_url);
    }

    public function test_the_picture_must_be_one_wide_jpg_png_or_webp_of_at_most_4_mb(): void
    {
        $this->signInManager();
        $post = fn (array $fields) => $this->post('/api/v1/admin/banners', ['title' => 'Sale'] + $fields, ['Accept' => 'application/json']);

        $post([])->assertUnprocessable()->assertJsonValidationErrors('image');
        $post(['image' => $this->picture(1199)])->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'The picture must be at least 1200 pixels wide.');
        $post(['image' => UploadedFile::fake()->image('banner.gif', 1600, 600)])->assertUnprocessable()->assertJsonValidationErrors('image');
        $post(['image' => UploadedFile::fake()->create('banner.pdf', 100, 'application/pdf')])->assertUnprocessable()->assertJsonValidationErrors('image');
        $post(['image' => $this->picture()->size(4097)])->assertUnprocessable()->assertJsonValidationErrors('image');

        $post(['image' => $this->picture(1200, 'banner.png')])->assertCreated();
        $post(['image' => $this->picture(1600, 'banner.webp')])->assertCreated();
        $this->assertSame(2, PromotionalBanner::count());

        // The picture is changed with its own call, not with PATCH
        $banner = PromotionalBanner::first();
        $this->patch("/api/v1/admin/banners/{$banner->id}", ['image' => $this->picture()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    public function test_at_most_5_banners_are_active_and_ended_ones_do_not_count(): void
    {
        $this->signInManager();
        foreach (range(1, 5) as $n) {
            $this->makeBanner();
        }
        $off = $this->makeBanner(['is_active' => false]);
        $ended = $this->makeBanner(['is_active' => true, 'ends_at' => now()->subHour()]);

        // A 6th active one is refused, both when creating and when switching on
        $this->post('/api/v1/admin/banners', ['title' => 'Sixth', 'image' => $this->picture()], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.is_active.0', 'There are already 5 active banners. Switch one off (or wait until one ends) before switching this one on.');
        $this->patchJson("/api/v1/admin/banners/{$off->id}", ['is_active' => true])->assertUnprocessable();
        // Giving the ended one a new end date would make it active again: refused too
        $this->patchJson("/api/v1/admin/banners/{$ended->id}", ['ends_at' => '2027-01-31T10:00'])->assertUnprocessable();
        Storage::disk('public')->assertDirectoryEmpty('/');

        // Created switched off is fine; editing an active one is fine
        $this->post('/api/v1/admin/banners', ['title' => 'Later', 'is_active' => '0', 'image' => $this->picture()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.is_active', false);
        $first = PromotionalBanner::orderBy('id')->first();
        $this->patchJson("/api/v1/admin/banners/{$first->id}", ['title' => 'Renamed'])->assertOk();

        // Switch one off: now the other one may be switched on
        $this->patchJson("/api/v1/admin/banners/{$first->id}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/v1/admin/banners/{$off->id}", ['is_active' => true])->assertOk();
        $this->getJson('/api/v1/admin/banners')->assertJsonPath('meta.active_count', 5);
    }

    public function test_the_dates_and_the_button_are_checked_with_the_saved_values(): void
    {
        $this->signInManager();
        $banner = $this->makeBanner(['starts_at' => '2026-12-20 02:00:00']); // 09:00 in Phnom Penh

        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['ends_at' => '2026-12-20T09:00'])
            ->assertUnprocessable()->assertJsonPath('errors.ends_at.0', 'The end must be after the start.');
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['ends_at' => '2026-12-20 10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at'); // not the form's format
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['ends_at' => '2026-12-20T09:01'])->assertOk();

        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['button_text' => 'Shop now'])
            ->assertUnprocessable()->assertJsonPath('errors.link_url.0', 'A banner with a button needs a link.');

        // Clearing both dates: shown at once, with no end
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['starts_at' => null, 'ends_at' => null])
            ->assertOk()->assertJsonPath('data.state', 'live');

        $this->assertSame(['starts_at', 'ends_at'], $this->lastAudit('banner.updated')->metadata['changed']);
    }

    public function test_the_home_page_gets_only_the_banners_showing_now_in_order(): void
    {
        $second = $this->makeBanner(['title' => 'Second', 'sort_order' => 2, 'ends_at' => now()->addDay()]);
        $first = $this->makeBanner(['title' => 'First', 'sort_order' => 1, 'starts_at' => now()->subDay(), 'subtitle' => 'Hi', 'link_url' => '/product-page']);
        $this->makeBanner(['title' => 'Off', 'sort_order' => 0, 'is_active' => false]);
        $this->makeBanner(['title' => 'Scheduled', 'sort_order' => 0, 'starts_at' => now()->addMinute()]);
        $this->makeBanner(['title' => 'Ended', 'sort_order' => 0, 'ends_at' => now()]);

        $banners = $this->getJson('/api/v1/home')->assertOk()->json('data.banners');

        $this->assertSame(['First', 'Second'], array_column($banners, 'title'));
        $this->assertSame(['id', 'title', 'title_km', 'subtitle', 'subtitle_km', 'button_text', 'button_text_km', 'link_url', 'image_url'], array_keys($banners[0]));
        $this->assertSame('/product-page', $banners[0]['link_url']);
        $this->assertSame($first->id, $banners[0]['id']);

        // None showing: the list is empty, so the shop falls back to its 2 fixed slides
        PromotionalBanner::query()->update(['is_active' => false]);
        $this->getJson('/api/v1/home')->assertJsonPath('data.banners', []);
        $this->assertNotNull($second);
    }

    public function test_changing_the_picture_deletes_the_old_file_and_is_recorded(): void
    {
        $this->signInManager();
        $id = $this->post('/api/v1/admin/banners', ['title' => 'Sale', 'image' => $this->picture()], ['Accept' => 'application/json'])
            ->json('data.id');
        $oldPath = PromotionalBanner::findOrFail($id)->image_path;

        $this->post("/api/v1/admin/banners/{$id}/image", ['image' => $this->picture(900)], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        Storage::disk('public')->assertExists($oldPath);

        $this->post("/api/v1/admin/banners/{$id}/image", ['image' => $this->picture(2000, 'new.png')], ['Accept' => 'application/json'])
            ->assertOk();
        $newPath = PromotionalBanner::findOrFail($id)->image_path;

        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($newPath);
        $log = $this->lastAudit('banner.image_changed');
        $this->assertSame([$oldPath, $newPath], [$log->metadata['old_path'], $log->metadata['new_path']]);
    }

    public function test_reorder_needs_every_banner_once_and_delete_removes_the_picture(): void
    {
        $this->signInManager();
        $id = $this->post('/api/v1/admin/banners', ['title' => 'Sale', 'image' => $this->picture()], ['Accept' => 'application/json'])
            ->json('data.id');
        $a = $this->makeBanner();
        $b = $this->makeBanner();

        $this->putJson('/api/v1/admin/banners/order', ['ids' => [$b->id, $a->id]])->assertUnprocessable();
        $this->putJson('/api/v1/admin/banners/order', ['ids' => [$b->id, $a->id, $id, 999]])->assertUnprocessable();
        $this->putJson('/api/v1/admin/banners/order', ['ids' => [$b->id, $a->id, $a->id]])->assertUnprocessable();

        $order = $this->putJson('/api/v1/admin/banners/order', ['ids' => [$b->id, $id, $a->id]])->assertOk()->json('data.*.id');
        $this->assertSame([$b->id, $id, $a->id], $order);
        $this->assertSame([$b->id, $id, $a->id], $this->lastAudit('banner.reordered')->metadata['ids']);

        $path = PromotionalBanner::findOrFail($id)->image_path;
        $this->deleteJson("/api/v1/admin/banners/{$id}")->assertOk();
        $this->assertNull(PromotionalBanner::find($id));
        Storage::disk('public')->assertMissing($path);
        $this->assertSame($path, $this->lastAudit('banner.deleted')->metadata['image_path']);
    }
}
