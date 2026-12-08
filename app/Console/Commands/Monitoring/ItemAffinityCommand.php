<?php

namespace App\Console\Commands\Monitoring;

use App\Services\Monitoring\ListingItemAffinity;
use Illuminate\Console\Command;

/**
 * Какие страницы товара видит каждая позиция: деталь вместо товара / страница ближе к другой позиции (ListingItemAffinity).
 * Обычно считается в refresh-coverage; команда — для холостого прогона и разового пересчёта.
 */
class ItemAffinityCommand extends Command
{
    protected $signature = 'monitoring:item-affinity {--dry-run : Показать, что изменится} {--product=* : Только эти товары}';

    protected $description = 'Скрыть от позиций страницы-детали и страницы, которые ближе к другой позиции того же товара';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $products = array_map('intval', (array) $this->option('product')) ?: null;
        $r = (new ListingItemAffinity())->recompute($dry, $products);
        foreach ($r['sample'] as $line) {
            $this->line('  ' . $line);
        }
        $this->info(sprintf('Товаров %d, страниц %d, скрытых пар %d (+%d −%d) %s%s', $r['products'], $r['listings'], $r['hidden'],
            $r['added'], $r['removed'], json_encode($r['by_reason'], JSON_UNESCAPED_UNICODE), $dry ? ' [dry-run]' : ''));

        return self::SUCCESS;
    }
}
