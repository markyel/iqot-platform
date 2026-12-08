<?php

namespace Tests\Unit\Monitoring;

use App\Services\Monitoring\Extract\ListingIdentityVerifier as V;
use PHPUnit\Framework\TestCase;

/** «Деталь, а не сам товар» (M18299, 08.12.2026). */
class PartOfTest extends TestCase
{
    public function test_part_of(): void
    {
        $this->assertNotNull(V::partOf('Башмак B22 направляющая 16мм', 'ВКЛАДЫШ БАШМАКА НАПРАВЛЯЮЩЕЙ КАБИНЫ, SCHINDLER, B22, T - 16 ММ'));
        $this->assertNotNull(V::partOf('Башмак B22 направляющая 16мм', 'ВКЛАДЫШ БАШМАКА B22, НАПРАВЛЯЮЩАЯ 16 ММ, SCHINDLER'));
        $this->assertNotNull(V::partOf('Вкладыш башмака противовеса XIZI L=100', 'Башмак с вкладышем противовеса L=100мм XIZI Otis'));
        $this->assertNotNull(V::partOf('Контакт замка ДШ SAV1', 'Шунт контакта замка ДШ SAV1 Sigma'));
        $this->assertNotNull(V::partOf('Двигатель привода дверей', 'Шкив двигателя привода дверей'));
    }

    public function test_same_item(): void
    {
        $this->assertNull(V::partOf('Башмак B22 направляющая 16мм', 'Башмак направляющей кабины B22, 16 мм, Schindler'));
        $this->assertNull(V::partOf('Башмак B22 направляющая 16мм', 'Schindler башмак B22 16мм'));
        $this->assertNull(V::partOf('Направляющий башмак B22', 'Башмак направляющий B22'));
        $this->assertNull(V::partOf('Плата управления LCE', 'Плата LCE управления лифтом KONE'));
        $this->assertNull(V::partOf('Ремень зубчатый', 'Ремень привода дверей зубчатый'));
        $this->assertNull(V::partOf('Башмак B22', ''));
        $this->assertNull(V::partOf('Кнопка вызова', 'Кнопка вызывная с подсветкой'));
        $this->assertNull(V::partOf('Кнопка приказа Vega Venus 8', 'Модуль кнопочный с кодом Брайля MLEP Venus Vega'));
        $this->assertNull(V::partOf('Комплект 2 шт башмаков дверей шахты Fermator', 'Башмак ДК/ДШ Fermator в сборе (компл. 2 шт)'));
        $this->assertNull(V::partOf('Базовый элемент кнопки приказа F2KKIB', 'Кнопка F2KKIB базовый элемент Kone'));
        $this->assertNull(V::partOf('Частотный преобразователь DSV35', 'Панель с преобразователем частоты Emotron DSV35'));
        $this->assertNull(V::partOf('Дополнительный контакт (насадка) SZ-A22 2NO+2NC', 'Блок дополнительных контактов 2NO+2NC SZ-A22 Fuji'));
        $this->assertNull(V::partOf('Башмак (вкладыш) тип GG BFK5', 'Вкладыш башмака кабины BFK5мм L=100мм 6pin Schindler'));
        $this->assertNull(V::partOf('Контроллер лифта ARL-500 Arkel', 'Плата контроллера ARL-500 Arkel'));
        $this->assertNull(V::partOf('Привод дверей кабины МЛЗ', 'Устройство привода дверей кабины лифта УПДКЛ-1.0 МЛЗ'));
        $this->assertNull(V::partOf('Этажный индикатор Отис в сборе HPI13', 'ПАНЕЛЬ ЭТАЖНОГО ИНДИКАТОРА HPI13 В СБОРЕ, OTIS'));
    }
}
