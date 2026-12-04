<?php

namespace Tests;

use App\Support\Money;

final class MoneyTest extends TestCase
{
    /**
     * Test adding/subtracting a percentage
     */
    public function test_money(): void
    {
        $money = Money::create(100);
        $this->assertEquals('$1.00', $money->render());

        $moneyDollar = Money::createFromAmount(1.00);
        $this->assertEquals($money->getAmount(), $moneyDollar->getAmount());
    }
    public function test_subunit_conversion_rounds_instead_of_truncating(): void
    {
        $this->assertEquals(29, Money::createFromAmount(0.29)->getAmount());
        $this->assertEquals(101, Money::createFromAmount(1.005)->getAmount());
        $this->assertEquals(-101, Money::createFromAmount(-1.005)->getAmount());
    }
}
