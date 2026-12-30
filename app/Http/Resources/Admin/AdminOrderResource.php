<?php

namespace App\Http\Resources\Admin;

use App\Models\DeliveryZone;
use App\Services\OrderService;
use App\Services\RefundService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status,
            'subtotal' => (float) $this->subtotal,
            'delivery_fee' => (float) $this->delivery_fee,
            'discount_total' => (float) $this->discount_total,
            'coupon_code' => $this->coupon_code,
            'loyalty_points_used' => (int) $this->loyalty_points_used,
            'loyalty_discount' => (float) $this->loyalty_discount,
            // Points this order earned for the customer (0 until delivered, and 0 again after a return).
            // Only on the order page and after a status change, where the history is loaded.
            'loyalty_points_earned' => $this->whenLoaded(
                'loyaltyTransactions',
                fn () => (int) $this->loyaltyTransactions->whereIn('type', ['earned', 'reversed'])->sum('points'),
            ),
            'total' => (float) $this->total,

            // What the admin screen needs to show its buttons
            'allowed_next_statuses' => OrderService::TRANSITIONS[$this->status] ?? [],
            'can_record_cod_payment' => $this->payment_method === 'cod'
                && $this->payment_status === 'pending'
                && in_array($this->status, ['shipped', 'delivered'], true),
            // What a refund would do (null = no refund possible): the order's new status,
            // and whether the stock comes back automatically or staff choose (with the default)
            'refund_plan' => RefundService::plan($this->resource),

            'customer' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
                'phone' => $this->user->phone,
            ]),
            'shipping' => [
                'name' => $this->shipping_name,
                'phone' => $this->shipping_phone,
                'province' => $this->shipping_province,
                'district' => $this->shipping_district,
                'address_line' => $this->shipping_address_line,
                'zone' => $this->delivery_zone,
                // The zone's Khmer name today (the order keeps the English name it was placed with).
                // Only on the order page (items loaded), so a list of orders runs no extra queries.
                'zone_km' => $this->whenLoaded('items', fn () => DeliveryZone::khmerNameFor($this->delivery_zone)),
            ],
            'customer_note' => $this->customer_note,

            // Only included when counted or loaded in the controller or service
            'items_count' => $this->whenCounted('items'),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'product_sku' => $item->product_sku,
                // The options bought, e.g. [{attribute: "Size", value: "M"}, ...] (null for a simple product)
                'variant_options' => $item->variant_options,
                'unit_price' => (float) $item->unit_price,
                'quantity' => $item->quantity,
                'line_total' => (float) $item->line_total,
            ])->values()),
            'status_history' => $this->whenLoaded('statusHistories', fn () => $this->statusHistories->map(fn ($entry) => [
                'from_status' => $entry->from_status,
                'to_status' => $entry->to_status,
                // A system note becomes a key (translated by the app); a staff note is sent as written
                'note_key' => $entry->noteKey(),
                'note' => $entry->noteKey() === null ? $entry->note : null,
                'changed_by' => $entry->changedBy?->name,   // empty = the customer or the system
                'created_at' => $entry->created_at,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'method' => $payment->method,
                'status' => $payment->status,
                'amount' => (float) $payment->amount,
                'is_sandbox' => $payment->is_sandbox,
                'provider_reference' => $payment->provider_reference,
                'paid_at' => $payment->paid_at,
                'confirmed_by' => $payment->confirmedBy?->name,
                'note' => $payment->note,
                'gateway' => $payment->gateway,
                // How a refund would send the money back: simulated, cash or payway_manual
                'refund_channel' => RefundService::channelFor($payment),
                // Paid at the provider but not accepted: decided on the payment's own page
                'flag' => $payment->flagged_at ? [
                    'reason' => $payment->flag_reason,
                    'open' => $payment->reviewed_at === null,
                    'review_action' => $payment->review_action,
                ] : null,
                'can_refund' => $payment->status === 'paid'
                    && $payment->refund === null
                    && RefundService::plan($this->resource) !== null,
                'refund' => $payment->refund ? (new AdminRefundResource($payment->refund))->resolve() : null,
            ])->values()),
            // The customer's question to send this order back, and the answer (null = never asked)
            'return_request' => $this->whenLoaded('returnRequest', fn () => [
                'reason' => $this->returnRequest->reason,
                'note' => $this->returnRequest->note,
                'status' => $this->returnRequest->status,
                'staff_message' => $this->returnRequest->staff_message,
                'created_at' => $this->returnRequest->created_at,
                'decided_at' => $this->returnRequest->decided_at,
                // Only on the order page (the list does not load the names)
                'decided_by' => $this->returnRequest->relationLoaded('decidedBy') ? $this->returnRequest->decidedBy?->name : null,
            ]),
            'created_at' => $this->created_at,
        ];
    }
}
