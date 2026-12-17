<?php

namespace Tests\Unit;

use App\Services\Senders\MailRoutes;
use App\Support\Mail\MailService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MailRoutesTest extends TestCase
{
    private static function d(int $n, int $spam, float $reply, int $refusers = 5): array
    {
        return ['n' => $n, 'spam' => $spam, 'aged' => $n, 'replied' => (int) round($n * $reply),
            'spam_to' => array_map(fn ($i) => "a{$i}@x.ru", range(1, max(1, min($spam, $refusers))))];
    }

    private static function verdicts(array $j): array
    {
        return array_map(fn ($r) => $r['verdict'], $j['rows']);
    }

    public function test_service_by_mx(): void
    {
        $this->assertSame('yandex', MailService::fromMx('zavod.ru', 'mx.yandex.net.'));
        $this->assertSame('mailru', MailService::fromMx('zavod.ru', 'emx.mail.ru'));
        $this->assertSame('regru', MailService::fromMx('zavod.ru', 'mx1.hosting.reg.ru'));
        $this->assertSame(MailService::OWN, MailService::fromMx('zavod.ru', 'mail.zavod.ru'));
        $this->assertSame(MailService::DEAD, MailService::fromMx('zavod.ru', '.'));
        $this->assertSame('spaceweb.ru', MailService::fromMx('zavod.ru', 'mx1.spaceweb.ru'));
    }

    public function test_spam_rejections_stop_only_bad_domains(): void
    {
        $j = MailRoutes::judge(['old.ru' => self::d(40, 31, 0.0), 'few.ru' => self::d(6, 5, 0), 'good.ru' => self::d(60, 1, 0.2)],
            [], [], ['old.ru' => 5, 'few.ru' => 1, 'good.ru' => 6, 'good2.ru' => 4], [], []);
        $this->assertSame(['old.ru' => 'bad', 'few.ru' => 'ok', 'good.ru' => 'ok'], self::verdicts($j));
        $this->assertFalse($j['closed']);
    }

    /** Один адрес с личным фильтром — не решение службы (stableserver.net 17.12.2026: 112 отказов от одного поставщика). */
    public function test_single_refuser_is_not_a_service_decision(): void
    {
        $j = MailRoutes::judge(['a.ru' => self::d(40, 38, 0, 1), 'b.ru' => self::d(40, 36, 0, 1)], [], [], ['a.ru' => 5, 'b.ru' => 5, 'c.ru' => 9], [], []);
        $this->assertFalse($j['closed']);
        $this->assertSame(['a.ru' => 'ok', 'b.ru' => 'ok'], self::verdicts($j));
    }

    /** Mail.ru 17.12.2026: без tocorpmail.site остаётся один крупный домен — эталона для него нет, а ящиков мало. */
    public function test_needs_several_domains_to_compare_and_enough_mailboxes(): void
    {
        $by = ['eespc.ru' => self::d(421, 0, 0.171), 'tocorpmail.site' => self::d(584, 14, 0.104), 'stroy-lift.ru' => self::d(114, 0, 0.298), 'doclift.ru' => self::d(27, 0, 0.37), '24tavily.ru' => self::d(31, 0, 0.065)];
        $boxes = ['eespc.ru' => 4, 'tocorpmail.site' => 6, 'stroy-lift.ru' => 1, 'doclift.ru' => 1];
        $v = fn (int $need) => self::verdicts(MailRoutes::judge($by, [], [], $boxes, [], ['min_mailboxes' => $need]));
        $this->assertSame('bad', $v(5)['tocorpmail.site']);
        $this->assertSame('ok', $v(5)['eespc.ru']);
        $this->assertSame('kept', $v(9)['tocorpmail.site']);
    }

    /** Данные 17.12.2026: Яндекс отказов не даёт, но письма Sprinthost лежат в «Спаме». */
    public function test_silent_spam_is_seen_by_replies(): void
    {
        $by = ['postserve.ru' => self::d(404, 0, 0.22), 'mailnex.ru' => self::d(290, 0, 0.293), 'mailnova.ru' => self::d(257, 0, 0.331),
            'fastmailr.ru' => self::d(263, 0, 0.259), 'mailico.ru' => self::d(235, 0, 0.247), 'postboxpro.ru' => self::d(232, 0, 0.276),
            'wwwsend.ru' => self::d(239, 0, 0.105), 'interrnet.ru' => self::d(160, 0, 0.15), 'mailserve.ru' => self::d(152, 0, 0.125),
            'metoer.ru' => self::d(140, 0, 0.093), 'tocorpmail.site' => self::d(43, 0, 0), 'tomailbox.ru' => self::d(68, 0, 0.191),
            'eespc.online' => self::d(715, 0, 0.097)];
        $j = MailRoutes::judge($by, ['eespc.online' => true], [], array_fill_keys(array_keys($by), 6), [], []);
        $bad = array_keys(array_filter(self::verdicts($j), fn ($v) => $v === 'bad'));
        sort($bad);
        $this->assertSame(['eespc.online', 'interrnet.ru', 'mailserve.ru', 'metoer.ru', 'tocorpmail.site', 'wwwsend.ru'], $bad);
        $this->assertGreaterThan(25, $j['bench']);

        // Контрольное письмо дошло во «Входящие» — за редкие ответы не останавливаем.
        $j = MailRoutes::judge($by, ['eespc.online' => true], ['tocorpmail.site' => ['inbox'], 'wwwsend.ru' => ['spam']], array_fill_keys(array_keys($by), 6), [], []);
        $this->assertSame(['ok', 'bad'], [$j['rows']['tocorpmail.site']['verdict'], $j['rows']['wwwsend.ru']['verdict']]);
    }

    public function test_service_refusing_everyone_is_closed_without_pauses(): void
    {
        $j = MailRoutes::judge(['a.ru' => self::d(20, 19, 0), 'b.ru' => self::d(20, 16, 0), 'c.ru' => self::d(9, 9, 0)], [], [], ['a.ru' => 3, 'b.ru' => 3, 'c.ru' => 3], [], []);
        $this->assertTrue($j['closed']);
        $this->assertSame(['ok', 'ok', 'ok'], array_values(self::verdicts($j)));
    }

    public function test_service_is_never_left_without_senders(): void
    {
        $by = ['a.ru' => self::d(100, 30, 0.1), 'b.ru' => self::d(100, 8, 0.1), 'clean.ru' => self::d(50, 0, 0.1)];
        $j = MailRoutes::judge($by, [], [], ['a.ru' => 5, 'b.ru' => 5, 'clean.ru' => 2], [], []);
        $this->assertSame(['a.ru' => 'bad', 'b.ru' => 'kept', 'clean.ru' => 'ok'], self::verdicts($j)); // менее плохой остаётся
        $this->assertTrue($j['short']);
    }

    public function test_pause_trial_and_return(): void
    {
        $now = Carbon::parse('2026-12-17 06:50:00');
        $ok = ['verdict' => 'ok', 'reason' => null, 'n' => 0, 'spam' => 0];
        $p = MailRoutes::transition(null, ['verdict' => 'bad', 'reason' => 'x'] + $ok, [], 0, $now, []);
        $this->assertSame(['paused', 1, '2026-12-31 06:50:00'], [$p['status'], $p['strikes'], $p['paused_until']]);
        $this->assertNull(MailRoutes::transition(null, $ok, [], 0, $now, []));

        $route = (object) ['status' => 'paused', 'strikes' => 1, 'paused_until' => '2026-12-31 06:50:00', 'changed_at' => '2026-12-17 06:50:00', 'trial_started_at' => null];
        $this->assertNull(MailRoutes::transition($route, $ok, [], 0, $now, []));
        $later = Carbon::parse('2027-01-01 06:50:00');
        $this->assertSame('trial', MailRoutes::transition($route, $ok, ['inbox'], 0, $later, [])['status']);
        $this->assertNull(MailRoutes::transition($route, $ok, [], 3, $later, [])); // очередь на пробу
        $again = MailRoutes::transition($route, $ok, ['spam'], 0, $later, []);
        $this->assertSame(['paused', 2, '2027-01-31 06:50:00'], [$again['status'], $again['strikes'], $again['paused_until']]);

        $trial = (object) ['status' => 'trial', 'strikes' => 1, 'paused_until' => null, 'changed_at' => '2027-01-01 06:50:00', 'trial_started_at' => '2027-01-01 06:50:00'];
        $this->assertNull(MailRoutes::transition($trial, ['n' => 4] + $ok, [], 1, Carbon::parse('2027-01-06'), []));
        $this->assertSame('active', MailRoutes::transition($trial, ['n' => 11] + $ok, ['inbox'], 1, Carbon::parse('2027-01-06'), [])['status']);
        $this->assertSame('paused', MailRoutes::transition($trial, ['n' => 5, 'spam' => 2] + $ok, [], 1, Carbon::parse('2027-01-03'), [])['status']);
    }
}
