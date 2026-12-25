<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BannerImageRequest;
use App\Http\Requests\Admin\ReorderBannersRequest;
use App\Http\Requests\Admin\SaveBannerRequest;
use App\Http\Resources\AdminBannerResource;
use App\Models\PromotionalBanner;
use App\Services\AuditLogger;
use App\Services\BannerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The home page banners (needs promotions.manage: the Store Manager and the Super Admin).
 * Every change is written to the audit log.
 */
class BannerController extends Controller
{
    public function __construct(private BannerService $banners, private AuditLogger $audit) {}

    // GET /admin/banners: all of them, in carousel order
    public function index(): AnonymousResourceCollection
    {
        $banners = PromotionalBanner::query()->orderBy('sort_order')->orderBy('id')->get();

        return AdminBannerResource::collection($banners)->additional([
            'meta' => [
                'max_active' => PromotionalBanner::MAX_ACTIVE,
                'active_count' => PromotionalBanner::query()->countsAsActive()->count(),
            ],
        ]);
    }

    // POST /admin/banners: the fields and the picture together (a form with a file)
    public function store(SaveBannerRequest $request): JsonResponse
    {
        $banner = $this->banners->create($request->safe()->except('image'), $request->file('image'), $request->user()->id);

        $this->audit->record($request->user(), 'banner.created', "Created the banner {$banner->displayName()}.", $banner, [
            'is_active' => $banner->is_active,
            'link_url' => $banner->link_url,
            'image_path' => $banner->image_path,
        ]);

        return (new AdminBannerResource($banner->refresh()))->response()->setStatusCode(201);
    }

    // PATCH /admin/banners/{banner}: any fields, e.g. only {"is_active": false}
    public function update(SaveBannerRequest $request, PromotionalBanner $banner): AdminBannerResource
    {
        $this->banners->update($banner, $request->validated());

        $changed = array_values(array_diff(array_keys($banner->getChanges()), ['updated_at']));
        if ($changed !== []) {
            $this->audit->record($request->user(), 'banner.updated', "Updated the banner {$banner->displayName()}.", $banner, [
                'changed' => $changed,
            ]);
        }

        return new AdminBannerResource($banner);
    }

    // POST /admin/banners/{banner}/image: a new picture (the old file is deleted)
    public function image(BannerImageRequest $request, PromotionalBanner $banner): AdminBannerResource
    {
        $oldPath = $this->banners->replaceImage($banner, $request->file('image'));

        $this->audit->record($request->user(), 'banner.image_changed', "Changed the picture of the banner {$banner->displayName()}.", $banner, [
            'old_path' => $oldPath,
            'new_path' => $banner->image_path,
        ]);

        return new AdminBannerResource($banner);
    }

    // PUT /admin/banners/order: {"ids": [3, 1, 2]}
    public function reorder(ReorderBannersRequest $request): AnonymousResourceCollection
    {
        $this->banners->reorder($request->ids());

        $this->audit->record($request->user(), 'banner.reordered', 'Changed the order of the home page banners.', null, [
            'ids' => $request->ids(),
        ]);

        return $this->index();
    }

    // DELETE /admin/banners/{banner}: the banner and its picture
    public function destroy(Request $request, PromotionalBanner $banner): JsonResponse
    {
        $this->audit->record($request->user(), 'banner.deleted', "Deleted the banner {$banner->displayName()}.", $banner, [
            'image_path' => $banner->image_path,
        ]);

        $this->banners->delete($banner);

        return response()->json(['message' => 'The banner was deleted.']);
    }
}
