<?php

namespace StJulians\PaymentLinks\Tests;

use StJulians\PaymentLinks\Tests\Support\TestCase;

final class FeeBasisTest extends TestCase
{
    public function testFeeBasisIsShownInThePreviewAndKeptInTheHistory(): void
    {
        $basis = 'Country couple: £1,150.00 a year';
        $preview = $this->service->preview(self::form(['fee_basis' => $basis]), $this->staff);
        $this->assertSame($basis, $preview['request']['fee_basis']);

        $r = $this->service->create(self::form(['fee_basis' => "  Country couple:\n £1,150.00 a year <b>x</b>"]), $this->staff);
        $created = $this->service->repository()->events($r->id)[0];
        $this->assertSame('created', $created['event']);
        $this->assertSame('Country couple: £1,150.00 a year x', $created['details']['fee_basis']);
    }

    public function testFeeBasisIsDroppedForDepositsAndWhenTooLong(): void
    {
        $deposit = $this->service->validate(self::form(['request_type' => 'booking_deposit', 'fee_basis' => 'Full individual']));
        $this->assertNull($deposit['fee_basis']);

        $long = $this->service->validate(self::form(['fee_basis' => str_repeat('a', 161)]));
        $this->assertNull($long['fee_basis']);

        $none = $this->service->validate(self::form());
        $this->assertNull($none['fee_basis']);
    }
}
