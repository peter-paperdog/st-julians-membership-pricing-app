<?php

namespace StJulians\PaymentLinks\Provider;

final class ProviderException extends \RuntimeException
{
    /**
     * @param bool $definitive True when the provider certainly did not carry out the operation
     *                         (e.g. a validation or authentication error). False for timeouts,
     *                         network errors and 5xx responses, where the outcome is unknown.
     */
    public function __construct(string $message, private bool $definitive)
    {
        parent::__construct($message);
    }

    public function isDefinitive(): bool
    {
        return $this->definitive;
    }
}
