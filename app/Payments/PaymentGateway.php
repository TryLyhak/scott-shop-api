<?php

namespace App\Payments;

use App\Models\Order;
use App\Models\Payment;

/**
 * What every payment provider must offer. Today: SimulatedGateway (the pretend bank) and
 * PayWayGateway (ABA). An ACLEDA driver can be added later by implementing this interface.
 */
interface PaymentGateway
{
    /** The short name saved on the payment ("simulated", "payway"), so we know whom to ask later. */
    public function name(): string;

    /** True when no real money is involved (the simulated bank, or the provider's test system). */
    public function isSandbox(): bool;

    /** False when the keys are missing: the method is then not offered at all (never a fake success). */
    public function isConfigured(): bool;

    /**
     * Asks the provider to create the payment and returns the payment columns to save
     * (qr_payload, deeplink...). Throws PaymentProviderException when the provider refuses or is down.
     *
     * @return array<string, mixed>
     */
    public function prepare(Order $order, Payment $payment): array;

    /** False when the provider cannot be asked (the simulated bank only "calls us"). */
    public function canCheckStatus(): bool;

    /** Asks the provider for the real status. Never throws: a failure is ProviderStatus::UNKNOWN. */
    public function checkStatus(Payment $payment): ProviderStatus;

    /** Closes an unpaid payment, so a late payment is refused. True when the provider confirmed it. */
    public function cancel(Payment $payment): bool;
}
