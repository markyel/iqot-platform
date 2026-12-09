<?php

namespace App\Console\Commands;

use App\Services\Api\OpenAIClassifierClient;
use App\Services\Taxonomy\TaxonomyReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Еженедельный обзор таксономии (TaxonomyReview): сигналы + предложения ИИ, сохраняется в taxonomy_reviews.
 * --show — последний обзор без нового прогона (его читает запланированная задача разбора для владельца).
 */
class TaxonomyReviewCommand extends Command
{
    protected $signature = 'taxonomy:review {--days=30 : Период сигналов} {--no-ai : Без предложений ИИ} {--show : Показать последний обзор}';

    protected $description = 'Обзор таксономии: кандидаты, «Разное», пул по типам, отказы — и предложения изменений';

    public function handle(): int
    {
        if ($this->option('show')) {
            $r = DB::table('taxonomy_reviews')->orderByDesc('id')->first();
            $this->line($r ? "Обзор #{$r->id} от {$r->created_at}\n\n{$r->report}" : 'Обзоров ещё не было.');

            return self::SUCCESS;
        }
        $res = (new TaxonomyReview(app(OpenAIClassifierClient::class)))->run((int) $this->option('days'), !$this->option('no-ai'));
        $this->line("Обзор #{$res['id']}\n\n{$res['report']}");

        return self::SUCCESS;
    }
}
