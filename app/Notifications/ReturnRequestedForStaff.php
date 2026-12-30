<?php

namespace App\Notifications;

use App\Models\Order;

// STAFF (orders.view): "The customer asks to return order SS-..."
class ReturnRequestedForStaff extends ShopNotification
{
    public function __construct(public Order $order) {}

    public function key(): string
    {
        return 'staff.order.return_requested';
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'customer_name' => $this->order->shipping_name,
        ];
    }
}
