<?php

namespace Tests\Unit\Monitoring;

use App\Support\Monitoring\KeyAttributes;
use PHPUnit\Framework\TestCase;

class CompatibleBrandsTest extends TestCase
{
    private function brand(string $value, array $match): array
    {
        return [['key' => 'бренд', 'kind' => 'brand', 'value' => $value, 'match' => $match, 'conflict' => []]];
    }

    public function test_part_maker_vs_lift_brand(): void
    {
        $fermator = $this->brand('Fermator France / Henri Peignen', ['fermator', 'henri peignen']);
        $this->assertTrue(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Schindler'));
        $this->assertTrue(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Производитель: Шиндлер'));
        $this->assertFalse(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Wittur'));
        $this->assertFalse(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Fermator для Otis'));
    }

    public function test_lift_brand_side_stays_conflict(): void
    {
        $otis = $this->brand('OTIS', ['otis', 'отис']);
        $this->assertFalse(KeyAttributes::compatibleBrands($otis, 'бренд', 'Fermator'));
        $this->assertFalse(KeyAttributes::compatibleBrands($otis, 'бренд', 'KONE'));
        $sematicForSchindler = $this->brand('Sematic', ['sematic', 'schindler']);
        $this->assertFalse(KeyAttributes::compatibleBrands($sematicForSchindler, 'бренд', 'Otis'));
    }
}
