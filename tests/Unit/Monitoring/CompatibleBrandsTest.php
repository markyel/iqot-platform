<?php

namespace Tests\Unit\Monitoring;

use App\Support\Monitoring\KeyAttributes;
use PHPUnit\Framework\TestCase;

class CompatibleBrandsTest extends TestCase
{
    private const EVIDENCE = 'Отводка привода ДК Schindler Varidor 30 Eurolift EN81 c замком правая';

    private function attrs(string $value, array $match, bool $model = true): array
    {
        $a = [['key' => 'бренд', 'kind' => 'brand', 'value' => $value, 'match' => $match, 'conflict' => []]];
        if ($model) {
            $a[] = ['key' => 'модель привода', 'kind' => 'model', 'value' => 'Varidor 30 Eurolift EN81',
                'match' => ['varidor 30 eurolift en81', 'varidor 30', 'eurolift en81'], 'conflict' => []];
        }

        return $a;
    }

    public function test_part_maker_vs_lift_brand_when_model_found(): void
    {
        $fermator = $this->attrs('Fermator France / Henri Peignen', ['fermator', 'henri peignen']);
        $this->assertTrue(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Schindler', self::EVIDENCE));
        $this->assertTrue(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Производитель: Шиндлер', self::EVIDENCE));
        $this->assertFalse(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Wittur', self::EVIDENCE));
        $this->assertFalse(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Fermator для Otis', self::EVIDENCE));
        // Модели на странице нет — бренд по-прежнему расхождение.
        $this->assertFalse(KeyAttributes::compatibleBrands($fermator, 'бренд', 'Schindler', 'Отводка привода правая Schindler'));
    }

    public function test_without_model_or_lift_brand_side_stays_conflict(): void
    {
        $mp = $this->attrs('Macpuarsa (MP)', ['macpuarsa', 'mp'], false);
        $this->assertFalse(KeyAttributes::compatibleBrands($mp, 'бренд', 'OTIS', 'Индикатор направления движения OTIS'));
        $otis = $this->attrs('OTIS', ['otis', 'отис']);
        $this->assertFalse(KeyAttributes::compatibleBrands($otis, 'бренд', 'Fermator', self::EVIDENCE));
        $this->assertFalse(KeyAttributes::compatibleBrands($otis, 'бренд', 'KONE', self::EVIDENCE));
    }
}
