<?php

namespace App\Console\Commands;

use App\Services\Senders\MailboxReplenisher;
use Illuminate\Console\Command;

/** Резерв ящиков для личных отправителей клиентов (reports.reserved_emails), см. MailboxReplenisher::replenishReserve. */
class ReplenishReserveMailboxes extends Command
{
    protected $signature = 'emails:replenish-reserve {--dry-run}';

    protected $description = 'Резерв ящиков для личных отправителей клиентов: пополнить до цели через API поставщиков';

    public function handle(MailboxReplenisher $replenisher): int
    {
        if (!config('services.personal_senders.reserve_enabled', true) && !$this->option('dry-run')) {
            $this->warn('Пополнение резерва выключено (EMAILS_PERSONAL_RESERVE_ENABLED=false).');

            return self::SUCCESS;
        }
        $r = $replenisher->replenishReserve((bool) $this->option('dry-run'));
        $this->info("Свободно в резерве: {$r['free']} из {$r['target']}");
        foreach ($r['plan'] as $d => $n) {
            $this->line("  план: {$d} — {$n}");
        }
        foreach ($r['created'] as $e) {
            $this->line("  создан: {$e}");
        }
        foreach ($r['errors'] as $e) {
            $this->error("  {$e}");
        }

        return self::SUCCESS;
    }
}
