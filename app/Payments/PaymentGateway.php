<?php

namespace App\Payments;

use App\Models\Order;
use App\Models\Payment;

interface PaymentGateway
{
    // True when no real money is involved
    public function isSandbox(): bool;

    // Prepares what the customer needs in order to pay.
    // For the QR methods this is the text inside the QR code.
    public function prepare(Order $order, Payment $payment): array;
}
