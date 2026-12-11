<?php

namespace App\Payments;

use App\Models\Payment;
use App\Payments\PayWay\PayWayGateway;
use InvalidArgumentException;
use RuntimeException;

// Picks the right gateway for a payment method and the current payment mode
class PaymentManager
{
    public function mode(): string
    {
        return (string) config('payments.mode');
    }

    /**
     * The gateway that takes NEW payments for this method right now.
     * Throws RuntimeException when the method cannot be used (no driver, no keys, wrong mode):
     * the method is then not offered, and checkout refuses it.
     */
    public function gateway(string $method): PaymentGateway
    {
        if (! in_array($method, config('payments.methods'), true)) {
            throw new InvalidArgumentException("Unknown online payment method: {$method}");
        }

        $gateway = match ($this->mode()) {
            // The pretend bank: never on a production server, whatever .env says
            'simulated' => app()->isProduction() ? null : new SimulatedGateway,
            // ABA and KHQR through PayWay (same keys, a different payment_option).
            // ACLEDA has no driver yet, so it stays unavailable.
            'sandbox', 'production' => PayWayGateway::optionFor($method) !== null
                ? PayWayGateway::fromConfig($this->mode() === 'sandbox', $method)
                : null,
            default => null,
        };

        if ($gateway === null || ! $gateway->isConfigured()) {
            throw new RuntimeException("The {$method} payment method is not available in \"{$this->mode()}\" mode.");
        }

        return $gateway;
    }

    /**
     * The gateway that created an EXISTING payment, to check or close it later.
     * A PayWay sandbox payment is always checked in the sandbox, even if the mode changed since.
     */
    public function gatewayFor(Payment $payment): PaymentGateway
    {
        return match ($payment->gateway) {
            // Built for this payment's own method, so an ABA payment is never checked as KHQR (or the reverse)
            'payway' => PayWayGateway::fromConfig($payment->is_sandbox, $payment->method),
            default => new SimulatedGateway,
        };
    }

    // True while no real money can move (simulated or the provider's test system)
    public function isSandbox(): bool
    {
        return $this->mode() !== 'production';
    }

    // The pretend bank is in use (its demo routes exist only then)
    public function isSimulated(): bool
    {
        return $this->mode() === 'simulated' && ! app()->isProduction();
    }

    // PayWay's callback route works in these modes
    public function usesPayWay(): bool
    {
        return in_array($this->mode(), ['sandbox', 'production'], true);
    }
}
