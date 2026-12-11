<?php

namespace App\Notifications;

use App\Models\Order;

// STAFF (payments.view): "Payment received for order SS-... (KHQR, $25.00)"
class PaymentReceivedForStaff extends ShopNotification
{
    public function __construct(public Order $order, public string $method) {}

    public function key(): string
    {
        return 'staff.payment.received';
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
