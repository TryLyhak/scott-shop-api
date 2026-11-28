<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'order_number'   => $this->order_number,
            'status'         => $this->status,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status,
            // The customer can cancel only a pending order that has not been paid
            'can_cancel'     => $this->status === 'pending' && $this->payment_status === 'pending',
            'subtotal'       => (float) $this->subtotal,
            'delivery_fee'   => (float) $this->delivery_fee,
            'discount_total' => (float) $this->discount_total,
            'total'          => (float) $this->total,
            'shipping'       => [
                'name'         => $this->shipping_name,
                'phone'        => $this->shipping_phone,
                'province'     => $this->shipping_province,
                'district'     => $this->shipping_district,
                'address_line' => $this->shipping_address_line,
                'zone'         => $this->delivery_zone,
            ],
            'customer_note'  => $this->customer_note,
            // The parts below are only included when they were loaded in the controller or service
            'items'          => $this->whenLoaded('items', fn() => $this->items->map(fn($item) => [
                'id'           => $item->id,
                'product_id'   => $item->product_id,
                'product_name' => $item->product_name,
                'product_sku'  => $item->product_sku,
                'unit_price'   => (float) $item->unit_price,
                'quantity'     => $item->quantity,
                'line_total'   => (float) $item->line_total,
            ])->values()),
            'status_history' => $this->whenLoaded('statusHistories', fn() => $this->statusHistories->map(fn($entry) => [
                'from_status' => $entry->from_status,
                'to_status'   => $entry->to_status,
                'note'        => $entry->note,
                'created_at'  => $entry->created_at,
            ])->values()),
            'payments'       => $this->whenLoaded('payments', fn() => $this->payments->map(fn($payment) => [
                'method'  => $payment->method,
                'status'  => $payment->status,
                'amount'  => (float) $payment->amount,
                'paid_at' => $payment->paid_at,
            ])->values()),
            'created_at'     => $this->created_at,
        ];
    }
}
