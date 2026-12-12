<?php

namespace StJulians\PaymentLinks\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StJulians\PaymentLinks\Money;

final class MoneyTest extends TestCase
{
    public static function valid(): array
    {
        return [
            ['1125', 112500], ['1,125.00', 112500], ['£925', 92500], ['£ 925.5', 92550],
            ['0.30', 30], ['200.05', 20005], ['10,000', 1000000], [' 550 ', 55000],
        ];
    }

    #[DataProvider('valid')]
    public function testParsesToPence(string $input, int $pence): void
    {
        $this->assertSame($pence, Money::parseToPence($input));
    }

    public static function invalid(): array
    {
        return [[''], ['abc'], ['12.345'], ['1,12'], ['-5'], ['1e3'], ['12,34.00'], ['£'], ['925,00'], ['99999999999']];
    }

    #[DataProvider('invalid')]
    public function testRejectsAmbiguousInput(string $input): void
    {
        $this->assertNull(Money::parseToPence($input));
    }

    public function testFormatsGbp(): void
    {
        $this->assertSame('£1,125.00', Money::format(112500));
        $this->assertSame('£0.05', Money::format(5));
    }
}
