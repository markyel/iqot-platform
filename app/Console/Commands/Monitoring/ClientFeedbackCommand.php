<?php

namespace App\Console\Commands\Monitoring;

use App\Services\Monitoring\ClientFeedback;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Отметки заказчиков (ClientFeedback): resolve — итоги строгих перепроверок (каждые 10 мин);
 * report — сводка накопленных ошибок для разбора качества поиска (раздела в админке нет — решение владельца).
 */
class ClientFeedbackCommand extends Command
{
    protected $signature = 'monitoring:feedback {action=resolve : resolve|report} {--days=90 : Окно отчёта}';

    protected $description = 'Отметки заказчиков по мониторингу: итоги перепроверок и отчёт об ошибках';

    public function handle(): int
    {
        if ($this->argument('action') === 'report') {
            return $this->report();
        }
        $r = (new ClientFeedback())->resolve();
        if (array_sum($r) > 0) {
            $this->info('Итоги: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }

    private function report(): int
    {
        $rows = DB::table('mp_client_feedback')->where('created_at', '>=', now()->subDays((int) $this->option('days')))->get();
        if ($rows->isEmpty()) {
            $this->line('Отметок нет.');

            return self::SUCCESS;
        }
        $this->line('По отметке и итогу:');
        foreach ($rows->groupBy(fn ($r) => $r->verdict . ' → ' . $r->status) as $k => $g) {
            $this->line(sprintf('  %-34s %d', $k, $g->count()));
        }
        $errors = $rows->whereIn('verdict', ClientFeedback::REJECT);
        $snap = fn ($r) => json_decode((string) $r->snapshot, true) ?: [];
        $this->line('Ошибки по способу сопоставления:');
        foreach ($errors->groupBy(fn ($r) => $snap($r)['listing']['match_method'] ?? ($r->kp_offer_id ? 'kp' : '?')) as $k => $g) {
            $this->line(sprintf('  %-20s %d (подтверждено %d)', $k, $g->count(), $g->where('status', 'confirmed')->count()));
        }
        $this->line('Ошибки по сайтам (топ-15):');
        foreach ($errors->groupBy(fn ($r) => $snap($r)['listing']['domain'] ?? '—')->sortByDesc(fn ($g) => $g->count())->take(15) as $k => $g) {
            $this->line(sprintf('  %-32s %d', $k, $g->count()));
        }
        $this->line('Не подтверждённые перепроверкой (последние 20):');
        foreach ($errors->where('status', 'not_confirmed')->sortByDesc('id')->take(20) as $r) {
            $s = $snap($r);
            $this->line(sprintf('  fb_%d %s | %s | %s | %s', $r->id, $r->verdict, mb_substr((string) ($s['item']['name'] ?? ''), 0, 50),
                $s['listing']['url'] ?? '', mb_substr((string) $r->comment, 0, 60)));
        }

        return self::SUCCESS;
    }
}
