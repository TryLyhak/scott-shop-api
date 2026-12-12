<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreProductImagesRequest;
use App\Http\Resources\ProductImageResource;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductImageController extends Controller
{
    // POST /api/v1/admin/products/{product}/images  (needs the products.update permission)
    public function store(StoreProductImagesRequest $request, AuditLogger $audit, Product $product): JsonResponse
    {
        // The next gallery position, and whether this product already has a main image
        $nextOrder = ($product->images()->max('sort_order') ?? -1) + 1;
        $hasMain = $product->images()->where('is_main', true)->exists();

        $created = [];

        foreach ($request->file('images') as $file) {
            // store() saves the file under a random name in storage/app/public/products/{id}
            $path = $file->store("products/{$product->id}", 'public');

            $created[] = $product->images()->create([
                'path' => $path,
                'alt_text' => $request->input('alt_text'),
                'is_main' => ! $hasMain,   // only the very first image becomes the main one
                'sort_order' => $nextOrder++,
            ]);

            $hasMain = true;
        }

        // The stored file names only (never the uploaded files themselves)
        $audit->record($request->user(), 'product_image.uploaded', 'Uploaded '.count($created)." image(s) to the product {$product->name}.", $product, [
            'image_ids' => array_map(fn (ProductImage $image) => $image->id, $created),
            'paths' => array_map(fn (ProductImage $image) => $image->path, $created),
        ]);

        return response()->json([
            'message' => count($created).' image(s) uploaded successfully',
            'data' => ProductImageResource::collection($created),
        ], 201);
    }

    // PATCH /api/v1/admin/products/{product}/images/{image}/main  (needs products.update)
    public function setMain(Request $request, AuditLogger $audit, Product $product, ProductImage $image): JsonResponse
    {
        // The image must belong to the product in the address
        if ($image->product_id !== $product->id) {
            abort(404);
        }

        // A transaction keeps both changes together: all succeed or none do
        DB::transaction(function () use ($product, $image) {
            $product->images()->update(['is_main' => false]);
            $image->update(['is_main' => true]);
        });

        $audit->record($request->user(), 'product_image.main_set', "Chose a new main image for the product {$product->name}.", $product, [
            'image_id' => $image->id,
            'path' => $image->path,
        ]);

        return response()->json([
            'message' => 'Main image updated successfully',
            'data' => ProductImageResource::collection($product->images()->get()),
        ]);
    }

    // DELETE /api/v1/admin/products/{product}/images/{image}  (needs products.update)
    public function destroy(Request $request, AuditLogger $audit, Product $product, ProductImage $image): JsonResponse
    {
        if ($image->product_id !== $product->id) {
            abort(404);
        }

        $path = $image->path;
        $wasMain = $image->is_main;

        $image->delete();

        // Delete the file only after the database row is gone
        Storage::disk('public')->delete($path);

        // If we deleted the main image, promote the first remaining one
        if ($wasMain) {
            $product->images()->first()?->update(['is_main' => true]);
        }

        $audit->record($request->user(), 'product_image.deleted', "Deleted an image of the product {$product->name}.", $product, [
            'path' => $path,
            'was_main' => $wasMain,
        ]);

        return response()->json(['message' => 'Image deleted successfully']);
    }
}
