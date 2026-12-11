<?php

namespace App\Notifications;

use App\Models\Product;

// STAFF (inventory.update): "Low stock: T-shirt (M / Black), 3 left"
// variant is the chosen values ("M / Black"), or null for a product without variants.
class LowStockAlert extends ShopNotification
{
    public function __construct(
        public Product $product,
        public ?string $variant,
        public int $stock,
    ) {}

    public function key(): string
    {
        return 'staff.stock.low';
    }

    public function params(): array
    {
        return [
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'variant' => $this->variant,
            'stock' => $this->stock,
            'threshold' => $this->product->low_stock_threshold,
        ];
    }
}
