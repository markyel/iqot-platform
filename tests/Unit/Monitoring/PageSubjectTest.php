<?php

namespace Tests\Unit\Monitoring;

use App\Support\Monitoring\PageSubject as S;
use PHPUnit\Framework\TestCase;

/** Предмет страницы: деталь по адресу и ближайшая позиция (KM652435G16, 08.12.2026). */
class PageSubjectTest extends TestCase
{
    private const SHOE = 'Башмак с вкладышем в сборе L80 T16  комплект 4 шт. Kone';

    public function test_subject_from_slug(): void
    {
        $this->assertSame('vkladysh bashmaka protivovesa kone 8016 km652435g16',
            S::subjectOf(null, 'https://lift-house.ru/catalog/lifty/protivoves/basmaki/vkladysh-bashmaka-protivovesa-kone-8016-km652435g16'));
        $this->assertSame('', S::subjectOf(null, 'https://revator.ru/catalog/kabina_protivoves/bashmaki/RR3080'));
        $this->assertSame('Вкладыш башмака', S::subjectOf('Вкладыш башмака', 'https://x.ru/a'));
    }

    public function test_liner_pages_are_part_of_shoe(): void
    {
        foreach ([
            'vkladysh bashmaka protivovesa kone 8016 km652435g16',
            'km652435g16 kone vkladysh 16mm bashmaka l 80mm',
            'vkladish 16mm bashmaka l 80mm km652435g16 kone sm',
            'Вкладыш башмака кабины KONE KM652435G16 L=80мм T=16мм',
        ] as $page) {
            $this->assertNotNull(S::partOf(self::SHOE, $page), $page);
        }
        foreach ([
            'bashmak protivovesa v sbore s vkladishem km652435g16 kone',
            'bashmak kabiny protivovesa v sbore s vkladyshem t 16mm l 80mm km652435g16 kone',
            'km652435g16 bashmak protivovesa',
        ] as $page) {
            $this->assertNull(S::partOf(self::SHOE, $page), $page);
        }
    }

    public function test_closest_item(): void
    {
        $names = [1 => 'Вкладыш башмака противовеса KONE L=80 T=16', 2 => 'Башмак противовеса в сборе с вкладышем KONE L=80 T=16'];
        $this->assertSame([2 => 1], S::closer($names, 'vkladysh bashmaka protivovesa kone 8016 km652435g16'));
        $this->assertSame([2 => 1], S::closer($names, 'km652435g16 kone vkladysh 16mm bashmaka l 80mm'));
        $this->assertSame([1 => 2], S::closer($names, 'bashmak protivovesa kone slg07 v sbore s vkladyshem'));

        $sides = [1 => 'Отводка двери кабины правая', 2 => 'Отводка двери кабины левая'];
        $this->assertSame([2 => 1], S::closer($sides, 'Отводка двери кабины (правая) МЛЗ'));
        $this->assertSame([], S::closer($sides, 'Отводка двери кабины МЛЗ'));

        $lengths = [1 => 'Вкладыш башмака L=100 BFK16', 2 => 'Вкладыш башмака L=150 BFK16'];
        $this->assertSame([2 => 1], S::closer($lengths, 'vkladysh bashmaka l 100mm bfk16 schindler'));

        // Бренд по-русски — не главное слово: одинаковые LOP2 не делим.
        $lop = [1 => 'LOP2 (ПКВ) Отис в сборе панель шлифованная 2 кнопки шлифованные красные', 2 => 'LOP 2 кнопки Отис в сборе  панель шлифованная, кнопка шлифованная, красная'];
        $this->assertSame([], S::closer($lop, 'post vyzyvnoy lop 2 faa23500ad otis'));
        // Размеры через «x» и отличительные слова: войлочный ползун 50x14x13, а не комплект башмаков.
        $felt = [1 => 'Комплект башмаков (4шт) F02085Z545 Otis', 2 => 'Войлочный ползун ДК/ДШ (башмак) EUROPA/OTIS 2000, 50x14x13мм вырезы шириной 1,8мм'];
        $this->assertSame([1 => 2], S::closer($felt, 'bashmak dk dsh voylochnyy 50kh14kh13mm otis faa470e1'));

        // Одно изделие у разных клиентов — страницы не делим.
        $same = [105 => self::SHOE, 2075 => 'Башмак в сборе со вкладышем противовеса T=16мм L=80мм Kone'];
        $this->assertSame([], S::closer($same, 'bashmak protivovesa v sbore s vkladishem km652435g16 kone'));
        $this->assertSame([], S::closer($same, 'km652435g16 bashmak protivovesa'));
        // Разные клиенты, одно изделие под разными названиями — не делим и при разрыве в баллах.
        $dcss = [1 => 'КОНТРОЛЛЕР ПРИВОДА ДВЕРЕЙ DCSS5-E OTIS GBA24350BH1', 2 => 'Конвертер-контроллер тип DCSS5-E basic unit (DO5EM)'];
        $this->assertSame([], S::closer($dcss, 'kontroller privoda dk dcss v e otis gca24350bh10', [1 => 1, 2 => 2]));
    }
}
