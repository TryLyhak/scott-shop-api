<?php

namespace App\Services;

use App\Http\Resources\ProductResource;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartService
{
    public function __construct(private FlashSaleService $flashSales) {}

    // The most of one product (or one variant) a customer can have in the cart
    public const MAX_PER_ITEM = 20;

    // Adds a product to the customer's cart. Returns the cart item and whether it is new.
    // Products with variants need a $variantId: the variant decides the price and the stock.
    public function addItem(User $user, Product $product, int $quantity, ?int $variantId = null): array
    {
        // The cart is made BEFORE the transaction, so the lock can be its first query
        $cartId = $user->cart()->firstOrCreate()->id;

        return DB::transaction(function () use ($cartId, $product, $quantity, $variantId) {
            $cart = $this->lockCart($cartId);

            $variant = $this->resolveVariant($product, $variantId);

            $existing = $cart->items()
                ->where('product_id', $product->id)
                ->where('variant_id', $variant?->id)
                ->first();

            $currentQuantity = $existing?->quantity ?? 0;
            $newTotal = $currentQuantity + $quantity;

            $this->ensureCanBuy($product, $variant, $currentQuantity, $newTotal);

            if ($existing) {
                $existing->update(['quantity' => $newTotal]);

                return [$existing, false];
            }

            $item = $cart->items()->create([
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'quantity' => $newTotal,
            ]);

            return [$item, true];
        });
    }

    // Sets the quantity of one cart line (it replaces the old quantity)
    public function updateItem(User $user, int $itemId, int $quantity): CartItem
    {
        return DB::transaction(function () use ($user, $itemId, $quantity) {
            $item = $this->findItem($user, $itemId);

            $this->ensureCanBuy($item->product, $item->variant, $item->quantity, $quantity, adding: false);

            $item->update(['quantity' => $quantity]);

            return $item;
        });
    }

    // Removes one line from the cart
    public function removeItem(User $user, int $itemId): void
    {
        $this->findItem($user, $itemId)->delete();
    }

    // Removes every line, but keeps the (empty) cart itself
    public function clear(User $user): void
    {
        $user->cart?->items()->delete();
    }

    // Merges a visitor's browser cart into the customer's account cart.
    // Never throws for stock problems: it adjusts or skips lines and reports them.
    public function mergeItems(User $user, array $incoming): array
    {
        // Combine lines that name the same product and variant
        $wanted = [];
        foreach ($incoming as $line) {
            $productId = (int) $line['product_id'];
            $variantId = isset($line['variant_id']) ? (int) $line['variant_id'] : null;
            $key = $productId.'-'.($variantId ?? 0);

            $wanted[$key] ??= ['product_id' => $productId, 'variant_id' => $variantId, 'quantity' => 0];
            $wanted[$key]['quantity'] += (int) $line['quantity'];
        }

        $products = Product::with('category.parent')->whereIn('id', array_unique(array_column($wanted, 'product_id')))->get()->keyBy('id');
        $variants = ProductVariant::whereIn('id', array_filter(array_column($wanted, 'variant_id')))->get()->keyBy('id');

        // The cart is made BEFORE the transaction, so the lock can be its first query
        $cartId = $user->cart()->firstOrCreate()->id;

        return DB::transaction(function () use ($cartId, $wanted, $products, $variants) {
            $cart = $this->lockCart($cartId);

            // The existing lines, found by product + variant
            $existing = $cart->items()->get()->keyBy(
                fn (CartItem $item) => $item->product_id.'-'.($item->variant_id ?? 0)
            );

            $merged = 0;   // lines that were added or changed
            $adjusted = [];  // lines where the quantity had to be reduced
            $skipped = [];  // lines that could not be merged, with the reason

            foreach ($wanted as $key => $line) {
                $productId = $line['product_id'];
                $variantId = $line['variant_id'];
                $quantity = $line['quantity'];
                $product = $products->get($productId);

                if (! $product) {
                    $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'not_found']);

                    continue;
                }

                if (! $product->isVisibleInShop()) {
                    $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'unavailable']);

                    continue;
                }

                // Find the variant that this line points to
                $variant = null;
                if ($product->has_variants) {
                    if ($variantId === null) {
                        $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'variant_required']);

                        continue;
                    }

                    $variant = $variants->get($variantId);
                    if (! $variant || $variant->product_id !== $product->id) {
                        $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'not_found']);

                        continue;
                    }

                    if (! $variant->is_active) {
                        $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'unavailable']);

                        continue;
                    }
                } elseif ($variantId !== null) {
                    // The product has no variants, so this variant id cannot be right
                    $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'not_found']);

                    continue;
                }

                $stock = $variant ? $variant->stock_quantity : $product->stock_quantity;

                if ($stock <= 0) {
                    $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'out_of_stock']);

                    continue;
                }

                $current = $existing->get($key)?->quantity ?? 0;
                $limit = min($stock, self::MAX_PER_ITEM);
                $newTotal = min($current + $quantity, $limit);

                // Already at the limit: nothing to add
                if ($newTotal <= $current) {
                    $skipped[] = $this->lineInfo($productId, $variantId, ['reason' => 'at_limit']);

                    continue;
                }

                if ($existing->has($key)) {
                    $existing->get($key)->update(['quantity' => $newTotal]);
                } else {
                    $cart->items()->create([
                        'product_id' => $productId,
                        'variant_id' => $variant?->id,
                        'quantity' => $newTotal,
                    ]);
                }

                $merged++;

                // The customer asked for more than we could add
                if ($newTotal < $current + $quantity) {
                    $adjusted[] = $this->lineInfo($productId, $variantId, [
                        'requested' => $quantity,
                        'added' => $newTotal - $current,
                    ]);
                }
            }

            return ['merged' => $merged, 'adjusted' => $adjusted, 'skipped' => $skipped];
        });
    }

    /**
     * Locks the cart row. It MUST be the first query inside the transaction: a double-click
     * then waits here until the first click is saved, and every read after the lock sees
     * the cart lines as they are now (MySQL keeps showing the data of a transaction's first
     * normal read, so a read before the lock could miss the line the first click just added).
     */
    private function lockCart(int $cartId): Cart
    {
        return Cart::whereKey($cartId)->lockForUpdate()->firstOrFail();
    }

    // Turns a cart into the data the API returns, with prices and totals worked out here
    public function summarize(?Cart $cart): array
    {
        // A customer without a cart simply has no items
        $items = $cart
            ? $cart->items()
                // Everything each line needs, loaded once for the whole cart (no query per line).
                // product.variants: the product card shows all options of a product with options.
                ->with(['product.images', 'product.category.parent', 'product.variants.values.attribute', 'product.'.FlashSaleService::RELATION, 'variant.values.attribute'])
                ->orderBy('id')
                ->get()
            : collect();

        $subtotalCents = 0;   // money is added up in whole cents to avoid rounding errors
        $itemsCount = 0;
        $hasIssues = false;
        $lines = [];

        foreach ($items as $item) {
            $product = $item->product;
            $variant = $item->variant;

            // The variant reads the product price without a new query
            $variant?->setRelation('product', $product);

            [$issue, $available] = $this->stockCheck($item->quantity, $product, $variant);

            // The server decides the unit price: variant or product price, sale price or flash price
            $price = $this->flashSales->priceFor($product, $variant);
            $unitCents = $price['unit_cents'];
            $lineCents = $unitCents * $item->quantity;

            // Only lines without a problem count towards the subtotal
            if ($issue === null) {
                $subtotalCents += $lineCents;
            } else {
                $hasIssues = true;
            }

            $itemsCount += $item->quantity;

            $lines[] = [
                'id' => $item->id,
                'quantity' => $item->quantity,
                'unit_price' => $unitCents / 100,
                'line_total' => $lineCents / 100,
                // {id, name, ends_at} when a flash sale gives this price, otherwise null
                'flash_sale' => FlashSaleService::summary($price['flash_sale']),
                'issue' => $issue,
                'available_quantity' => $available,
                'product' => (new ProductResource($product))->resolve(),
                'variant' => $variant ? $this->variantData($variant) : null,
            ];
        }

        return [
            'items' => $lines,
            'items_count' => $itemsCount,
            'subtotal' => $subtotalCents / 100,
            'has_issues' => $hasIssues,
        ];
    }

    // ---- Private helpers ----

    // The variant a customer chose. Throws a 422 when the choice does not fit the product.
    private function resolveVariant(Product $product, ?int $variantId): ?ProductVariant
    {
        if (! $product->has_variants) {
            if ($variantId !== null) {
                throw ValidationException::withMessages([
                    'variant_id' => __('shop.cart.no_options'),
                ]);
            }

            return null;
        }

        if ($variantId === null) {
            throw ValidationException::withMessages([
                'variant_id' => __('shop.cart.choose_options'),
            ]);
        }

        // Only a variant of THIS product counts
        $variant = $product->variants()->whereKey($variantId)->first();

        if (! $variant) {
            throw ValidationException::withMessages([
                'variant_id' => __('shop.cart.option_missing'),
            ]);
        }

        $variant->setRelation('product', $product);

        return $variant;
    }

    // Finds an item only inside this customer's own cart. Anything else gives a 404.
    private function findItem(User $user, int $itemId): CartItem
    {
        return CartItem::query()
            ->with(['product', 'variant'])
            ->whereHas('cart', fn ($query) => $query->where('user_id', $user->id))
            ->findOrFail($itemId);
    }

    // Throws a 422 error with a clear message when the product (or variant) cannot be bought
    private function ensureCanBuy(
        Product $product,
        ?ProductVariant $variant,
        int $currentQuantity,
        int $newTotal,
        bool $adding = true,
    ): void {
        // The shop rule: the product AND its category (and parent category) must be switched on
        if (! $product->isVisibleInShop()) {
            throw ValidationException::withMessages([
                'product_id' => __('shop.cart.unavailable'),
            ]);
        }

        if ($product->has_variants && ! $variant) {
            throw ValidationException::withMessages([
                'variant_id' => __('shop.cart.choose_options'),
            ]);
        }

        if ($variant && ! $variant->is_active) {
            throw ValidationException::withMessages([
                'variant_id' => __('shop.cart.option_unavailable'),
            ]);
        }

        // Variant products are limited by the variant's stock, never the product's
        $stock = $variant ? $variant->stock_quantity : $product->stock_quantity;

        if ($stock <= 0) {
            throw ValidationException::withMessages([
                'product_id' => __('shop.cart.out_of_stock'),
            ]);
        }

        if ($newTotal > $stock) {
            $message = $adding && $currentQuantity > 0
                ? __('shop.cart.only_in_stock_have', ['stock' => $stock, 'current' => $currentQuantity])
                : __('shop.cart.only_in_stock', ['stock' => $stock]);

            throw ValidationException::withMessages(['quantity' => $message]);
        }

        if ($newTotal > self::MAX_PER_ITEM) {
            throw ValidationException::withMessages([
                'quantity' => __('shop.cart.max_per_item', ['max' => self::MAX_PER_ITEM]),
            ]);
        }
    }

    // Returns [problem, how many can be bought]. A problem of null means all is fine.
    private function stockCheck(int $quantity, Product $product, ?ProductVariant $variant): array
    {
        // Hidden from the shop (archived, or its category switched off): the line stays in the
        // cart with this problem, so the customer sees it and can remove it
        if (! $product->isVisibleInShop()) {
            return ['unavailable', 0];
        }

        // A product that got variants after it was added has no valid line any more
        if ($product->has_variants && ! $variant) {
            return ['unavailable', 0];
        }

        if ($variant && ! $variant->is_active) {
            return ['unavailable', 0];
        }

        $stock = $variant ? $variant->stock_quantity : $product->stock_quantity;

        if ($stock <= 0) {
            return ['out_of_stock', 0];
        }

        if ($quantity > $stock) {
            return ['insufficient_stock', $stock];
        }

        return [null, $stock];
    }

    // The variant details a cart line shows: the SKU and the chosen options
    private function variantData(ProductVariant $variant): array
    {
        return [
            'id' => $variant->id,
            'sku' => $variant->sku,
            'options' => $variant->values->map(fn ($value) => [
                'attribute_id' => $value->attribute_id,
                'attribute' => $value->attribute->name,
                'attribute_km' => $value->attribute->name_km,
                'value_id' => $value->id,
                'value' => $value->value,
                'value_km' => $value->value_km,
            ])->values()->all(),
        ];
    }

    // A report line for the merge answer. variant_id is only added when there is one.
    private function lineInfo(int $productId, ?int $variantId, array $extra): array
    {
        $line = ['product_id' => $productId];

        if ($variantId !== null) {
            $line['variant_id'] = $variantId;
        }

        return $line + $extra;
    }
}
