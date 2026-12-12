<?php

namespace StJulians\PaymentLinks\Provider;

/** A refund as the provider reports it. */
final class RefundResult
{
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_PENDING = 'pending';
    public const STATUS_FAILED = 'failed';

    public function __construct(
        public string $id,
        public int $amountPence,
        public string $status,
        /** Our idempotency key, when the refund was made from the staff screen (from provider metadata). */
        public ?string $key = null
    ) {
    }

    /** Pending refunds count against the refundable balance: the money is on its way back. */
    public function counts(): bool
    {
        return $this->status !== self::STATUS_FAILED;
    }
}
