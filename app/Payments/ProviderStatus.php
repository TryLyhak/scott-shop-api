<?php

namespace App\Payments;

/**
 * The provider's answer to "is this payment paid?", in our own words.
 * Only PAID can ever lead to a paid order, and only after the amount check.
 */
final readonly class ProviderStatus
{
    public const PAID = 'paid';

    public const PENDING = 'pending';       // not paid yet (or the provider does not know it yet)

    public const CANCELLED = 'cancelled';   // closed at the provider: it can no longer be paid

    public const UNKNOWN = 'unknown';       // no clear answer (network error, error code): try again later

    public function __construct(
        public string $state,
        public ?int $amountCents = null,        // the amount the provider says was paid, in cents
        public ?string $providerReference = null,
        public ?string $providerStatus = null,  // the provider's own word, e.g. APPROVED, for the admin
        public ?string $currency = null,        // the currency the provider says was paid, e.g. USD
    ) {}

    public function isPaid(): bool
    {
        return $this->state === self::PAID;
    }
}
