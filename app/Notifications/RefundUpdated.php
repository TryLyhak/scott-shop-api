<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\Refund;

// CUSTOMER: a refund for one of their orders.
//   refund.approved  - approved; we tell them again when the money is returned (no number of days)
//   refund.completed - the money was returned (or handed back in cash)
class RefundUpdated extends ShopNotification
{
    public function __construct(public Order $order, public Refund $refund, public string $stage) {}

    public function key(): string
    {
        return 'refund.'.$this->stage;
    }

    public function params(): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'amount' => (float) $this->refund->amount,
            'channel' => $this->refund->channel,
        ];
    }
}
