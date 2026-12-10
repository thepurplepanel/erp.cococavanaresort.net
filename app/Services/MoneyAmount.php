<?php

namespace App\Services;

use InvalidArgumentException;

class MoneyAmount
{
    public static function toMinorUnits(string|int $amount): int
    {
        $amount = (string) $amount;

        if (preg_match('/^\d+(?:\.\d{1,2})?$/D', $amount) !== 1) {
            throw new InvalidArgumentException('Money amounts must be non-negative with no more than two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    public static function fromMinorUnits(int|string $amount): string
    {
        $amount = (int) $amount;
        $sign = $amount < 0 ? '-' : '';
        $absoluteAmount = abs($amount);

        return $sign.intdiv($absoluteAmount, 100).'.'.str_pad((string) ($absoluteAmount % 100), 2, '0', STR_PAD_LEFT);
    }
}
