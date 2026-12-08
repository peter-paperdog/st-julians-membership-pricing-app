<?php

namespace StJulians\PaymentLinks;

final class ValidationException extends ServiceException
{
    /** @param array<string, string> $fieldErrors */
    public function __construct(private array $fieldErrors)
    {
        parent::__construct('invalid_request', 'Please correct the highlighted fields.', 422, ['fields' => $fieldErrors]);
    }

    /** @return array<string, string> */
    public function fieldErrors(): array
    {
        return $this->fieldErrors;
    }
}
