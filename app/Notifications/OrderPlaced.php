<?php

namespace App\Notifications;

use App\Models\Order;

// CUSTOMER: "We received your order SS-..."
class OrderPlaced extends ShopNotification
{
    public function __construct(public Order $order) {}

    public function key(): string
    {
        return 'order.placed';
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'total' => (float) $this->order->total,
            'payment_method' => $this->order->payment_method,
        ];
    }
}
