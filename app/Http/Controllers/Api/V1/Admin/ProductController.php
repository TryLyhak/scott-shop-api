<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminProductIndexRequest;
use App\Http\Requests\Admin\StoreProductRequest;
use App\Http\Requests\Admin\UpdateProductRequest;
use App\Http\Resources\Admin\AdminProductResource;
use App\Models\Product;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    // GET /api/v1/admin/products  (needs the products.view permission)
    public function index(AdminProductIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // Unlike the public list, this includes drafts and archived products
        $query = Product::query()->with('category', 'images')->withStockSummary();

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('brand', 'like', $like);
            });
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        // Low stock: at or below the warning level (any active option, for products with options)
        if (! empty($filters['low_stock'])) {
            $query->lowStock();
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'name' => $query->orderBy('name'),
            'stock_asc' => $query->orderBy('total_stock')->orderBy('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        $products = $query->paginate($filters['per_page'] ?? 15)->withQueryString();

        return AdminProductResource::collection($products);
    }

    // GET /api/v1/admin/products/{product}  (needs the products.view permission)
    public function show(Product $product): AdminProductResource
    {
        $product = Product::withStockSummary()->with(['category', 'images'])->findOrFail($product->id);

        return new AdminProductResource($product);
    }

    // POST /api/v1/admin/products  (needs the products.create permission)
    public function store(StoreProductRequest $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validated();

        // Build the slug from the name when staff did not type one
        $data['slug'] = $this->makeUniqueSlug($data['slug'] ?? $data['name']);

        // New products start as drafts unless staff choose another status
        $data['status'] = $data['status'] ?? 'draft';

        $product = Product::create($data);
        $product->refresh(); // to get the category and images relationships loaded

        // The starting stock is the first row of the stock history (products with options
        // keep their stock on the options, which write their own first row)
        if (! $product->has_variants) {
            app(StockService::class)->recordStart($product, null, $request->user());
        }

        $audit->record(
            $request->user(),
            'product.created',
            "Created the product {$product->name} ({$product->status}).",
            $product,
            ['name' => $product->name, 'sku' => $product->sku, 'status' => $product->status, 'price' => (float) $product->price],
        );

        return response()->json([
            'message' => 'Product created successfully',
            'data' => new AdminProductResource($product->load(['category', 'images'])),
        ], 201);
    }

    // PATCH /api/v1/admin/products/{product}  (needs the products.update permission)
    public function update(UpdateProductRequest $request, AuditLogger $audit, Product $product): JsonResponse
    {
        // validated() holds only the fields that were sent and passed the rules
        $product->fill($request->validated());
        $changed = $product->getDirty();
        $before = array_intersect_key($product->getOriginal(), $changed);
        $product->save();

        $this->auditUpdate($audit, $request->user(), $product, $before, $changed);

        return response()->json([
            'message' => 'Product updated successfully',
            'data' => new AdminProductResource($product->load(['category', 'images'])),
        ]);
    }

    // DELETE /api/v1/admin/products/{product}  (needs products.delete)
    public function destroy(Request $request, AuditLogger $audit, Product $product): JsonResponse
    {
        // Remember these first, because the product will be gone afterwards
        $imagePaths = $product->images()->pluck('path');
        $productId = $product->id;
        $name = $product->name;
        $sku = $product->sku;

        try {
            $product->delete();
        } catch (QueryException $e) {
            // 23000 = a foreign key blocks the delete (for example, the product is in an order)
            if ($e->getCode() === '23000') {
                return response()->json([
                    'message' => 'This product cannot be deleted because it is used in other records. Archive it instead.',
                ], 409);
            }

            throw $e;
        }

        // Delete the files only after the database delete succeeded
        foreach ($imagePaths as $path) {
            Storage::disk('public')->delete($path);
        }

        // Only a delete that really happened is recorded
        $audit->record(
            $request->user(),
            'product.deleted',
            "Deleted the product {$name}".($sku ? " (SKU {$sku})" : ''),
            null,
            ['product_id' => $productId, 'name' => $name, 'sku' => $sku],
        );

        return response()->json(['message' => 'Product deleted successfully']);
    }

    // Fields whose old and new values are kept in the audit trail. Long texts (descriptions)
    // are only named, never copied, so the trail stays small and holds no full request.
    private const AUDITED_VALUES = [
        'name', 'sku', 'price', 'sale_price', 'stock_quantity', 'low_stock_threshold',
        'category_id', 'is_featured', 'has_variants', 'status', 'brand',
    ];

    /**
     * A status change is its own entry (published / archived / back to draft);
     * any other change is one "updated" entry listing the fields.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $changed
     */
    private function auditUpdate(AuditLogger $audit, ?User $staff, Product $product, array $before, array $changed): void
    {
        if (array_key_exists('status', $changed)) {
            $action = match ($product->status) {
                'active' => 'product.published',
                'archived' => 'product.archived',
                default => 'product.unpublished',
            };
            $audit->record($staff, $action, "Changed the product {$product->name} from {$before['status']} to {$product->status}.", $product, [
                'from' => $before['status'],
                'to' => $product->status,
            ]);
            unset($changed['status']);
        }

        if ($changed === []) {
            return;
        }

        $values = [];
        foreach (array_intersect_key($changed, array_flip(self::AUDITED_VALUES)) as $field => $new) {
            $values[$field] = ['from' => $before[$field] ?? null, 'to' => $new];
        }

        $audit->record($staff, 'product.updated', "Updated the product {$product->name}: ".implode(', ', array_keys($changed)).'.', $product, [
            'fields' => array_keys($changed),
            'changes' => $values,
        ]);
    }

    // "Silver Chain" becomes "silver-chain". If it exists, we try silver-chain-2, -3, ...
    private function makeUniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'product';
        $slug = $base;
        $counter = 2;

        while (Product::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
