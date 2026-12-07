<?php

namespace Tests\Unit;

use App\Services\Monitoring\Hybrid\VerificationCollector as V;
use Tests\TestCase;

/** Бренд позиции заявки ≈ бренд товара мониторинга с транслитерацией кириллицы (07.12.2026). */
class BrandMatchTest extends TestCase
{
    public function test_same_brand(): void
    {
        foreach ([['Отис', 'OTIS'], ['Шиндлер', 'SCHINDLER'], ['Коне', 'KONE'], ['Клееманн', 'KLEEMANN'], ['Otis', 'OTIS']] as [$a, $b]) {
            $this->assertTrue(V::sameBrand($a, $b), "$a ~ $b");
        }
        foreach ([['Отис', 'MEGADYNE'], ['Kone', 'OTIS'], ['', 'OTIS']] as [$a, $b]) {
            $this->assertFalse(V::sameBrand($a, $b), "$a ~ $b");
        }
    }
}
