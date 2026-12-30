<?php

namespace App\Http\Resources;

use App\Models\Payment;
use App\Services\ReturnRequestService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status,
            'payment_expires_at' => $this->payment_expires_at,
            // The customer can cancel only a pending order that has not been paid
            // (and not while staff check money the customer already sent)
            'can_cancel' => $this->status === 'pending' && $this->payment_status === 'pending' && ! $this->hasOpenPaymentFlag(),
            'subtotal' => (float) $this->subtotal,
            'delivery_fee' => (float) $this->delivery_fee,
            'discount_total' => (float) $this->discount_total,
            'coupon_code' => $this->coupon_code,
            // Loyalty points used on this order, and what they were worth
            'loyalty_points_used' => (int) $this->loyalty_points_used,
            'loyalty_discount' => (float) $this->loyalty_discount,
            // Points this order earned (only in the detail view; 0 until it is delivered)
            'loyalty_points_earned' => $this->whenLoaded(
                'loyaltyTransactions',
                fn () => (int) $this->loyaltyTransactions->whereIn('type', ['earned', 'reversed'])->sum('points'),
            ),
            'total' => (float) $this->total,
            'shipping' => [
                'name' => $this->shipping_name,
                'phone' => $this->shipping_phone,
                'province' => $this->shipping_province,
                'district' => $this->shipping_district,
                'address_line' => $this->shipping_address_line,
                'zone' => $this->delivery_zone,
            ],
            'customer_note' => $this->customer_note,
            // The parts below are only included when they were loaded in the controller or service
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                // For the link to the product page: only on one order's page (the list does not load the
                // products), and null when the shop no longer shows the product
                'product_slug' => $item->relationLoaded('product') && $item->product?->isVisibleInShop()
                    ? $item->product->slug
                    : null,
                'product_name' => $item->product_name,
                'product_sku' => $item->product_sku,
                'variant_id' => $item->variant_id,
                // The options chosen at purchase time, e.g. [{"attribute":"Size","value":"M"}] (null for simple products)
                'variant_options' => $item->variant_options,
                // The flash sale that gave this price (null = normal price)
                'flash_sale_id' => $item->flash_sale_id,
                'unit_price' => (float) $item->unit_price,
                'quantity' => $item->quantity,
                'line_total' => (float) $item->line_total,
            ])->values()),
            'status_history' => $this->whenLoaded('statusHistories', fn () => $this->statusHistories->map(fn ($entry) => [
                'from_status' => $entry->from_status,
                'to_status' => $entry->to_status,
                // A system note becomes a key (translated by the app); a staff note is sent as written.
                // Older refunds wrote "Refund: <staff reason>": that reason is for staff only.
                'note_key' => $entry->noteKey(),
                'note' => $entry->noteKey() !== null || str_starts_with((string) $entry->note, 'Refund: ') ? null : $entry->note,
                'created_at' => $entry->created_at,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'method' => $payment->method,
                'status' => $payment->status,
                'amount' => (float) $payment->amount,
                'paid_at' => $payment->paid_at,
                'is_sandbox' => $payment->is_sandbox,
                'merchant_reference' => $payment->merchant_reference,
                // The QR text is only needed while the customer still has to pay
                // (not while money they sent is being checked by staff)
                'qr_payload' => $this->stillToPay($payment) ? $payment->qr_payload : null,
                // simulated (the pretend bank) or payway; and the link that opens the ABA Mobile app
                'gateway' => $payment->gateway,
                'deeplink' => $this->stillToPay($payment) ? $payment->deeplink : null,
                // The provider says the customer paid, but we could not accept it automatically:
                // staff are checking it. No reason or staff details are shown to the customer.
                'under_review' => $payment->hasOpenFlag(),
                // The refund, as the customer sees it: never the staff reason, names or portal numbers
                'refund' => $payment->refund ? [
                    // approved = we still have to send the money back; refunded = it was sent
                    'status' => $payment->refund->status === 'completed' ? 'refunded' : 'approved',
                    'amount' => (float) $payment->refund->amount,
                    'currency' => $payment->refund->currency,
                    // Only a PayWay refund has a waiting step (sent by hand later)
                    'approved_at' => $payment->refund->channel === 'payway_manual' ? $payment->refund->created_at : null,
                    'refunded_at' => $payment->refund->completed_at,
                ] : null,
            ])->values()),
            // Sending the order back (only on one order's page): may the customer ask now, until when
            // (null = not delivered), and what they asked. Staff names are never shown.
            'can_request_return' => $this->when($this->resource->relationLoaded('returnRequest'), fn () => ReturnRequestService::canAsk($this->resource)),
            'return_until' => $this->when($this->resource->relationLoaded('returnRequest'), fn () => ReturnRequestService::deadline($this->resource)),
            'return_request' => $this->whenLoaded('returnRequest', fn () => [
                'reason' => $this->returnRequest->reason,
                'note' => $this->returnRequest->note,
                'status' => $this->returnRequest->status,
                'staff_message' => $this->returnRequest->staff_message,
                'created_at' => $this->returnRequest->created_at,
            ]),
            'created_at' => $this->created_at,
        ];
    }

    // A payment that still waits for the customer's money
    private function stillToPay(Payment $payment): bool
    {
        return $payment->status === 'pending' && ! $payment->hasOpenFlag();
    }

    // Is staff checking money for this order? Read from what the controller already loaded
    // (the list loads "has_open_payment_flag", the detail page loads the payments).
    private function hasOpenPaymentFlag(): bool
    {
        if (array_key_exists('has_open_payment_flag', $this->resource->getAttributes())) {
            return (bool) $this->resource->getAttribute('has_open_payment_flag');
        }

        if ($this->resource->relationLoaded('payments')) {
            return $this->payments->contains(fn (Payment $payment) => $payment->hasOpenFlag());
        }

        return $this->payments()->withOpenFlag()->exists();
    }
}
