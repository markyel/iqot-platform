<?php

namespace App\Console\Commands;

use App\Services\Ops\OpsAlerter;
use App\Services\Senders\MailRoutes;
use App\Support\Mail\MailService;
use Illuminate\Console\Command;

/** Ночная оценка «домен ящиков → почтовая служба получателя» — см. App\Services\Senders\MailRoutes. */
class RouteGuard extends Command
{
    protected $signature = 'emails:route-guard {--dry-run : только показать, ничего не записывать}';

    protected $description = 'Почта: каким службам с каких доменов писать (автомат вместо ручного списка Mail.ru)';

    public function handle(MailRoutes $routes, OpsAlerter $alerter): int
    {
        if (MailRoutes::mode() === 'off') {
            $this->warn('Автомат выключен (EMAILS_ROUTE_GUARD=off).');

            return self::SUCCESS;
        }
        $snap = $routes->run((bool) $this->option('dry-run'));
        $on = $snap['mode'] === 'on';

        foreach ($snap['services'] as $service => $s) {
            if ($s['letters'] < 30 && array_filter($s['rows'], fn ($r) => $r['status'] !== 'active') === []) {
                continue;
            }
            $this->info(sprintf('%s — писем %d%s%s', MailService::label((string) $service), $s['letters'],
                $s['bench'] !== null ? ", обычно отвечают {$s['bench']}%" : '', $s['closed'] ? ' — ОТКАЗЫВАЕТ ПОЧТИ ВСЕМ НАШИМ ДОМЕНАМ' : ''));
            foreach ($s['rows'] as $domain => $r) {
                if ($r['status'] !== 'active' || $r['verdict'] !== 'ok') {
                    $this->line(sprintf('  %-18s писем %4d, отказов %5.1f%%, ответов %s — %s%s', $domain, $r['n'], $r['spam_pct'],
                        $r['reply_pct'] !== null ? $r['reply_pct'] . '%' : '—', self::word($r), $r['why'] ? ': ' . $r['why'] : ''));
                }
            }
        }
        $this->info(count($snap['changes']) . ' изменений' . ($on ? '' : ' (режим наблюдения — не применены)')
            . ($snap['enforced'] ? "; пауз «поставщик × домен»: {$snap['enforced']['pairs']}, снято писем из очереди: {$snap['enforced']['cancelled']}" : ''));

        if ($on) {
            $lines = array_map(fn ($c) => sprintf('%s → %s: %s (%s)', e($c['domain']), e(MailService::label($c['service'])),
                ['paused' => 'остановлено', 'trial' => 'проба', 'active' => 'возвращено'][$c['to']] ?? $c['to'], e((string) $c['reason'])), $snap['changes']);
            if ($lines !== []) {
                $alerter->send("✉️ <b>IQOT: почтовые службы</b>\n" . implode("\n", array_slice($lines, 0, 25)));
            }
            $short = array_keys(array_filter($snap['services'], fn ($s) => $s['short']));
            $short !== []
                ? $alerter->alert('mail_routes:short', 'Почти не осталось доменов для: ' . implode(', ', array_map(fn ($s) => MailService::label((string) $s), $short)) . '. Нужны ящики на новых доменах.')
                : $alerter->resolve('mail_routes:short', 'Доменов для всех почтовых служб хватает.');
        }

        return self::SUCCESS;
    }

    private static function word(array $r): string
    {
        return match (true) {
            $r['watch_only'] => 'только наблюдаем',
            $r['status'] === 'paused' => 'остановить до ' . substr((string) $r['until'], 0, 10),
            $r['status'] === 'trial' => 'проба',
            default => 'оставлен',
        };
    }
}
