<?php

namespace App\Services\Requests;

use App\Jobs\ParseRequestTextJob;
use App\Models\Category;
use App\Models\ParseTask;
use App\Services\Api\OpenAIClassifierClient;
use Illuminate\Support\Str;

/**
 * Разбор текста заявки в позиции (админка и кабинет). Заменяет n8n-воркфлоу «parse-request» (n8n выключен 10.2026).
 * Асинхронно, как и раньше: parseRequestAsync() заводит parse_tasks и ставит ParseRequestTextJob, UI опрашивает getTaskStatus().
 *
 * Два шага: (1) ИИ выделяет позиции (название, бренд, артикул, кол-во, ед., категория из справочника);
 * (2) тип товара и область применения — ItemClassifier (всё дерево таксономии, пачками).
 */
class RequestTextParser
{
    private const MAX_ITEMS = 300;

    public function __construct(private readonly OpenAIClassifierClient $ai)
    {
    }

    public function parseRequestAsync(string $text, ?int $userId = null): array
    {
        if (!$this->ai->isConfigured()) {
            return ['success' => false, 'message' => 'ИИ не настроен (OPENAI_CLASSIFIER_*). Обратитесь к администратору.'];
        }
        $taskId = 'parse_' . Str::uuid();
        ParseTask::create(['task_id' => $taskId, 'user_id' => $userId, 'text' => $text, 'status' => ParseTask::STATUS_PENDING]);
        ParseRequestTextJob::dispatch($taskId);

        return ['success' => true, 'task_id' => $taskId, 'message' => 'Задача парсинга запущена'];
    }

    public function getTaskStatus(string $taskId): array
    {
        $task = ParseTask::where('task_id', $taskId)->first();

        return $task ? $task->toApiResponse() : ['success' => false, 'error' => 'Task not found', 'message' => 'Задача не найдена'];
    }

    /** @return array{items: array<int,array<string,mixed>>, items_count: int, has_new_classifications: bool} */
    public function parse(string $text): array
    {
        $items = $this->extract($text);
        foreach ((new ItemClassifier($this->ai))->classify($items) as $k => $c) {
            \App\Services\Taxonomy\TaxonomyCandidates::record($c, $items[$k], 'parser');
            // В позиции для формы — только поля классификации (fit/suggest_* остаются в кандидатах).
            $items[$k] = array_merge($items[$k], array_intersect_key($c, array_flip(['product_type_id', 'domain_id', 'type_confidence', 'domain_confidence', 'needs_review'])));
        }

        return ['items' => array_values($items), 'items_count' => count($items), 'has_new_classifications' => false];
    }

    /** @return array<int,array<string,mixed>> */
    private function extract(string $text): array
    {
        $categories = array_values(Category::getActiveForSelect());
        $system = "Ты разбираешь текст закупочной заявки (B2B: запчасти, оборудование, материалы) на позиции.\n"
            . "Верни строго JSON: {\"items\":[{\"name\":string,\"brand\":string|null,\"article\":string|null,\"quantity\":number,\"unit\":string,\"category\":string}]}.\n"
            . "Правила:\n"
            . "- Одна позиция — один товар. Шапки, итоги, реквизиты, сроки и прочий текст — не позиции.\n"
            . "- name — полное название как в тексте, вместе с характеристиками и артикулом; без номера строки и без количества.\n"
            . "- article — артикул/каталожный номер/модель, если он явно есть; иначе null. brand — производитель, если указан; иначе null.\n"
            . "- quantity — число из текста (по умолчанию 1); unit — единица (шт, м, кг, компл, упак…; по умолчанию «шт»).\n"
            . "- category — ОДНО значение из списка: " . implode(' | ', $categories) . ". Если не подходит ничего — «Другое».\n"
            . "- Ничего не выдумывай: чего нет в тексте — null.";
        $res = $this->ai->jsonCompletion($this->ai->modelFull(), $system, mb_substr($text, 0, 20000), 8000);
        $out = [];
        foreach (array_slice((array) ($res['items'] ?? []), 0, self::MAX_ITEMS) as $it) {
            $name = trim((string) ($it['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $cat = (string) ($it['category'] ?? '');
            $out[] = [
                'index' => count($out) + 1,
                'name' => mb_substr($name, 0, 500),
                'brand' => self::nullable($it['brand'] ?? null, 100),
                'article' => self::nullable($it['article'] ?? null, 100),
                'quantity' => max(1, (int) ceil((float) str_replace(',', '.', (string) ($it['quantity'] ?? 1)))),
                'unit' => self::nullable($it['unit'] ?? null, 50) ?? 'шт',
                'category' => in_array($cat, $categories, true) ? $cat : (in_array('Другое', $categories, true) ? 'Другое' : ($categories[0] ?? 'Другое')),
                'product_type_id' => null,
                'domain_id' => null,
                'type_confidence' => null,
                'domain_confidence' => null,
                'needs_review' => true,
            ];
        }

        return $out;
    }

    private static function nullable(mixed $v, int $max): ?string
    {
        $v = trim((string) ($v ?? ''));

        return $v === '' || in_array(mb_strtolower($v), ['null', 'нет', '-', '—'], true) ? null : mb_substr($v, 0, $max);
    }
}
