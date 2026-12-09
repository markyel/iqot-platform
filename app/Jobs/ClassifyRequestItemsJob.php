<?php

namespace App\Jobs;

use App\Models\RequestItem;
use App\Services\Api\OpenAIClassifierClient;
use App\Services\Requests\ItemClassifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Тип и область позиций заявки кабинета без классификации (09.12.2026): ручные позиции кабинета приходили без типа —
 * REQ-20261209-3813 (болт) одобрили, а пул не собрался. Ставится при создании заявки; при одобрении RequestSyncService
 * повторяет то же синхронно для оставшихся без типа. Позиции, у которых тип уже есть (выбрал клиент), не трогаем.
 */
class ClassifyRequestItemsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 190; // воркер generate: --timeout=200

    public function __construct(private readonly int $requestId)
    {
        $this->onQueue('generate');
    }

    public function handle(): void
    {
        self::classifyMissing($this->requestId);
    }

    /** @return int позиций, получивших тип */
    public static function classifyMissing(int $requestId): int
    {
        $items = RequestItem::query()->where('request_id', $requestId)->whereNull('product_type_id')->get();
        if ($items->isEmpty()) {
            return 0;
        }
        $input = [];
        foreach ($items as $it) {
            $input[$it->id] = ['name' => (string) $it->name, 'brand' => $it->brand, 'article' => $it->article, 'category' => $it->category];
        }
        $res = (new ItemClassifier(app(OpenAIClassifierClient::class)))->classify($input);
        $userId = \App\Models\Request::query()->whereKey($requestId)->value('user_id');
        $n = 0;
        foreach ($items as $it) {
            $c = $res[$it->id] ?? null;
            if ($c === null) {
                continue;
            }
            \App\Services\Taxonomy\TaxonomyCandidates::record($c, $input[$it->id], 'cabinet', 'request_items', (int) $it->id, $userId ? "user:{$userId}" : null);
            $it->update([
                'product_type_id' => $c['product_type_id'],
                'domain_id' => $it->domain_id ?? $c['domain_id'],
                'type_confidence' => $c['type_confidence'],
                'domain_confidence' => $it->domain_id ? $it->domain_confidence : $c['domain_confidence'],
                'classification_needs_review' => $c['needs_review'],
            ]);
            $n += $c['product_type_id'] ? 1 : 0;
        }

        return $n;
    }
}
