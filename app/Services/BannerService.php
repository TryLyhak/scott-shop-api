<?php

namespace App\Services;

use App\Models\PromotionalBanner;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The rules of the home page banners:
 * - at most 5 switched on at the same time (ended ones do not count)
 * - the dates are typed in Phnom Penh time and saved in UTC
 * - one picture per banner, on the "public" disk under banners/{id}/
 */
class BannerService
{
    /** "2026-12-20T09:00" in Phnom Penh time -> the same moment in UTC (null stays null). */
    public static function toUtc(?string $localTime): ?CarbonImmutable
    {
        if ($localTime === null || $localTime === '') {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d\TH:i', $localTime, config('shop.timezone'))
            ->setSecond(0)
            ->utc();
    }

    /**
     * Create a banner with its picture. The checks and the save happen inside one
     * transaction with a lock, so two staff clicking at once cannot make a 6th active one.
     *
     * @param  array<string, mixed>  $data  validated fields (without the image)
     */
    public function create(array $data, UploadedFile $image, ?int $userId): PromotionalBanner
    {
        $fields = $this->prepare($data);

        $banner = DB::transaction(function () use ($fields, $userId) {
            $banner = new PromotionalBanner($fields + [
                'is_active' => true,
                'created_by' => $userId,
                // A new banner goes to the end of the carousel
                'sort_order' => (PromotionalBanner::query()->max('sort_order') ?? -1) + 1,
                'image_path' => '', // set below, once the id is known
            ]);
            $this->guardActiveLimit($banner);
            $banner->save();

            return $banner;
        });

        $banner->update(['image_path' => $image->store("banners/{$banner->id}", 'public')]);

        return $banner;
    }

    /**
     * @param  array<string, mixed>  $data  validated fields
     */
    public function update(PromotionalBanner $banner, array $data): PromotionalBanner
    {
        DB::transaction(function () use ($banner, $data) {
            $banner->fill($this->prepare($data));
            $this->guardActiveLimit($banner);
            $banner->save();
        });

        return $banner;
    }

    /** A new picture; the old file is removed only after the new one is saved. */
    public function replaceImage(PromotionalBanner $banner, UploadedFile $image): string
    {
        $oldPath = $banner->image_path;
        $banner->update(['image_path' => $image->store("banners/{$banner->id}", 'public')]);

        if ($oldPath !== '' && $oldPath !== $banner->image_path) {
            Storage::disk('public')->delete($oldPath);
        }

        return $oldPath;
    }

    public function delete(PromotionalBanner $banner): void
    {
        $banner->delete();
        Storage::disk('public')->deleteDirectory("banners/{$banner->id}");
    }

    /**
     * Save the carousel order: the ids in the order staff dragged them.
     *
     * @param  list<int>  $ids
     */
    public function reorder(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                PromotionalBanner::query()->whereKey($id)->update(['sort_order' => $position]);
            }
        });
    }

    /**
     * Turn the form values into what the table stores (dates in UTC, empty text -> null).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepare(array $data): array
    {
        foreach (['starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::toUtc($data[$field]);
            }
        }
        foreach (['title', 'title_km', 'subtitle', 'subtitle_km', 'button_text', 'button_text_km', 'link_url'] as $field) {
            if (array_key_exists($field, $data) && trim((string) $data[$field]) === '') {
                $data[$field] = null;
            }
        }
        unset($data['image']);

        return $data;
    }

    /**
     * Refuse the change when it would make more than 5 banners active (not ended) at once.
     * Only checked when this banner itself counts as active after the change.
     */
    private function guardActiveLimit(PromotionalBanner $banner): void
    {
        $countsAsActive = $banner->is_active && ($banner->ends_at === null || $banner->ends_at->isFuture());
        if (! $countsAsActive) {
            return;
        }

        $others = PromotionalBanner::query()
            ->countsAsActive()
            ->when($banner->exists, fn ($query) => $query->whereKeyNot($banner->id))
            ->lockForUpdate()
            ->count();

        if ($others >= PromotionalBanner::MAX_ACTIVE) {
            throw ValidationException::withMessages([
                'is_active' => __('shop.banner.too_many_active', ['max' => PromotionalBanner::MAX_ACTIVE]),
            ]);
        }
    }
}
