<?php

namespace Tests\Unit;

use App\Services\Admin\RequestFunnel;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class RequestFunnelTest extends TestCase
{
    private function row(array $o = []): array
    {
        return $o + ['closed' => false, 'max_reach' => false, 'priced' => 0, 'target' => 4, 'sent' => 0, 'pending' => 0, 'pool' => 1,
            'alias' => false, 'type' => 'Датчики', 'left' => 1, 'left_rotation' => 0, 'left_shared' => 0, 'plannable' => true, 'boost_round' => 0, 'next' => '28.12 07:30 МСК'];
    }

    public function test_verdict_names_the_reason(): void
    {
        $text = fn (array $o) => RequestFunnel::verdict($this->row($o))['text'];
        $this->assertStringContainsString('ни одного поставщика', $text(['pool' => 0, 'left' => 0]));
        $this->assertStringContainsString('ящик заявки уже писал', $text(['left_rotation' => 1]));
        $this->assertStringContainsString('Осталось спросить 2 — в плане 28.12 07:30 МСК, ещё 1 ждут', $text(['left' => 3, 'left_rotation' => 1]));
        $this->assertStringContainsString('Из них 1 — общие для многих', $text(['left' => 2, 'left_shared' => 1]));
        $this->assertStringContainsString('Цель набрана: цен 6 из 4', $text(['priced' => 6, 'sent' => 22]));
        $this->assertStringContainsString('Тип товара не определён', $text(['type' => null]));
        $this->assertStringContainsString('дожим', $text(['left' => 0, 'sent' => 7]));
        $this->assertStringNotContainsString('Цель набрана', $text(['priced' => 6, 'max_reach' => true]));
        $this->assertSame('bad', RequestFunnel::verdict($this->row())['tone']);
    }

    public function test_next_plan_skips_weekend(): void
    {
        $fri = CarbonImmutable::parse('2026-12-25 14:00', 'Europe/Moscow');
        $this->assertSame('28.12 07:30 МСК', RequestFunnel::nextPlan($fri, false));
        $this->assertSame('25.12 13:00 МСК', RequestFunnel::nextPlan($fri->setTime(9, 0), true));
        $this->assertSame('28.12 07:30 МСК', RequestFunnel::nextPlan($fri->setTime(9, 0), false));
    }

    public function test_letter_kind(): void
    {
        $this->assertSame('price', RequestFunnel::letterKind('replied', true, ['auto_reply', 'offer']));
        $this->assertSame('question', RequestFunnel::letterKind('replied', false, ['auto_reply', 'mixed']));
        $this->assertSame('rejection', RequestFunnel::letterKind('replied', false, ['rejection']));
        $this->assertSame('auto', RequestFunnel::letterKind('replied', false, ['auto_reply']));
        $this->assertSame('reply', RequestFunnel::letterKind('replied', false, ['']));
        $this->assertSame('pending', RequestFunnel::letterKind('pending', false, []));
        $this->assertSame('sent', RequestFunnel::letterKind('sent', false, []));
    }

    public function test_outside_reason(): void
    {
        $s = (object) ['is_active' => 1, 'notify_email' => 1, 'email' => 'a@b.ru'];
        $this->assertStringContainsString('типа товара', RequestFunnel::outsideReason($s, true, false, false));
        $this->assertStringContainsString('области', RequestFunnel::outsideReason($s, false, true, false));
        $this->assertStringContainsString('не торгует', RequestFunnel::outsideReason($s, false, false, true));
        $s->is_active = 0;
        $this->assertSame('выключен', RequestFunnel::outsideReason($s, true, false, false));
    }
}
