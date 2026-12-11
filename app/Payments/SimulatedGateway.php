<?php

namespace App\Payments;

use App\Models\Order;
use App\Models\Payment;

// A pretend bank for development and demos. It never talks to a bank, and it is refused
// when APP_ENV=production (see PaymentManager). Its payments are confirmed only by the
// signed /payments/sandbox/confirm route or the local demo button.
class SimulatedGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'simulated';
    }

    public function isSandbox(): bool
    {
        return true;
    }

    public function isConfigured(): bool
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
            number_format((float) $payment->amount, 2, '.', '').' '.($payment->currency ?? 'USD'),
        ]);

        return ['qr_payload' => $payload];
    }

    public function canCheckStatus(): bool
    {
        return false;
    }

    public function checkStatus(Payment $payment): ProviderStatus
    {
        return new ProviderStatus(ProviderStatus::UNKNOWN);
    }

    public function cancel(Payment $payment): bool
    {
        return true; // nothing to close at a pretend bank
    }
}
