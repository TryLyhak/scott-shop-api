<?php

namespace App\Notifications;

use App\Models\Order;

// CUSTOMER: the shop answered their return request.
//   return.approved - they may send the order back (the shop's message on the order page says how)
//   return.refused  - the shop does not take it back (the message says why)
class ReturnRequestAnswered extends ShopNotification
{
    public function __construct(public Order $order, public string $decision) {}

    public function key(): string
    {
        return 'return.'.$this->decision;
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
        ];
    }
}
