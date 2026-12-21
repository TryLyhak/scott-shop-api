<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FlashSaleResource;
use App\Models\FlashSale;
use App\Services\FlashSaleService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FlashSaleController extends Controller
{
    // GET /api/v1/flash-sales/active  (public): the sales running right now, ending soonest first
    public function active(): AnonymousResourceCollection
    {
        $sales = FlashSale::query()
            ->live()
            ->with([
                'items.product.category.parent',
                'items.product.images',
                'items.product.variants.values.attribute',
                'items.product.'.FlashSaleService::RELATION,
            ])
            ->orderBy('ends_at')
            ->orderBy('id')
            ->get();

        // server_time lets the browser correct its countdown when the phone's clock is wrong
        return FlashSaleResource::collection($sales)->additional([
            'meta' => ['server_time' => now()->toIso8601String()],
        ]);
    }
}
