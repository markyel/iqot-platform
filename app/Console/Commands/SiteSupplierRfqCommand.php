<?php

namespace App\Console\Commands;

use App\Services\Generate\SiteSupplierRfq;
use Illuminate\Console\Command;

/**
 * Шаг 0 по заявке клиента: письма поставщикам, на чьих сайтах мониторинг нашёл запрошенную позицию (SiteSupplierRfq).
 */
class SiteSupplierRfqCommand extends Command
{
    protected $signature = 'emails:site-rfq
        {--dry-run : Показать план без писем}
        {--request= : Только эта заявка}
        {--limit= : Потолок писем за прогон}
        {--force : Запустить при выключенном флаге}';

    protected $description = 'Шаг 0: запрос КП поставщикам, на чьих сайтах мониторинг нашёл позицию заявки';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (!$dry && !$this->option('force') && !config('services.site_rfq.enabled', false)) {
            $this->warn('emails:site-rfq выключен (EMAILS_SITE_RFQ_ENABLED=false). --dry-run/--force для ручного прогона.');

            return self::SUCCESS;
        }
        $limit = (int) ($this->option('limit') ?: config('services.site_rfq.max_letters_per_run', 150));
        $r = (new SiteSupplierRfq())->run($dry, $this->option('request') ? (int) $this->option('request') : null, $limit);
        foreach ($r['plan'] as $line) {
            $this->line('  ' . $line);
        }
        $this->info(sprintf('Шаг 0: позиций %d, поставщиков с сайтов %d, писем %d (со ссылкой %d)%s%s',
            $r['items'], $r['suppliers'], $r['letters'], $r['with_link'], $dry ? ' [dry-run]' : '',
            $r['skipped'] ? ', пропуски ' . json_encode($r['skipped'], JSON_UNESCAPED_UNICODE) : ''));

        return self::SUCCESS;
    }
}
