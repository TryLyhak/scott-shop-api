<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveCategoryRequest;
use App\Http\Resources\Admin\AdminCategoryResource;
use App\Models\Category;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    // GET /api/v1/admin/categories  (needs categories.view).
    // Every category, including switched-off ones: top-level first, each with its sub-categories.
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->whereNull('parent_id')
            ->withCount('products')
            ->with(['children' => fn($query) => $query->withCount('products')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return AdminCategoryResource::collection($categories);
    }

    // POST /api/v1/admin/categories  (needs categories.create)
    public function store(SaveCategoryRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Build the slug from the name when none was typed
        $data['slug'] = $this->makeUniqueSlug($data['slug'] ?? $data['name']);

        // A new category goes to the end of its group, unless a position was given
        $data['sort_order'] ??= $this->nextSortOrder($data['parent_id'] ?? null);

        $category = Category::create($data);

        $category->refresh(); // to get the products_count attribute

        return response()->json([
            'message' => 'Category created successfully',
            'data'    => new AdminCategoryResource($category->loadCount('products')),
        ], 201);
    }

    // PATCH /api/v1/admin/categories/{category}  (needs categories.update)
    public function update(SaveCategoryRequest $request, Category $category): JsonResponse
    {
        // Only the fields that were sent are changed
        $category->update($request->validated());

        return response()->json([
            'message' => 'Category updated successfully',
            'data'    => new AdminCategoryResource($category->loadCount('products')),
        ]);
    }

    // DELETE /api/v1/admin/categories/{category}  (needs categories.delete)
    public function destroy(Category $category): JsonResponse
    {
        if ($category->children()->exists()) {
            return response()->json([
                'message' => 'This category has sub-categories. Move or delete them first.',
            ], 409);
        }

        $productCount = $category->products()->count();

        if ($productCount > 0) {
            return response()->json([
                'message' => "This category has {$productCount} product(s). Move them to another category first, or switch the category off instead.",
            ], 409);
        }

        try {
            $category->delete();
        } catch (QueryException $e) {
            // The database refused too (for example, a product was added a moment ago)
            if ($e->getCode() === '23000') {
                return response()->json([
                    'message' => 'This category is still in use, so it cannot be deleted. Switch it off instead.',
                ], 409);
            }

            throw $e;
        }

        return response()->json(['message' => 'Category deleted successfully']);
    }

    // The next position in a group of categories (the end of the list)
    private function nextSortOrder(?int $parentId): int
    {
        return ((int) Category::where('parent_id', $parentId)->max('sort_order')) + (Category::where('parent_id', $parentId)->exists() ? 1 : 0);
    }

    // "Men's Clothing" becomes "mens-clothing". If it exists, we try mens-clothing-2, -3, ...
    private function makeUniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'category';
        $slug = $base;
        $counter = 2;

        while (Category::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $counter;
            $counter++;
        }

        return $slug;
    }
}
