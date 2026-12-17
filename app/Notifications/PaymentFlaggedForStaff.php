<?php

namespace App\Notifications;

use App\Models\Payment;

// STAFF (payments.verify): "A payment for order SS-... needs checking (paid after the cancel)"
class PaymentFlaggedForStaff extends ShopNotification
{
    public function __construct(public Payment $payment) {}

    public function key(): string
    {
        return 'staff.payment.flagged';
    }

    public function params(): array
    {
        return [
            'payment_id' => $this->payment->id,
            'order_id' => $this->payment->order_id,
            'order_number' => $this->payment->order?->order_number,
            'reason' => $this->payment->flag_reason,
        ];
    }
}
