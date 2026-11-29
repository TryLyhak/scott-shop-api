<?php

namespace App\Payments;

use InvalidArgumentException;
use RuntimeException;

// Picks the right gateway for a payment method and the current payment mode
class PaymentManager
{
    public function gateway(string $method): PaymentGateway
    {
        if (! in_array($method, config('payments.methods'), true)) {
            throw new InvalidArgumentException("Unknown online payment method: {$method}");
        }

        return match (config('payments.mode')) {
            'sandbox' => new SandboxGateway(),
            // Live gateways (real KHQR, ABA, ACLEDA) are added here when merchant credentials exist.
            // Until then, nothing can switch real payments on by accident.
            default => throw new RuntimeException(
                'Live payments are not configured. Set PAYMENT_MODE=sandbox, or add a live gateway.'
            ),
        };
    }

    public function isSandbox(): bool
    {
        return config('payments.mode') === 'sandbox';
    }
}
