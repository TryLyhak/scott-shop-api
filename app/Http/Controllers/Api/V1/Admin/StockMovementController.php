<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdjustStockRequest;
use App\Http\Requests\Admin\StockMovementIndexRequest;
use App\Http\Resources\Admin\StockMovementResource;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class StockMovementController extends Controller
{
    /** GET /api/v1/admin/stock-movements (needs inventory.view). The newest changes first. */
    public function index(StockMovementIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $query = StockMovement::query()->with([
            'product:id,name,name_km,sku',
            'order:id,order_number',
            'user:id,name',
        ]);

        if (! empty($filters['search'])) {
            $like = '%'.addcslashes($filters['search'], '%_\\').'%'; // % and _ are plain text
            $query->where(function ($q) use ($like) {
                $q->whereHas('product', fn ($product) => $product->where('name', 'like', $like)->orWhere('sku', 'like', $like))
                    ->orWhereHas('variant', fn ($variant) => $variant->where('sku', 'like', $like));
            });
        }

        foreach (['product_id', 'variant_id', 'reason', 'user_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        if (! empty($filters['order'])) {
            $query->whereHas('order', fn ($order) => $order->where('order_number', trim($filters['order'])));
        }

        // The days are Phnom Penh days: turned into UTC times, like the database stores them
        $timezone = config('shop.timezone');
        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'], $timezone)->startOfDay()->utc());
        }
        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<', Carbon::parse($filters['date_to'], $timezone)->addDay()->startOfDay()->utc());
        }

        $movements = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return StockMovementResource::collection($movements);
    }

    /** POST /api/v1/admin/products/{product}/stock-adjustments (needs inventory.adjust) */
    public function adjust(AdjustStockRequest $request, StockService $stock, Product $product): JsonResponse
    {
        $data = $request->validated();

        $movement = $stock->adjust(
            $request->user(),
            $product,
            $data['variant_id'] ?? null,
            (int) $data['change'],
            (int) $data['expected_quantity'],
            trim($data['reason']),
        );

        return response()->json([
            'message' => __('shop.stock.adjusted'),
            'data' => new StockMovementResource($movement->load(['product:id,name,name_km,sku', 'user:id,name'])),
        ], 201);
    }
}
