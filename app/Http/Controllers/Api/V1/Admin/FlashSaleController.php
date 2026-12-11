<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveFlashSaleRequest;
use App\Http\Resources\AdminFlashSaleResource;
use App\Models\FlashSale;
use App\Services\AuditLogger;
use App\Services\FlashSaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FlashSaleController extends Controller
{
    public function __construct(private FlashSaleService $flashSales) {}

    // GET /admin/flash-sales?search=...&status=live
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:live,scheduled,ended,inactive'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = FlashSale::query()->withCount(['items', 'orderItems']);

        if ($search = $request->query('search')) {
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where('name', 'like', $like);
        }

        // The same four states as the "status" field, turned into database conditions
        $now = now();
        match ($request->query('status')) {
            'live' => $query->live(),
            'scheduled' => $query->where('is_active', true)->where('starts_at', '>', $now),
            'ended' => $query->where('is_active', true)->where('ends_at', '<=', $now),
            'inactive' => $query->where('is_active', false),
            default => null,
        };

        return AdminFlashSaleResource::collection(
            $query->orderByDesc('starts_at')->orderByDesc('id')
                ->paginate($request->integer('per_page', 15))
                ->withQueryString()
        );
    }

    // GET /admin/flash-sales/{flashSale}: one sale with its products
    public function show(FlashSale $flashSale): AdminFlashSaleResource
    {
        return new AdminFlashSaleResource($flashSale->load('items.product'));
    }

    // POST /admin/flash-sales
    public function store(SaveFlashSaleRequest $request): JsonResponse
    {
        $sale = $this->flashSales->save(null, $request->validated());

        app(AuditLogger::class)->record(
            $request->user(),
            'flash_sale.created',
            "Created flash sale {$sale->name}.",
            $sale,
            [
                'starts_at' => $sale->starts_at->toIso8601String(),
                'ends_at' => $sale->ends_at->toIso8601String(),
                'product_ids' => $sale->items()->pluck('product_id')->all(),
            ],
        );

        return (new AdminFlashSaleResource($sale->load('items.product')))
            ->response()
            ->setStatusCode(201);
    }

    // PATCH /admin/flash-sales/{flashSale}: any fields, e.g. only {"is_active": false} to switch it off
    public function update(SaveFlashSaleRequest $request, FlashSale $flashSale): AdminFlashSaleResource
    {
        $sale = $this->flashSales->save($flashSale, $request->validated());

        $changed = array_keys($sale->getChanges());
        if ($request->has('products')) {
            $changed[] = 'products';
        }

        app(AuditLogger::class)->record(
            $request->user(),
            'flash_sale.updated',
            "Updated flash sale {$sale->name}.",
            $sale,
            ['changed' => array_values(array_diff($changed, ['updated_at']))],
        );

        return new AdminFlashSaleResource($sale->load('items.product'));
    }

    // DELETE /admin/flash-sales/{flashSale}: only a sale that no order has used
    public function destroy(Request $request, FlashSale $flashSale): JsonResponse
    {
        if ($flashSale->orderItems()->exists()) {
            return response()->json([
                'message' => 'Orders were placed at this flash sale\'s prices, so it cannot be deleted. Deactivate it instead.',
            ], 409);
        }

        app(AuditLogger::class)->record(
            $request->user(),
            'flash_sale.deleted',
            "Deleted flash sale {$flashSale->name}.",
            $flashSale,
        );

        $flashSale->delete();

        return response()->json(['message' => 'The flash sale was deleted.']);
    }
}
