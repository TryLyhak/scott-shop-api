<?php

namespace App\Payments;

use App\Models\Order;
use App\Models\Payment;

// A pretend gateway for development and demos. It never talks to a bank.
class SandboxGateway implements PaymentGateway
{
    public function isSandbox(): bool
    {
        return true;
    }

    public function prepare(Order $order, Payment $payment): array
    {
        // A clearly fake payload: it is NOT a real KHQR or bank code and cannot take real money
        $payload = implode('|', [
            'SANDBOX-PAYMENT',
            strtoupper($payment->method),
            $payment->merchant_reference,
            number_format((float) $payment->amount, 2, '.', '') . ' ' . $payment->currency,
        ]);

        return ['qr_payload' => $payload];
    }
}
