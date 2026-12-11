<?php

namespace Tests\Unit;

use App\Jobs\ProcessSupplierQuestionJob as J;
use PHPUnit\Framework\TestCase;

/** Детерминированные ответы на вопросы поставщиков (07.12.2026): мониторинг, «решение по счёту», реквизиты. */
class SupplierQuestionRulesTest extends TestCase
{
    private static function q(string $text): object
    {
        return (object) ['question_text' => $text];
    }

    public function test_city_of_address(): void
    {
        $this->assertSame('Санкт-Петербург', J::cityOf('197341, 197341, Г.САНКТ-ПЕТЕРБУРГ, Ш. ФЕРМСКОЕ, Д.36, К.5'));
        $this->assertSame('Санкт-Петербург', J::cityOf('Санкт-Петербург, улица Орджоникидзе, 5'));
        $this->assertSame('Волгоград', J::cityOf('400075, ВОЛГОГРАДСКАЯ ОБЛАСТЬ, Г. ВОЛГОГРАД, УЛ. 51-Й ГВАРДЕЙСКОЙ, Д. 24'));
        $this->assertSame('Краснодар', J::cityOf('350061, КРАСНОДАРСКИЙ КРАЙ, ГОРОД КРАСНОДАР, УЛ ИМ. ИГНАТОВА, Д. 14'));
        $this->assertSame('Москва', J::cityOf('123001, Г.МОСКВА, УЛ. САДОВАЯ-КУДРИНСКАЯ, Д.25'));
        $this->assertSame('Екатеринбург', J::cityOf('Свердловская область, Екатеринбург, Посадская улица, 28А'));
        $this->assertSame('Сириус', J::cityOf('федеральная территория Сириус, улица Акаций, 34, корп. 2'));
        $this->assertNull(J::cityOf(''));
    }

    public function test_monitoring_answers(): void
    {
        $s = (object) ['organization_legal_address' => '420012, г. Казань, ул. Пушкина, д. 1'];
        $this->assertStringContainsString('за метр', (string) J::monitoringAnswer(self::q('Какая длина ремня?'), $s));
        $this->assertStringContainsString('за метр', (string) J::monitoringAnswer(self::q('а сколько метров нужно ?'), $s));
        $this->assertStringContainsString('за метр', (string) J::monitoringAnswer(self::q('1 бухта ?'), $s));
        $this->assertStringContainsString('за метр', (string) J::monitoringAnswer(self::q('Не указан метраж троса'), $s));
        $this->assertStringContainsString('и на аналог', (string) J::monitoringAnswer(self::q('Есть разные варианты, оригинал и не оригинал? Вам какой необходим?'), $s));
        $this->assertStringContainsString('Город: Казань', (string) J::monitoringAnswer(self::q('Уточните пожалуйста, в каком городе планируете закупать продукцию?'), $s));
        $this->assertNull(J::monitoringAnswer(self::q('В каком городе?'), (object) ['organization_legal_address' => '']));
        $this->assertNull(J::monitoringAnswer(self::q('Когда планируете закупку?'), $s));
    }

