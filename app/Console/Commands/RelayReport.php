<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Сравнение почтовых релеев (17.12.2026): доставка и ответы писем рассылки по узлу, через который они ушли
 * (email_queue.email_service_response.relay). Узел выбирается по номеру письма, а не по получателю или ящику, —
 * группы сопоставимы. Отказ привязываем к письму по ящику и адресу из отбойника: последнее письмо до него.
 */
class RelayReport extends Command
{
    protected $signature = 'emails:relay-report
        {--from= : с какого момента отправки, UTC (по умолчанию — 14 дней)}
        {--min-age=0 : только письма старше N часов, чтобы ответы успели прийти}';

    protected $description = 'Почта: доставка и ответы по релеям';

    public function handle(): int
    {
        $db = DB::connection('reports');
        $from = $this->option('from') ? Carbon::parse((string) $this->option('from')) : now()->subDays(14);
        $to = now()->subHours(max(0, (int) $this->option('min-age')));

        $stats = [];
        $byPair = [];
        $db->table('email_queue')->whereBetween('sent_at', [$from, $to])->whereNotNull('email_service_response')
            ->selectRaw("id, sender_id, to_email, sent_at, replied_at, JSON_UNQUOTE(JSON_EXTRACT(email_service_response, '$.relay')) relay")
            ->orderBy('id')->chunk(5000, function ($rows) use (&$stats, &$byPair) {
                foreach ($rows as $r) {
                    if ($r->relay === null || $r->relay === 'null') {
                        continue; // до 17.12.2026 узел не записывали
                    }
                    $stats[$r->relay] ??= ['sent' => 0, 'replied' => 0, 'spam' => 0, 'other' => 0];
                    $stats[$r->relay]['sent']++;
                    $stats[$r->relay]['replied'] += $r->replied_at !== null ? 1 : 0;
                    $byPair[$r->sender_id . '|' . mb_strtolower((string) $r->to_email)][] = [$r->sent_at, $r->relay];
                }
            });
        if ($stats === []) {
            $this->warn('Писем с записанным релеем за период нет.');

            return self::SUCCESS;
        }

        $bounces = $db->table('unidentified_emails')->where('reason', 'bounce')->where('created_at', '>=', $from)
            ->whereNotNull('failed_recipient')->get(['sender_id', 'failed_recipient', 'bounce_reason', 'created_at']);
        foreach ($bounces as $b) {
            // «Временно» — сервер ещё повторит доставку, письмо не потеряно.
            // «Копия» — отклонена пересылка у адресата, само письмо дошло.
            if (in_array($b->bounce_reason, ['temporary', 'forwarded'], true)) {
                continue;
            }
            $relay = self::relayOf($byPair[$b->sender_id . '|' . mb_strtolower((string) $b->failed_recipient)] ?? [], (string) $b->created_at);
            if ($relay !== null) {
                $stats[$relay][$b->bounce_reason === 'spam' ? 'spam' : 'other']++;
            }
        }

        ksort($stats);
        $pct = fn (int $n, int $of) => $n . ' (' . number_format($of ? 100 * $n / $of : 0, 1, ',', '') . '%)';
        $this->table(['релей', 'отправлено', 'дошло', 'спам-отказы', 'прочие отказы', 'ответили'], array_map(
            fn ($relay, $s) => [$relay, $s['sent'], $pct(max(0, $s['sent'] - $s['spam'] - $s['other']), $s['sent']),
                $pct($s['spam'], $s['sent']), $pct($s['other'], $s['sent']), $pct($s['replied'], $s['sent'])],
            array_keys($stats), $stats
        ));
        $this->line("Письма {$from} — {$to} UTC. «Дошло» — без отказа; попавшее в папку «Спам» тоже считается дошедшим (проверка папки — emails:delivery-probe --relay=…).");

        return self::SUCCESS;
    }

    /**
     * Релей последнего письма, отправленного до отбойника.
     *
     * @param array<int, array{0: string, 1: string}> $letters [sent_at, relay] по возрастанию
     */
    public static function relayOf(array $letters, string $bouncedAt): ?string
    {
        $relay = null;
        foreach ($letters as [$sentAt, $r]) {
            // Часы БД и приложения расходятся на минуты, отбойник приходит через секунды.
            if (strtotime($sentAt) <= strtotime($bouncedAt) + 300) {
                $relay = $r;
            }
        }

        return $relay;
    }
}