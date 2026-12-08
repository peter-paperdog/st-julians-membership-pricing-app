<?php

namespace StJulians\PaymentLinks\Provider;

final class LinkResult
{
    public function __construct(public string $id, public string $url)
    {
    }
}
