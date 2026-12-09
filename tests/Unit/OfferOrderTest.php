<?php

namespace Tests\Unit;

use App\Support\OfferOrder;
use PHPUnit\Framework\TestCase;

class OfferOrderTest extends TestCase
{
    public function test_payable_sum(): void
    {
        // Болт 20 шт: упаковка 100 шт за 1 430 ₽ против 15 ₽/шт.
        $this->assertSame(1430.0, OfferOrder::payable(14.30, 1430.0, 20));
        $this->assertSame(300.0, OfferOrder::payable(15.0, 300.0, 20));
        $this->assertLessThan(OfferOrder::payable(14.30, 1430.0, 20), OfferOrder::payable(15.0, 300.0, 20));
        // total_price меньше цены × количество (модель посчитала за 1 шт) — берём цену × количество.
        $this->assertSame(200.0, OfferOrder::payable(10.0, 10.0, 20));
        $this->assertSame(500.0, OfferOrder::payable(null, 500.0, 2));
        $this->assertNull(OfferOrder::payable(null, null, 2));
    }
}