    /** Вопросы, на которые 08.12.2026 отвечал владелец, — теперь правилом. */
    public function test_monitoring_answers_owner_dec8(): void
    {
        $s = (object) ['organization_legal_address' => ''];
        $relay = (object) ['name' => 'Реле миниатюрное 24VDC (контакты 6A 240VAC)', 'article' => '2961105', 'brand' => 'Phoenix'];
        $board = (object) ['name' => 'Плата интерфейса станции упраления LOPCB тип G03 лифта Kone', 'article' => 'KM763600G03', 'brand' => 'KONE'];
        $a = fn (string $t, ?object $item = null) => (string) J::monitoringAnswer(self::q($t), $s, $item ?? $relay);

        $this->assertStringContainsString('Других данных по позиции нет', $a('Пришлите дополнительные данные из заявки, возникла необходимость.'));
        $this->assertStringContainsString('артикул 2961105 (Phoenix)', $a('Просим уточнить более полное наименование выключателя.'));
        $this->assertStringContainsString('Фото, ТЗ и чертежей нет', $a('Пришлите ТЗ (техническое задание) на панель управления XAA26220D1 (KZ10-1100D1), так как готового решения нет.'));
        $this->assertStringContainsString('артикул KM763600G03', $a('Прошу для более точного подбора прислать общий вид с двух сторон платы и номенклатуру.', $board));
        $this->assertStringContainsString('Готовы рассмотреть', $a('К сожалению, сейчас есть только продукция ISC (Китай). Минимальная партия — 5 шт. Вас это устраивает?'));
        $this->assertStringContainsString('только КП', $a('Позиция 2961105 (PHOENIX) подлежит обязательной маркировке в системе ЧЗ. Если Вам не нужна маркировка, напишите письмо.'));
        $this->assertStringContainsString('Кода по вашему каталогу у нас нет', $a('пришлите код товара Техенерго'));
        $this->assertStringContainsString('артикул производителя 2961105', $a('Проверьте, пожалуйста, расхождение в описании: по данным производителя расстояние срабатывания 50 мм, а не 40 мм.'));
        $this->assertStringContainsString('актуальную цену', $a('Прошу сделать скрин и прислать мне (доказательство наличия цены 14 211,67 руб на странице товара).'));
        // Чужие случаи прогона по истории (08.12.2026) — не перехватываем.
        $this->assertStringContainsString('Фото, ТЗ', $a('Подскажите пожалуйста, нет ли у Вас возможности фото сделать маркировки?'));
        $this->assertNull(J::monitoringAnswer(self::q('Если ваш заказ меньше 100 000 руб., готовы ли вы рассмотреть оформление на физлицо (с чеком и QR-кодом)?'), $s, $relay));
        $this->assertNull(J::monitoringAnswer(self::q('Просим прислать способ получения по счету: самовывоз, доставка до ТК или самовывоз курьером по доверенности.'), $s, $relay));
        // Цена сайта из названия проверочного запроса в ответ не попадает.
        $this->assertSame('Позиция: «Контактор D 4P», артикул LC1DT32P7.',
            J::itemLine((object) ['name' => 'Контактор D 4P — на вашем сайте 14 211,67 ₽', 'article' => 'LC1DT32P7', 'brand' => '']));
    }

    public function test_follow_up_answers(): void
    {
        foreach ([
            'Подскажите, принималось ли решение по выставленному счету?',
            'Подскажите, какое решение приняли по ранее направленному коммерческому предложению (Счет: ЭП218904, Заявка: 235751)?',
            'Отправляла счёт в письме ранее, пришёл ли файл?',
            'Подскажите, какое решение приняли по счету?',
            'Мы направили Вам коммерческое предложение. Подскажите, ознакомились ли с ним? Нужно ли подготовить счёт?',
        ] as $t) {
            $this->assertNotNull(J::followUpAnswer(self::q($t)), $t);
        }
        foreach (['Какая длина ремня?', 'Пришлите, пожалуйста, реквизиты', 'Через сколько после выставления счета готовы оплатить?'] as $t) {
            $this->assertNull(J::followUpAnswer(self::q($t)), $t);
        }
    }

