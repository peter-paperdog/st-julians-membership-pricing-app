<?php

namespace StJulians\PaymentLinks\Provider;

/** A payment the provider has confirmed as paid. */
final class PaymentResult
{
    public function __construct(
        public string $reference,
        public int $amountPence,
        public string $currency,
        public ?int $paidAt = null
    ) {
    }
}
