<?php

namespace App\Notifications;

use App\Models\Order;

// STAFF (orders.view): "Order SS-... was cancelled by the customer"
class OrderCancelledForStaff extends ShopNotification
{
    public function __construct(public Order $order) {}

    public function key(): string
    {
        return 'staff.order.cancelled';
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'customer_name' => $this->order->shipping_name,
            'total' => (float) $this->order->total,
        ];
    }
}