    /** Разбор ответов 09.12.2026: аналог по характеристикам, «оригинал не поставляется», документы, «счёт выставляем?». */
    public function test_answers_review_dec9(): void
    {
        $s = (object) ['organization_legal_address' => ''];
        $c = (object) ['name' => 'Верхний допконтакт LS AU-4M40 (4НО)', 'article' => 'ACG00C313', 'brand' => 'LS Electric'];
        $a = fn (string $t) => (string) J::monitoringAnswer(self::q($t), $s, $c);

        $this->assertStringContainsString('аналог по артикулу производителя', $a('Для подбора аналога нужны характеристики доп контактов.'));
        $this->assertStringContainsString('артикул ACG00C313', $a('По каким параметрам мне подбирать аналог?'));
        $this->assertStringContainsString('Тогда интересует аналог', $a('На оригинал не могу указать цены, не поставляется товар. Аналог подойдёт?'));
        $this->assertStringContainsString('и на аналог', $a('Есть разные варианты, оригинал и не оригинал? Вам какой необходим?'));
        $this->assertStringContainsString('УПД', $a('Уточните, пожалуйста, по документам: какие документы требуются?'));

        $this->assertStringContainsString('счёт попросим', (string) J::followUpAnswer(self::q('Да, будут документы все. Счет выставляем ?')));
        $this->assertNull(J::followUpAnswer(self::q('Через сколько после выставления счета готовы оплатить?')));

        $this->assertTrue(J::asksItemParameter(self::q('Укажите длину болта и предоставьте реквизиты и контактные данные для подготовки ответа.')));
        $this->assertFalse(J::asksItemParameter(self::q('Пришлите, пожалуйста, реквизиты и контактные данные.')));
        $this->assertFalse(J::asksItemParameter(self::q('Пришлите реквизиты, укажите размер партии.')));
    }

    /** Разбор ответов 10.12.2026: «актуален ли заказ / оплата счёта», дата оплаты и резерв, способ получения + количество. */
    public function test_answers_review_dec10(): void
    {
        $this->assertStringContainsString('Решение по закупке пока не принято',
            (string) J::followUpAnswer(self::q('Подскажите, актуален ли заказ и планируете оплачивать данный счёт?')));
        $this->assertNull(J::followUpAnswer(self::q('Через сколько после выставления счета готовы оплатить?')));

        $s = (object) ['organization_legal_address' => '420012, г. Казань, ул. Пушкина, д. 1'];
        $c = (object) ['name' => 'Реле', 'article' => '2961105', 'brand' => ''];
        $a = fn (string $t) => (string) J::monitoringAnswer(self::q($t), $s, $c);
        $this->assertStringContainsString('дату оплаты назвать пока не можем', $a('Подскажите дату планируемой оплаты (подтверждение заказа) и нужно ли резервирование?'));
        $this->assertStringContainsString('Город: Казань', $a('По какому адресу вам удобнее забирать товар?'));
        $this->assertStringContainsString('Город: Казань', $a('Выберите, пожалуйста, способ получения: самовывоз или доставка ТК.'));
        $this->assertStringContainsString('цена за 1 шт.', $a('Уточните город и количество.'));
        $this->assertStringNotContainsString('цена за 1 шт.', $a('В каком городе планируете закупать?'));
    }

    /** «Дайте другой номер» (10.12.2026, #1444): другого номера нет, связь по почте; личный ящик клиента — не трогаем. */
    public function test_phone_answer(): void
    {
        $pool = (object) ['pool' => 'main', 'is_personal' => 0, 'email' => 'a@b.ru'];
        $this->assertStringContainsString('Другого номера', (string) J::phoneAnswer(self::q('Подскажите, пожалуйста, другой номер телефона, по этому не можем дозвониться.'), $pool));
        $this->assertStringContainsString('a@b.ru', (string) J::phoneAnswer(self::q('Ваш телефон не отвечает, как с вами связаться?'), $pool));
        $this->assertNotNull(J::phoneAnswer(self::q('Не удалось дозвониться до вас'), $pool));
        $this->assertNull(J::phoneAnswer(self::q('Укажите ваш номер телефона'), $pool));
        $this->assertNull(J::phoneAnswer(self::q('Подскажите другой номер телефона'), (object) ['pool' => 'personal', 'is_personal' => 1, 'email' => 'a@b.ru']));
    }

    public function test_requisites_card_with_stamp(): void
    {
        $s = (object) ['organization_name' => 'ООО "РЭМ"', 'organization_inn' => '7814013379', 'email' => 'a@b.ru'];
        $this->assertNotNull(J::requisitesAnswer(self::q('Просим отправить карточку с печатью вашей организации.'), $s));
        $this->assertNotNull(J::requisitesAnswer(self::q('Направьте, пожалуйста, карту организации, либо укажите регион'), $s));
        $this->assertNull(J::requisitesAnswer(self::q('Какая длина ремня?'), $s));
    }
}
