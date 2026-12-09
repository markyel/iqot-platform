<?php

namespace App\Services\Requests;

use App\Models\ApplicationDomain;
use App\Models\ProductType;
use App\Services\Api\OpenAIClassifierClient;
use Illuminate\Support\Facades\Log;

/**
 * Тип товара и область применения позиций заявки (разбор текста, позиции кабинета). Таксономия 09.12.2026: тип — что за
 * товар; область — отрасль, у которой свои поставщики (запчасть марки/модели отраслевой техники — отраслевая область,
 * обычный товар — «Общепромышленное снабжение»). Модели отдаётся всё дерево (конечные типы с группой и подсказкой —
 * их ~100, отбор по словам терял «сегмент ножа жатки»), пачкой по CHUNK позиций за вызов; id вне списков отбрасываются.
 */
class ItemClassifier
{
    private const CHUNK = 20;

    /** Порог: ниже — позиция помечается «на проверку». */
    private const REVIEW_BELOW = 0.9;

    public function __construct(private readonly OpenAIClassifierClient $ai)
    {
    }

    /**
     * @param array<int|string,array{name:string,brand?:?string,article?:?string,category?:?string,description?:?string}> $items
     * @return array<int|string,array{product_type_id:?int,domain_id:?int,type_confidence:?float,domain_confidence:?float,needs_review:bool,fit:string,suggest_type:?string,suggest_group:?string,suggest_domain:?string}>
     */
    public function classify(array $items): array
    {
        $out = [];
        if ($items === []) {
            return $out;
        }
        $types = ProductType::query()->from('product_types as t')
            ->join('product_types as g', 'g.id', '=', 't.parent_id')
            ->where('t.is_active', 1)->where('t.status', 'active')->where('t.is_leaf', 1)
            ->orderBy('g.sort_order')->orderBy('t.sort_order')
            ->get(['t.id', 't.name', 't.description', 'g.name as group_name']);
        $domains = ApplicationDomain::query()->where('is_active', 1)->where('status', 'active')->orderBy('sort_order')->get(['id', 'name']);
        $typeIds = $types->pluck('id')->map(fn ($v) => (int) $v)->all();
        $domainIds = $domains->pluck('id')->map(fn ($v) => (int) $v)->all();
        $general = (int) (ApplicationDomain::query()->where('slug', 'general-industrial')->value('id') ?? 0);
        $misc = (int) (ProductType::query()->where('slug', 'misc')->where('is_active', 1)->value('id') ?? 0);

        $tree = '';
        foreach ($types->groupBy('group_name') as $group => $leaves) {
            $tree .= "[{$group}]\n";
            foreach ($leaves as $t) {
                $tree .= "  id={$t->id} {$t->name}" . ($t->description ? " — {$t->description}" : '') . "\n";
            }
        }
        $system = "Ты классификатор B2B-товаров для закупок. Для каждой позиции выбери product_type_id (что за товар) и domain_id (отрасль) ТОЛЬКО из списков.\n"
            . "Тип выбирай по тому, у какого поставщика такую вещь покупают. Группы «Лифты…», «Эскалаторы…» и отраслевые (сельхозтехника, автотранспорт и спецтехника, ж/д, котельное, энергетика, нефтегаз, пищевое, медицина) — только для запчастей, специфичных для этой техники; стандартная вещь (контактор, подшипник, болт, фильтр, ремень, кабель, датчик) — в общий тип, даже если она для этой техники.\n"
            . "Область — где позицию покупают: запчасть конкретной марки/модели отраслевой техники — отраслевая область (OTIS, KONE, Schindler, Thyssen, Mitsubishi, Sigma, Fermator, Wittur, ЩЛЗ, МЛМ, КМЗ → Лифты; МТЗ, Кировец, Ростсельмаш, John Deere, Claas → Сельхозтехника; КАМАЗ, ГАЗ, МАЗ → Автотранспорт; JCB, Komatsu, Caterpillar, погрузчики → Спецтехника); обычный товар общего применения — «Общепромышленное снабжение» (id={$general}), даже если клиент из какой-то отрасли.\n"
            . "fit — насколько тип подходит: \"exact\" — тип точно описывает товар; \"approximate\" — выбран ближайший, но товару нужен свой тип; \"none\" — не подходит ни один (тогда product_type_id = null).\n"
            . "Если fit не exact — suggest_type: как назвать недостающий конечный тип (по-русски, коротко, как другие типы) и suggest_group: в какую группу из списка его поставить (или новое название группы).\n"
            . "Если отрасли позиции нет среди областей (а у неё свои поставщики запчастей) — suggest_domain: название такой области; иначе пусто.\n"
            . "confidence — уверенность 0..1 в типе.\n"
            . "Ответ строго JSON: {\"items\":[{\"i\":int,\"product_type_id\":int|null,\"domain_id\":int|null,\"confidence\":number,\"fit\":\"exact|approximate|none\",\"suggest_type\":\"\",\"suggest_group\":\"\",\"suggest_domain\":\"\"}]}.";
        $tail = "\n\nТипы товаров (по группам):\n{$tree}\nОбласти:\n" . $domains->map(fn ($d) => "  id={$d->id} {$d->name}")->implode("\n");

        foreach (array_chunk(array_keys($items), self::CHUNK) as $keys) {
            $user = "Позиции:\n";
            foreach ($keys as $n => $k) {
                $it = $items[$k];
                $user .= "  i={$n}: " . trim((string) $it['name'])
                    . (!empty($it['brand']) ? " | бренд {$it['brand']}" : '') . (!empty($it['article']) ? " | арт. {$it['article']}" : '')
                    . (!empty($it['category']) && $it['category'] !== 'Другое' ? " | категория клиента: {$it['category']}" : '')
                    . (!empty($it['description']) ? ' | ' . mb_substr(trim((string) $it['description']), 0, 400) : '') . "\n";
            }
            try {
                $res = $this->ai->jsonCompletion($this->ai->modelFull(), $system, $user . $tail, 2000);
            } catch (\Throwable $e) {
                Log::warning('ItemClassifier: classification failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
                continue;
            }
            foreach ((array) ($res['items'] ?? []) as $r) {
                $n = (int) ($r['i'] ?? -1);
                if (!isset($keys[$n])) {
                    continue;
                }
                $pt = isset($r['product_type_id']) ? (int) $r['product_type_id'] : null;
                $dm = isset($r['domain_id']) ? (int) $r['domain_id'] : null;
                $pt = $pt !== null && in_array($pt, $typeIds, true) ? $pt : null;
                $dm = $dm !== null && in_array($dm, $domainIds, true) ? $dm : null;
                $conf = round(max(0, min(1, (float) ($r['confidence'] ?? 0))), 2);
                $fit = in_array($r['fit'] ?? null, ['exact', 'approximate', 'none'], true) ? $r['fit'] : ($pt ? 'exact' : 'none');
                if ($pt === null) {
                    // Не подошёл ни один тип — «Разное» и «Общепромышленное», чтобы пул всё равно собирался; позиция — на
                    // проверку, предложение недостающего типа — в кандидаты (решение владельца 09.12.2026).
                    $fit = 'none';
                    $pt = $misc ?: null;
                    $dm ??= $general ?: null;
                    $conf = 0.0;
                }
                $out[$keys[$n]] = [
                    'product_type_id' => $pt,
                    'domain_id' => $dm,
                    'type_confidence' => $pt ? $conf : null,
                    'domain_confidence' => $dm ? $conf : null,
                    'needs_review' => $pt === null || $dm === null || $conf < self::REVIEW_BELOW || $fit !== 'exact',
                    'fit' => $fit,
                    'suggest_type' => trim((string) ($r['suggest_type'] ?? '')) ?: null,
                    'suggest_group' => trim((string) ($r['suggest_group'] ?? '')) ?: null,
                    'suggest_domain' => trim((string) ($r['suggest_domain'] ?? '')) ?: null,
                ];
            }
        }

        return $out;
    }
}
