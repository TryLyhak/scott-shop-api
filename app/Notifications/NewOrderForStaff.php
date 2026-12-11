<?php

namespace App\Notifications;

use App\Models\Order;

// STAFF (orders.view): "New order SS-... from Dara, $25.00"
class NewOrderForStaff extends ShopNotification
{
    public function __construct(public Order $order) {}

    public function key(): string
    {
        return 'staff.order.new';
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'customer_name' => $this->order->shipping_name,
            'total' => (float) $this->order->total,
            'payment_method' => $this->order->payment_method,
        ];
    }
}
