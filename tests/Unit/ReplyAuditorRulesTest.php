<?php

namespace Tests\Unit;

use App\Services\Questions\ReplyAuditor as A;
use PHPUnit\Framework\TestCase;

class ReplyAuditorRulesTest extends TestCase
{
    public function test_answer_text_strips_greeting_signature_quote(): void
    {
        $body = "Приветствую,\n\nГород: Санкт-Петербург. Укажите цену со склада.\n\nС уважением,\nКотов\n\n---\nRef: 72X29\n\n8 декабря 2026 г., 16:15, <a@b.ru>:\n> вопрос";
        $this->assertSame('Город: Санкт-Петербург. Укажите цену со склада.', A::answerText($body));
    }

    public function test_rule_issues(): void
    {
        $this->assertSame([], A::ruleIssues('Город: Казань. Укажите цену со склада.', 'https://etm.ru', 'a@etm.ru'));
        $this->assertContains('generic_no_info', A::ruleIssues('К сожалению, запрошенной информации у нас нет.', null, null));
        $this->assertNotEmpty(array_filter(A::ruleIssues('Адрес: ул. Примерная, д. 1', null, null), fn ($i) => str_starts_with($i, 'placeholder')));
        $this->assertNotEmpty(array_filter(A::ruleIssues('Позиция есть на https://www.mylift.ru/?code=M1', null, null), fn ($i) => str_starts_with($i, 'leak')));
        $this->assertContains('own_site_link: etm.ru', A::ruleIssues('Для ориентира: https://www.etm.ru/cat/1', 'https://etm.ru', null));
        $this->assertSame([], A::ruleIssues('Для ориентира: https://promelektrica.ru/3ua59', 'https://etm.ru', 'a@etm.ru'));
    }
}
