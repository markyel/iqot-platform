<?php

namespace App\Console\Commands;

use App\Services\Generate\PoolBoost;
use Illuminate\Console\Command;

/**
 * «Дожим» позиций заявок клиента: пул исчерпан, цен меньше цели — ищем новых поставщиков (PoolBoost).
 */
class PoolBoostCommand extends Command
{
    protected $signature = 'emails:pool-boost
        {--dry-run : Показать кандидатов и запросы без поиска}
        {--force : Запустить при выключенном флаге}';

    protected $description = 'Дожим позиций заявок: поиск новых поставщиков, когда пул исчерпан, а цен меньше цели';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (!$dry && !$this->option('force') && !config('services.pool_boost.enabled', false)) {
            $this->warn('emails:pool-boost выключен (EMAILS_POOL_BOOST_ENABLED=false). --dry-run/--force для ручного прогона.');

            return self::SUCCESS;
        }
        $r = (new PoolBoost())->run($dry);
        foreach ($r['plan'] as $line) {
            $this->line('  ' . $line);
        }
        $this->info(sprintf('Дожим: кандидатов %d, в работу %d, запросов в Яндекс %d, сайтов на проверку %d%s',
            $r['candidates'], $r['boosted'], $r['queries'], $r['sites'], $dry ? ' [dry-run]' : ''));

        return self::SUCCESS;
    }
}
