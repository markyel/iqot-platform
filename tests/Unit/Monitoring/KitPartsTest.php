<?php

namespace Tests\Unit\Monitoring;

use App\Support\Monitoring\PageSubject;
use PHPUnit\Framework\TestCase;

class KitPartsTest extends TestCase
{
    private const VARIDOR = 'Отводка ПД Varidor 30 Eurolift EN81 (правая), в комплекте c замком и ответной частью';

    public function test_parts_from_name(): void
    {
        $this->assertSame(['замком', 'ответной частью'], PageSubject::kitParts(self::VARIDOR));
        $this->assertSame(['вкладышем'], PageSubject::kitParts('Башмак в сборе с вкладышем для Otis'));
        $this->assertSame(['замком'], PageSubject::kitParts('Отводка левая с замком в комплекте'));
        $this->assertSame([], PageSubject::kitParts('Кнопка с подсветкой, комплект 2 шт'));
        $this->assertSame([], PageSubject::kitParts('Отводка двери кабины правая с замком V2 PM-300 Orona'));
    }

    public function test_page_without_kit_parts_is_missing(): void
    {
        $page = 'Отводка привода ДК, Varidor 30, правая — лифтовая деталь от производителя. Вес 1,46 кг';
        $this->assertSame('замком', PageSubject::kitMissing(self::VARIDOR, $page));
        $page2 = 'Отводка Varidor 30 правая. Комплект: отводка, замок, ответная часть замка';
        $this->assertNull(PageSubject::kitMissing(self::VARIDOR, $page2));
        $this->assertNull(PageSubject::kitMissing('Отводка Varidor 30 правая', 'Отводка'));
    }
}
