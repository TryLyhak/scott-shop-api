<?php

namespace App\Notifications;

use App\Models\Order;

// CUSTOMER: "Your order SS-... is now shipped" (also the shipping updates).
// reason: an optional extra code, e.g. "expired" when the payment window passed.
class OrderStatusChanged extends ShopNotification
{
    public function __construct(public Order $order, public string $status, public ?string $reason = null) {}

    public function key(): string
    {
        return 'order.status_changed';
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'status' => $this->status,
            'reason' => $this->reason,
        ];
    }
}
