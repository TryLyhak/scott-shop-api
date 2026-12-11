<?php

namespace App\Notifications;

use App\Models\Order;

// CUSTOMER: "Your payment for order SS-... was received"
class PaymentConfirmed extends ShopNotification
{
    public function __construct(public Order $order, public string $method) {}

    public function key(): string
    {
        return 'payment.confirmed';
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'amount' => (float) $this->order->total,
            'method' => $this->method,
        ];
    }
}
