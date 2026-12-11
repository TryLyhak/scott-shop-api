<?php

namespace App\Http\Resources;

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
            'can_cancel' => $this->status === 'pending' && $this->payment_status === 'pending',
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
                'note' => $entry->note,
                'created_at' => $entry->created_at,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'method' => $payment->method,
                'status' => $payment->status,
                'amount' => (float) $payment->amount,
                'paid_at' => $payment->paid_at,
                'is_sandbox' => $payment->is_sandbox,
                'merchant_reference' => $payment->merchant_reference,
                // The QR text is only needed while the customer still has to pay
                'qr_payload' => $payment->status === 'pending' ? $payment->qr_payload : null,
                // simulated (the pretend bank) or payway; and the link that opens the ABA Mobile app
                'gateway' => $payment->gateway,
                'deeplink' => $payment->status === 'pending' ? $payment->deeplink : null,
            ])->values()),
            'created_at' => $this->created_at,
        ];
    }
}
