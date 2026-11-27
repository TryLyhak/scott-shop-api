<?php

namespace App\Services;

use App\Http\Resources\ProductResource;
use App\Models\Cart;
use App\Models\Product;
use App\Models\CartItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartService
{
    // The most of one product a customer can have in the cart
    public const MAX_PER_ITEM = 20;
    // Turns a cart into the data the API returns, with prices and totals worked out here

    // Adds a product to the customer's cart. Returns the cart item and whether it is new.
    public function addItem(User $user, Product $product, int $quantity): array
    {
        // A transaction keeps cart creation and the item change together
        return DB::transaction(function () use ($user, $product, $quantity) {
            $cart = $user->cart()->firstOrCreate();

            $existing = $cart->items()->where('product_id', $product->id)->first();
            $currentQuantity = $existing?->quantity ?? 0;
            $newTotal = $currentQuantity + $quantity;

            $this->ensureCanBuy($product, $currentQuantity, $newTotal);

            if ($existing) {
                $existing->update(['quantity' => $newTotal]);

                return [$existing, false];
            }

            $item = $cart->items()->create([
                'product_id' => $product->id,
                'quantity'   => $newTotal,
            ]);

            return [$item, true];
        });
    }
    // Sets the quantity of one cart line (it replaces the old quantity)
    public function updateItem(User $user, int $itemId, int $quantity): CartItem
    {
        return DB::transaction(function () use ($user, $itemId, $quantity) {
            $item = $this->findItem($user, $itemId);

            $this->ensureCanBuy($item->product, $item->quantity, $quantity, adding: false);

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
        // Combine lines that name the same product
        $wanted = [];
        foreach ($incoming as $line) {
            $productId = (int) $line['product_id'];
            $wanted[$productId] = ($wanted[$productId] ?? 0) + (int) $line['quantity'];
        }

        $products = Product::whereIn('id', array_keys($wanted))->get()->keyBy('id');

        return DB::transaction(function () use ($user, $wanted, $products) {
            $cart     = $user->cart()->firstOrCreate();
            $existing = $cart->items()->get()->keyBy('product_id');

            $merged   = 0;   // lines that were added or changed
            $adjusted = [];  // lines where the quantity had to be reduced
            $skipped  = [];  // lines that could not be merged, with the reason

            foreach ($wanted as $productId => $quantity) {
                $product = $products->get($productId);

                if (! $product) {
                    $skipped[] = ['product_id' => $productId, 'reason' => 'not_found'];
                    continue;
                }

                if ($product->status !== 'active') {
                    $skipped[] = ['product_id' => $productId, 'reason' => 'unavailable'];
                    continue;
                }

                if ($product->stock_quantity <= 0) {
                    $skipped[] = ['product_id' => $productId, 'reason' => 'out_of_stock'];
                    continue;
                }

                $current = $existing->get($productId)?->quantity ?? 0;
                $limit   = min($product->stock_quantity, self::MAX_PER_ITEM);
                $newTotal = min($current + $quantity, $limit);

                // Already at the limit: nothing to add
                if ($newTotal <= $current) {
                    $skipped[] = ['product_id' => $productId, 'reason' => 'at_limit'];
                    continue;
                }

                if ($existing->has($productId)) {
                    $existing->get($productId)->update(['quantity' => $newTotal]);
                } else {
                    $cart->items()->create(['product_id' => $productId, 'quantity' => $newTotal]);
                }

                $merged++;

                // The customer asked for more than we could add
                if ($newTotal < $current + $quantity) {
                    $adjusted[] = [
                        'product_id' => $productId,
                        'requested'  => $quantity,
                        'added'      => $newTotal - $current,
                    ];
                }
            }

            return ['merged' => $merged, 'adjusted' => $adjusted, 'skipped' => $skipped];
        });
    }

    // Finds an item only inside this customer's own cart. Anything else gives a 404.
    private function findItem(User $user, int $itemId): CartItem
    {
        return CartItem::query()
            ->with('product')
            ->whereHas('cart', fn($query) => $query->where('user_id', $user->id))
            ->findOrFail($itemId);
    }

    // Throws a 422 error with a clear message when the product cannot be bought
    private function ensureCanBuy(Product $product, int $currentQuantity, int $newTotal, bool $adding = true): void
    {
        if ($product->status !== 'active') {
            throw ValidationException::withMessages([
                'product_id' => 'This product is not available.',
            ]);
        }

        if ($product->stock_quantity <= 0) {
            throw ValidationException::withMessages([
                'product_id' => 'This product is out of stock.',
            ]);
        }

        if ($newTotal > $product->stock_quantity) {
            $message = $adding && $currentQuantity > 0
                ? "Only {$product->stock_quantity} in stock. You already have {$currentQuantity} in your cart."
                : "Only {$product->stock_quantity} in stock.";

            throw ValidationException::withMessages(['quantity' => $message]);
        }

        if ($newTotal > self::MAX_PER_ITEM) {
            throw ValidationException::withMessages([
                'quantity' => 'You can order at most ' . self::MAX_PER_ITEM . ' of one product.',
            ]);
        }
    }
    public function summarize(?Cart $cart): array
    {
        // A customer without a cart simply has no items
        $items = $cart
            ? $cart->items()->with('product.images')->orderBy('id')->get()
            : collect();

        $subtotalCents = 0;   // money is added up in whole cents to avoid rounding errors
        $itemsCount    = 0;
        $hasIssues     = false;
        $lines         = [];

        foreach ($items as $item) {
            $product = $item->product;

            [$issue, $available] = $this->stockCheck($item->quantity, $product);

            $unitCents = (int) round($product->current_price * 100);
            $lineCents = $unitCents * $item->quantity;

            // Only lines without a problem count towards the subtotal
            if ($issue === null) {
                $subtotalCents += $lineCents;
            } else {
                $hasIssues = true;
            }

            $itemsCount += $item->quantity;

            $lines[] = [
                'id'                 => $item->id,
                'quantity'           => $item->quantity,
                'unit_price'         => $unitCents / 100,
                'line_total'         => $lineCents / 100,
                'issue'              => $issue,
                'available_quantity' => $available,
                'product'            => (new ProductResource($product))->resolve(),
            ];
        }

        return [
            'items'       => $lines,
            'items_count' => $itemsCount,
            'subtotal'    => $subtotalCents / 100,
            'has_issues'  => $hasIssues,
        ];
    }

    // Returns [problem, how many can be bought]. A problem of null means all is fine.
    private function stockCheck(int $quantity, Product $product): array
    {
        if ($product->status !== 'active') {
            return ['unavailable', 0];
        }

        if ($product->stock_quantity <= 0) {
            return ['out_of_stock', 0];
        }

        if ($quantity > $product->stock_quantity) {
            return ['insufficient_stock', $product->stock_quantity];
        }

        return [null, $product->stock_quantity];
    }
}
