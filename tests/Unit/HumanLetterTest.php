<?php

namespace Tests\Unit;

use App\Services\Generate\HumanLetter;
use App\Services\Generate\HumanManner;
use App\Services\Generate\HumanNumber;
use App\Services\Senders\IncomingEmailRouter;
use Tests\TestCase;

class HumanLetterTest extends TestCase
{
    private const ITEM = ['name' => 'Замок дверей шахты левый (новый)', 'brand' => 'SCHINDLER', 'article' => '0411E.06.05.090-01', 'quantity' => '2.000', 'unit' => 'шт', 'description' => null];

    private function letter(int $id, array $item = [], string $number = '1712/341', string $key = 'k'): array
    {
        return HumanLetter::compose(['id' => $id, 'sender_full_name' => 'Иванов Пётр Сергеевич', 'organization_name' => 'ООО Ромашка'], [$item + self::ITEM], $number, $key);
    }

    public function test_every_letter_has_number_in_text_and_subject_item_and_quantity(): void
    {
        for ($id = 1; $id <= 600; $id++) {
            $l = $this->letter($id, [], '1712/341', (string) $id);
            $this->assertSame(1, substr_count($l['text'], '1712/341'), "ящик {$id}:\n{$l['text']}");
            $this->assertStringContainsString('1712/341', $l['subject']);
            $this->assertStringContainsStringIgnoringCase('замок дверей шахты левый', $l['text']);
            $this->assertStringContainsString('0411E.06.05.090-01', $l['text']);
            $this->assertMatchesRegularExpression('/2 ?шт/u', $l['text']);
            $this->assertStringContainsString('Schindler', $l['text']);
            $this->assertDoesNotMatchRegularExpression('/[{}]|\.\.|\?\?|::| ,|\(\)/u', $l['text'], $l['text']);
            $this->assertStringNotContainsString('<table', $l['html']);
        }
    }

    public function test_mailbox_manner_is_stable_and_differs_between_mailboxes(): void
    {
        $this->assertSame($this->letter(7), $this->letter(7));
        $all = [];
        for ($id = 1; $id <= 200; $id++) {
            $all[md5(str_replace('1712/341', '', $this->letter($id)['html']))] = true;
        }
        $this->assertGreaterThan(190, count($all));
    }

    public function test_alias_letter_has_no_number(): void
    {
        for ($id = 1; $id <= 200; $id++) {
            $l = $this->letter($id, [], '');
            $this->assertDoesNotMatchRegularExpression('/запрос\s*\.|заявк[аеи]\s*[.,]|\{n\}|№/iu', $l['text'], $l['text']);
            $this->assertNotSame('', $l['subject']);
        }
    }

    public function test_site_letters_keep_link_and_site_price(): void
    {
        $l = $this->letter(5, ['name' => 'Плата ML65X — на вашем сайте 48 941 ₽', 'article' => 'ML65X', 'description' => 'Цена на сайте: 48 941 ₽, в наличии. Страница: https://lift.ru/a-1.html']);
        $this->assertStringContainsString('https://lift.ru/a-1.html', $l['text']);
        $this->assertStringContainsString('48 941 руб', $l['text']);
        $this->assertStringNotContainsString('на вашем сайте 48', $l['subject']);
        $l = $this->letter(5, ['description' => 'Товар на вашем сайте (цена не указана): https://lift.ru/b']);
        $this->assertStringContainsString('https://lift.ru/b', $l['text']);
        $this->assertStringNotContainsString('не указана):', $l['text']);
        $l = $this->letter(5, ['description' => 'Длина 2 м. Похожую позицию нашли у вас на сайте: https://lift.ru/c']);
        $this->assertStringContainsString('Длина 2 м', $l['text']);
        $this->assertSame(1, substr_count($l['text'], 'https://lift.ru/c'));
    }

    public function test_each_mailbox_has_its_own_numbering(): void
    {
        $date = \Illuminate\Support\Carbon::parse('2026-12-17 10:00');
        $shapes = $first = [];
        for ($id = 1; $id <= 120; $id++) {
            $s = ['id' => $id, 'sender_full_name' => ['Иванов Пётр Сергеевич', 'Белова Анна Игоревна', 'Отдел закупок'][$id % 3], 'organization_name' => ['ООО Ромашка', 'АО "Дом Сервис"', null][$id % 3]];
            $a = HumanNumber::format($s, 0, 1, $date);
            $b = HumanNumber::format($s, 1, 2, $date);
            $this->assertNotSame($a, $b);
            $this->assertGreaterThanOrEqual(5, strlen($a), $a);
            $this->assertMatchesRegularExpression('/^[А-ЯЁ\d\/._-]+$/u', $a);
            $this->assertDoesNotMatchRegularExpression('/^\d+$/', $a);
            $first[$a] = true;
            $shape = preg_replace('/\d/', '9', $a);
            $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
        }
        $this->assertGreaterThan(110, count($first));
        $this->assertGreaterThan(50, count($shapes));
        $this->assertLessThanOrEqual(10, max($shapes));
    }

    public function test_number_is_found_only_as_a_whole(): void
    {
        $f = [IncomingEmailRouter::class, 'mentionsNumber'];
        $this->assertTrue($f('Re: Заявка №214/26 замок', '214/26'));
        $this->assertTrue($f('по заявке СН-214.', 'СН-214'));
        $this->assertTrue($f('Re: Запрос 17.12/3 ', '17.12/3'));
        $this->assertFalse($f('тел. 495 214-26-35', '214-26'));
        $this->assertFalse($f('заявка 1214/26', '214/26'));
        $this->assertFalse($f('заявка 17.12/31', '17.12/3'));
        $this->assertTrue($f('Ref: A7434-882233', 'A7434')); // прежняя метка с суффиксом поставщика
    }

    public function test_style_decision(): void
    {
        config(['services.email_generate.human.domains' => ['new.ru']]);
        $this->assertTrue(HumanLetter::decide(1, 'a@new.ru', 'main', null));
        $this->assertFalse(HumanLetter::decide(2, 'a@old.ru', 'main', null));
        $this->assertTrue(HumanLetter::decide(1, 'a@old.ru', 'main', 'human'));
        $this->assertFalse(HumanLetter::decide(1, 'a@new.ru', 'main', 'template'));
        $this->assertTrue(HumanLetter::decide(2, 'a@old.ru', 'alias', null));
        $this->assertFalse(HumanLetter::decide(3, 'a@old.ru', 'alias', null));
    }

    public function test_reply_uses_same_manner(): void
    {
        $r = HumanLetter::reply(['id' => 9, 'sender_full_name' => 'Иванов Пётр Сергеевич'], "Нужна цена за метр.\nСпасибо.", '1712/341');
        $this->assertStringContainsString('Нужна цена за метр.', $r['text']);
        $this->assertStringContainsString('1712/341', $r['text']);
        $this->assertNotSame([], (new HumanManner(9))->greeting());
    }
}
