<?php

namespace App\Notifications;

use App\Models\LoyaltyTransaction;
use App\Models\Order;

// CUSTOMER: "You earned 25 points" / "40 points were given back" / ...
// kind is the loyalty transaction type: earned, refunded, reversed or adjusted.
class LoyaltyPointsChanged extends ShopNotification
{
    public function __construct(public LoyaltyTransaction $transaction, public ?Order $order = null) {}

    public function key(): string
    {
        return 'loyalty.points_changed';
    }

    public function params(): array
    {
        return [
            'kind' => $this->transaction->type,
            'points' => $this->transaction->points,        // + added, - removed
            'balance' => $this->transaction->balance_after,
            'order_id' => $this->order?->id,
            'order_number' => $this->order?->order_number,
        ];
    }
}
