<?php

namespace Tests\Unit;

use App\Services\Analysis\SupplierReplyAnalyzer as A;
use PHPUnit\Framework\TestCase;

class SupplierReplyPackTest extends TestCase
{
    public function test_pack_of_100_for_20_pieces(): void
    {
        $o = A::applyPack(['item_id' => 7399, 'price_per_unit' => 1430, 'total_price' => 28600, 'pack_size' => 100, 'pack_price' => 1430], 20);
        $this->assertEqualsWithDelta(14.30, $o['price_per_unit'], 0.001);
        $this->assertEqualsWithDelta(1430, $o['total_price'], 0.001);
        $this->assertStringContainsString('к заказу 1 уп. (100 шт)', $o['notes']);
    }

    public function test_pack_rounds_up_to_whole_packs(): void
    {
        $o = A::applyPack(['pack_size' => 50, 'pack_price' => 500], 120);
        $this->assertEqualsWithDelta(10.0, $o['price_per_unit'], 0.001);
        $this->assertEqualsWithDelta(1500, $o['total_price'], 0.001);
    }

    public function test_min_order_without_pack(): void
    {
        $o = A::applyPack(['price_per_unit' => 3.5, 'total_price' => 70, 'min_order_qty' => 50], 20);
        $this->assertEqualsWithDelta(175, $o['total_price'], 0.001);
        $this->assertEqualsWithDelta(3.5, $o['price_per_unit'], 0.001);
    }

    public function test_plain_price_untouched(): void
    {
        $o = A::applyPack(['price_per_unit' => 1200, 'total_price' => 2400], 2);
        $this->assertSame(1200, $o['price_per_unit']);
        $this->assertSame(2400, $o['total_price']);
    }
}
