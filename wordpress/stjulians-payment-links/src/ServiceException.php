<?php

namespace StJulians\PaymentLinks;

/** A request the service refuses, with an HTTP status and a message for staff. */
class ServiceException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private string $errorCode, string $message, private int $httpStatus = 400, private array $data = [])
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }
}
