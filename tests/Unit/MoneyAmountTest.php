<?php

namespace Tests\Unit;

use App\Services\MoneyAmount;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyAmountTest extends TestCase
{
    public function test_php_amounts_convert_to_minor_units_without_rounding(): void
    {
        $this->assertSame(1, MoneyAmount::toMinorUnits('0.01'));
        $this->assertSame(1_234_567, MoneyAmount::toMinorUnits('12345.67'));
        $this->assertSame('12345.67', MoneyAmount::fromMinorUnits(1_234_567));
        $this->assertSame('-0.01', MoneyAmount::fromMinorUnits(-1));
    }

    public function test_php_amounts_reject_more_than_two_decimal_places(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MoneyAmount::toMinorUnits('1.001');
    }
}
