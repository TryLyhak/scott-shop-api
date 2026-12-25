<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LowStockAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only place that changes stock after a product or option exists. Every change
 * writes one row in the stock history (stock_movements) with the quantity before and after.
 */
class StockService
{
    /** Why the stock changed (the "reason" column) */
    public const REASONS = [
        'order_placed',
        'order_cancelled',
        'order_expired',
        'order_returned',   // an unpaid order came back (failed delivery)
        'refund_restock',
        'manual_adjust',
        'product_created',
        'variant_created',
        'variant_deleted',  // an option with stock was deleted (and the product's old stock when it was the last option)
    ];

    public function __construct(
        private AuditLogger $audit,
        private NotificationService $notifications,
    ) {}

    /**
     * Adds (+) or takes (-) stock and writes the history row.
     * The caller MUST have locked the product or option row (lockForUpdate) inside a
     * transaction: then "before" is the true current quantity and no other change can slip in.
     */
    public function change(
        Product $product,
        ?ProductVariant $variant,
        int $change,
        string $reason,
        ?Order $order = null,
        ?User $staff = null,
        ?string $note = null,
    ): StockMovement {
        $row = $variant ?? $product;
        $before = (int) $row->stock_quantity;
        $after = $before + $change;

        if ($after < 0) {
            throw ValidationException::withMessages([
                'change' => [__('shop.stock.below_zero', ['quantity' => $before])],
            ]);
        }

        if ($change !== 0) {
            $row->increment('stock_quantity', $change);
        }

        $movement = $this->write($product, $variant, $before, $after, $reason, $order, $staff, $note);

        $this->warnWhenLow($product, $before, $after, $reason, $movement->variant_label);

        return $movement;
    }

    /**
     * LOW STOCK: warns staff (inventory.update) only when THIS change pushes the stock over
     * the line: above the threshold before, at or below it after. Stock that was already low
     * sends no new warning; after it goes back above (a return, a refund, a manual adjustment),
     * the next drop warns again. A deleted option leaves the shop, so it needs no warning.
     * Saved in the caller's transaction: rolled back together with the stock change.
     */
    private function warnWhenLow(Product $product, int $before, int $after, string $reason, ?string $variantLabel): void
    {
        $threshold = (int) $product->low_stock_threshold;

        if ($reason === 'variant_deleted' || ! ($before > $threshold && $after <= $threshold)) {
            return;
        }

        $this->notifications->toStaffWith('inventory.update', new LowStockAlert($product, $variantLabel, $after));
    }

    /** A new product or option starts with stock: one history row from 0 to its quantity */
    public function recordStart(Product $product, ?ProductVariant $variant, ?User $staff): void
    {
        $quantity = (int) ($variant ?? $product)->stock_quantity;

        if ($quantity > 0) {
            $reason = $variant ? 'variant_created' : 'product_created';
            $this->write($product, $variant, 0, $quantity, $reason, null, $staff, null);
        }
    }

    /**
     * A staff member changes stock by hand, with a reason (needs inventory.adjust).
     * $expectedQuantity is the quantity the staff member saw on screen. If the stock changed
     * in the meantime (an order, another staff member, or the same form sent twice), nothing
     * is changed and they are asked to look again.
     */
    public function adjust(
        User $staff,
        Product $product,
        ?int $variantId,
        int $change,
        int $expectedQuantity,
        string $reason,
    ): StockMovement {
        return DB::transaction(function () use ($staff, $product, $variantId, $change, $expectedQuantity, $reason) {
            // Lock the product, then the option (the same order as checkout: no deadlocks)
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $variant = null;

            if ($product->has_variants) {
                if ($variantId === null) {
                    throw ValidationException::withMessages(['variant_id' => [__('shop.stock.choose_option')]]);
                }
                $variant = $product->variants()->lockForUpdate()->find($variantId);
                if (! $variant) {
                    throw ValidationException::withMessages(['variant_id' => [__('shop.stock.unknown_option')]]);
                }
            } elseif ($variantId !== null) {
                throw ValidationException::withMessages(['variant_id' => [__('shop.stock.no_options')]]);
            }

            $current = (int) ($variant ?? $product)->stock_quantity;
            if ($current !== $expectedQuantity) {
                throw ValidationException::withMessages([
                    'expected_quantity' => [__('shop.stock.changed', ['quantity' => $current])],
                ]);
            }

            $movement = $this->change($product, $variant, $change, 'manual_adjust', null, $staff, $reason);

            $name = $product->name.($movement->variant_label ? " ({$movement->variant_label})" : '');
            $this->audit->record(
                $staff,
                'stock.adjusted',
                sprintf('Changed the stock of %s by %+d (%d to %d): %s', $name, $change, $movement->quantity_before, $movement->quantity_after, $reason),
                $product,
                [
                    'variant_id' => $variant?->id,
                    'options' => $movement->variant_label,
                    'change' => $change,
                    'from' => $movement->quantity_before,
                    'to' => $movement->quantity_after,
                    'reason' => $reason,
                ],
            );

            return $movement;
        });
    }

    private function write(
        Product $product,
        ?ProductVariant $variant,
        int $before,
        int $after,
        string $reason,
        ?Order $order,
        ?User $staff,
        ?string $note,
    ): StockMovement {
        return StockMovement::create([
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'variant_label' => $variant?->loadMissing('values')->label(),
            'change' => $after - $before,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'reason' => $reason,
            'note' => $note,
            'order_id' => $order?->id,
            'user_id' => $staff?->id,
        ]);
    }
}
