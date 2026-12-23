<?php

namespace Tests\Unit;

use App\Payments\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    #[TestWith(['12500.50', 1_250_050])]
    #[TestWith(['12500.5', 1_250_050])]
    #[TestWith(['12500', 1_250_000])]
    #[TestWith([12500.5, 1_250_050])]
    #[TestWith([12500, 1_250_000])]
    #[TestWith(['0.07', 7])]
    public function test_major_units_become_minor_units(int|float|string $major, int $minor): void
    {
        $this->assertSame($minor, Money::fromMajor($major));
    }

    public function test_float_noise_does_not_cost_a_kobo(): void
    {
        // 0.1 + 0.2 is 0.30000000000000004 as a float.
        $this->assertSame(30, Money::fromMajor(0.1 + 0.2));
        $this->assertSame(1_999, Money::fromMajor(19.99));
    }

    #[DataProvider('badAmounts')]
    public function test_it_refuses_anything_that_is_not_a_plain_amount(string $major): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromMajor($major);
    }

    public static function badAmounts(): array
    {
        return [['-5'], ['1,000.00'], ['12.345'], ['abc'], ['']];
    }

    public function test_minor_units_become_major_units(): void
    {
        $this->assertSame('12500.50', Money::toMajor(1_250_050));
        $this->assertSame('0.07', Money::toMajor(7));
        $this->assertSame('NGN 12,500.50', Money::format(1_250_050, 'NGN'));
    }
}
