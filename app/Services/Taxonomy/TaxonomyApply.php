<?php

namespace App\Services\Taxonomy;

use App\Jobs\DiscoverFromCampaignJob;
use App\Services\Api\OpenAIClassifierClient;
use App\Services\Generate\SupplierTargetingService;
use App\Services\Requests\ItemClassifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Применение одобренных владельцем изменений таксономии (09.12.2026). Каждое действие: правка таксономии → перенос
 * затронутых позиций (заявки API и кабинета, товары мониторинга, память категорий клиента) → переоценка поставщиков:
 *   1) по истории — кто давал цены по перенесённым позициям, привязывается к новому типу/области сразу;
 *   2) проверка сайта — поставщики соседних типов той же группы/области: DiscoverFromCampaignJob (ИИ смотрит сайт и
 *      расширяет привязки, только если поставщик этим торгует);
 *   3) поиск новых в Яндексе по нескольким перенесённым позициям (дальше — план дня и «дожим»).
 * Результат пишется в taxonomy_changes. dry-run — только подсчёт, без записи.
 */
class TaxonomyApply
{
    private const SITE_CHECK_MAX = 100;
    private const SEARCH_ITEMS_MAX = 5;

    private bool $dry = false;
    private array $log = [];

    public function dryRun(bool $dry = true): self
    {
        $this->dry = $dry;

        return $this;
    }

    // ───────────────────────────── действия ─────────────────────────────

    /** Новый конечный тип из кандидатов. @param int[] $candidateIds */
    public function createType(string $name, string $group, array $keywords, array $candidateIds, ?int $domainId = null): array
    {
        $r = DB::connection('reports');
        $groupId = $this->groupId($group);
        $typeId = $this->dry ? 0 : $this->insertType($name, $groupId, $keywords);
        $moved = $this->moveCandidateItems($candidateIds, $typeId, $domainId);
        $this->resolveCandidates($candidateIds, 'accepted', ['type_id' => $typeId]);
        $siblings = $r->table('product_types')->where('parent_id', $groupId)->where('is_active', 1)->where('id', '!=', $typeId)->pluck('id')->all();
        $domains = $domainId ? [$domainId] : array_values(array_unique(array_filter($moved['domains'])));
        $reeval = $this->reevaluate($typeId, $domains, $moved['report_items'], array_merge($siblings, $moved['old_types']), $moved['search_items']);

        return $this->finish('create_type', compact('name', 'group', 'keywords', 'candidateIds', 'domainId'), ['type_id' => $typeId] + $moved['stats'] + $reeval);
    }

    /** Новая область из кандидатов. @param int[] $candidateIds */
    public function createDomain(string $name, array $keywords, array $candidateIds): array
    {
        $domainId = $this->dry ? 0 : $this->insertDomain($name, $keywords);
        $moved = $this->moveCandidateItems($candidateIds, null, $domainId);
        $this->resolveCandidates($candidateIds, 'accepted', ['domain_id' => $domainId]);
        $types = array_values(array_unique(array_filter($moved['types'])));
        $reeval = ['history_links' => 0, 'site_checks' => 0, 'searched' => 0];
        foreach ($types as $t) {
            $x = $this->reevaluate((int) $t, [$domainId], $moved['report_items'], [(int) $t], $moved['search_items'], domainOnly: true);
            foreach ($x as $k => $v) {
                $reeval[$k] = ($reeval[$k] ?? 0) + $v;
            }
        }

        return $this->finish('create_domain', compact('name', 'keywords', 'candidateIds'), ['domain_id' => $domainId] + $moved['stats'] + $reeval);
    }

    /** Объединить тип в другой: позиции, память категорий, привязки поставщиков (карма складывается). */
    public function mergeTypes(int $from, int $into): array
    {
        $r = DB::connection('reports');
        $stats = $this->countTypeUsage($from);
        if (!$this->dry) {
            DB::transaction(function () use ($r, $from, $into) {
                $r->table('request_items')->where('product_type_id', $from)->update(['product_type_id' => $into]);
                DB::table('request_items_staging')->where('product_type_id', $from)->update(['product_type_id' => $into]);
                DB::table('request_items')->where('product_type_id', $from)->update(['product_type_id' => $into]);
                DB::table('mp_products')->where('product_type_id', $from)->update(['product_type_id' => $into]);
                foreach (DB::table('client_category_candidates')->where('product_type_id', $from)->get() as $c) {
                    $dup = DB::table('client_category_candidates')->where('client_category_id', $c->client_category_id)
                        ->where('product_type_id', $into)->where('domain_id', $c->domain_id)->first();
                    if ($dup) {
                        DB::table('client_category_candidates')->where('id', $dup->id)->update(['hit_count' => $dup->hit_count + $c->hit_count]);
                        DB::table('client_category_candidates')->where('id', $c->id)->delete();
                    } else {
                        DB::table('client_category_candidates')->where('id', $c->id)->update(['product_type_id' => $into]);
                    }
                }
                $r->statement('INSERT INTO supplier_product_types (supplier_id, product_type_id, is_included, source, confidence, is_manual,
                        positive_signals, negative_signals, discovery_hits, last_signal_at, created_at, updated_at)
                    SELECT supplier_id, ?, is_included, source, confidence, is_manual, positive_signals, negative_signals, discovery_hits,
                        last_signal_at, NOW(), NOW() FROM supplier_product_types WHERE product_type_id = ?
                    ON DUPLICATE KEY UPDATE positive_signals = supplier_product_types.positive_signals + VALUES(positive_signals),
                        negative_signals = supplier_product_types.negative_signals + VALUES(negative_signals),
                        is_included = GREATEST(supplier_product_types.is_included, VALUES(is_included)), updated_at = NOW()', [$into, $from]);
                $kw = $this->mergeKeywords($into, $r->table('product_types')->where('id', $from)->value('keywords'));
                $r->table('product_types')->where('id', $into)->update(['keywords' => $kw, 'updated_at' => now()]);
                $r->table('product_types')->where('id', $from)->update(['is_active' => 0, 'updated_at' => now()]);
            });
        }

        return $this->finish('merge_types', compact('from', 'into'), $stats);
    }

    /**
     * Разделить тип: новые подтипы в той же группе, позиции переклассифицируются по всему дереву, поставщики старого
     * типа — по истории цен на позиции каждого подтипа, остальные — проверкой сайта под каждый подтип.
     *
     * @param array<int,array{name:string,keywords:array<int,string>}> $parts
     */
    public function splitType(int $typeId, array $parts, int $itemLimit = 3000): array
    {
        $r = DB::connection('reports');
        $old = $r->table('product_types')->where('id', $typeId)->first();
        $stats = $this->countTypeUsage($typeId);
        if ($this->dry) {
            return $this->finish('split_type', compact('typeId', 'parts'), $stats + ['parts' => count($parts)]);
        }
        $newIds = [];
        foreach ($parts as $p) {
            $newIds[] = $this->insertType($p['name'], (int) $old->parent_id, $p['keywords']);
        }
        $r->table('product_types')->where('id', $typeId)->update(['is_active' => 0, 'updated_at' => now()]);
        // Переклассификация позиций заявок старого типа (теперь его в дереве нет — модель выберет из подтипов и прочих).
        $items = $r->table('request_items')->where('product_type_id', $typeId)->orderByDesc('id')->limit($itemLimit)->get(['id', 'name', 'brand', 'article', 'category']);
        $res = (new ItemClassifier(app(OpenAIClassifierClient::class)))->classify(
            $items->mapWithKeys(fn ($i) => [$i->id => (array) $i])->all());
        $byType = [];
        foreach ($res as $id => $c) {
            if ($c['product_type_id']) {
                $r->table('request_items')->where('id', $id)->update(['product_type_id' => $c['product_type_id'], 'classification_needs_review' => $c['needs_review'] ? 1 : 0]);
                $byType[(int) $c['product_type_id']][] = (int) $id;
            }
        }
        // Товары мониторинга и позиции на модерации старого типа — на проверку тем же классификатором при следующем проходе:
        // снимаем тип (ClassifyMonitoringCategoriesJob/модерация назначат заново).
        DB::table('mp_products')->where('product_type_id', $typeId)->update(['product_type_id' => null]);
        DB::table('request_items_staging')->where('product_type_id', $typeId)->where('item_status', 'classified')->update(['product_type_id' => null, 'needs_review' => 1]);
        $reeval = ['history_links' => 0, 'site_checks' => 0, 'searched' => 0];
        $oldSuppliers = $r->table('supplier_product_types')->where('product_type_id', $typeId)->where('is_included', 1)->pluck('supplier_id')->all();
        foreach ($newIds as $nid) {
            $x = $this->reevaluate($nid, [], $byType[$nid] ?? [], [$typeId], [], restrictSuppliers: $oldSuppliers);
            foreach ($x as $k => $v) {
                $reeval[$k] += $v;
            }
        }

        return $this->finish('split_type', compact('typeId', 'parts'), $stats + ['new_type_ids' => $newIds,
            'reclassified' => array_map('count', $byType)] + $reeval);
    }

    public function renameType(int $typeId, string $name, array $keywords = []): array
    {
        if (!$this->dry) {
            DB::connection('reports')->table('product_types')->where('id', $typeId)->update(['name' => $name, 'updated_at' => now()]
                + ($keywords ? ['keywords' => $this->mergeKeywords($typeId, null, $keywords)] : []));
        }

        return $this->finish('rename_type', compact('typeId', 'name', 'keywords'), []);
    }

    public function addKeywords(int $typeId, array $keywords): array
    {
        if (!$this->dry) {
            DB::connection('reports')->table('product_types')->where('id', $typeId)->update(['keywords' => $this->mergeKeywords($typeId, null, $keywords), 'updated_at' => now()]);
        }

        return $this->finish('add_keywords', compact('typeId', 'keywords'), []);
    }

    /** @param int[] $candidateIds */
    public function rejectCandidates(array $candidateIds, ?string $reason = null): array
    {
        $this->resolveCandidates($candidateIds, 'rejected', ['reason' => $reason]);

        return $this->finish('reject_candidates', compact('candidateIds', 'reason'), []);
    }

    // ───────────────────────────── перенос позиций ─────────────────────────────

    /**
     * Позиции кандидатов → новый тип и/или область.
     *
     * @return array{report_items:int[], search_items:array, domains:int[], types:int[], old_types:int[], stats:array}
     */
    private function moveCandidateItems(array $candidateIds, ?int $typeId, ?int $domainId): array
    {
        $r = DB::connection('reports');
        $out = ['report_items' => [], 'search_items' => [], 'domains' => [], 'types' => [], 'old_types' => [],
            'stats' => ['staging' => 0, 'cabinet' => 0, 'report_items' => 0, 'mon_categories' => 0, 'mon_products' => 0]];
        $set = fn (array $row) => array_filter(['product_type_id' => $typeId, 'domain_id' => $domainId], fn ($v) => $v !== null) + $row;
        foreach (DB::table('taxonomy_candidate_items')->whereIn('candidate_id', $candidateIds)->get() as $ci) {
            $out['old_types'][] = (int) $ci->assigned_type_id;
            $out['domains'][] = (int) $ci->assigned_domain_id;
            $out['types'][] = (int) $ci->assigned_type_id;
            $reportId = null;
            if ($ci->ref_table === 'request_items_staging' && $ci->ref_id) {
                $st = DB::table('request_items_staging')->where('id', $ci->ref_id)->first(['id', 'promoted_request_item_id']);
                if ($st) {
                    $out['stats']['staging']++;
                    $this->dry || DB::table('request_items_staging')->where('id', $st->id)->update($set([]));
                    $reportId = $st->promoted_request_item_id ? (int) $st->promoted_request_item_id : null;
                }
            } elseif ($ci->ref_table === 'request_items' && $ci->ref_id) {
                $it = DB::table('request_items as i')->join('requests as q', 'q.id', '=', 'i.request_id')->where('i.id', $ci->ref_id)
                    ->first(['i.id', 'i.position_number', 'q.main_db_request_id']);
                if ($it) {
                    $out['stats']['cabinet']++;
                    $this->dry || DB::table('request_items')->where('id', $it->id)->update($set([]));
                    if ($it->main_db_request_id) {
                        $reportId = (int) ($r->table('request_items')->where('request_id', $it->main_db_request_id)->where('position_number', $it->position_number)->value('id') ?? 0) ?: null;
                    }
                }
            } elseif ($ci->ref_table === 'client_categories' && $ci->ref_id) {
                $out['stats']['mon_categories']++;
                if (!$this->dry) {
                    $cand = ['client_category_id' => $ci->ref_id, 'product_type_id' => $typeId ?? $ci->assigned_type_id, 'domain_id' => $domainId ?? $ci->assigned_domain_id];
                    if ($cand['product_type_id']) {
                        DB::table('client_category_candidates')->updateOrInsert($cand, ['priority' => 1, 'confidence' => 0.95, 'source' => 'manual',
                            'is_active' => 1, 'updated_at' => now(), 'created_at' => now()]);
                    }
                    $out['stats']['mon_products'] += DB::table('mp_products as p')->join('program_items as pi', 'pi.product_id', '=', 'p.id')
                        ->where('pi.client_category_id', $ci->ref_id)
                        ->update(array_combine(array_map(fn ($k) => "p.{$k}", array_keys($set([]))), array_values($set([]))) + ['p.updated_at' => now()]);
                }
            }
            if ($reportId) {
                $out['stats']['report_items']++;
                $out['report_items'][] = $reportId;
                $this->dry || $r->table('request_items')->where('id', $reportId)->update($set([]));
            }
            if (count($out['search_items']) < self::SEARCH_ITEMS_MAX && trim((string) $ci->item_name) !== '') {
                $out['search_items'][] = ['id' => $reportId ?? 0, 'name' => $ci->item_name, 'brand' => $ci->brand, 'article' => $ci->article,
                    'product_type_id' => $typeId, 'domain_id' => $domainId ?? ($ci->assigned_domain_id ?: null)];
            }
        }

        return $out;
    }

    // ───────────────────────────── переоценка поставщиков ─────────────────────────────

    /**
     * @param int[] $domains области для привязки и отбора соседей
     * @param int[] $reportItems позиции reports с историей ответов
     * @param int[] $neighborTypes соседние/прежние типы — чьих поставщиков проверяем по сайту
     * @param int[]|null $restrictSuppliers проверять только этих (разделение типа)
     * @return array{history_links:int, site_checks:int, searched:int}
     */
    private function reevaluate(int $typeId, array $domains, array $reportItems, array $neighborTypes, array $searchItems,
        bool $domainOnly = false, ?array $restrictSuppliers = null): array
    {
        $r = DB::connection('reports');
        $out = ['history_links' => 0, 'site_checks' => 0, 'searched' => 0];
        $now = now();
        // 1. История: давал цену по этим позициям → привязать.
        $priced = $reportItems === [] ? [] : $r->table('request_item_responses')->whereIn('request_item_id', $reportItems)
            ->where(fn ($q) => $q->whereNotNull('price_per_unit')->orWhereNotNull('total_price'))->distinct()->pluck('supplier_id')->map(fn ($v) => (int) $v)->all();
        foreach ($priced as $sid) {
            $out['history_links']++;
            if ($this->dry) {
                continue;
            }
            if (!$domainOnly) {
                $r->statement('INSERT INTO supplier_product_types (supplier_id, product_type_id, is_included, source, confidence, positive_signals, last_signal_at, created_at, updated_at)
                    VALUES (?, ?, 1, "response_positive", 1.00, 1, NOW(), NOW(), NOW())
                    ON DUPLICATE KEY UPDATE is_included = 1, positive_signals = positive_signals + 1, last_signal_at = NOW(), updated_at = NOW()', [$sid, $typeId]);
            }
            foreach ($domains as $d) {
                $r->statement('INSERT INTO supplier_domains (supplier_id, domain_id, is_included, source, confidence, positive_signals, created_at, updated_at)
                    VALUES (?, ?, 1, "response_positive", 1.00, 1, NOW(), NOW())
                    ON DUPLICATE KEY UPDATE is_included = 1, positive_signals = positive_signals + 1, updated_at = NOW()', [$sid, $d]);
            }
        }
        // 2. Проверка сайта: поставщики соседних/прежних типов (в тех же областях), ещё не привязанные.
        if (!$domainOnly && $neighborTypes !== []) {
            $q = $r->table('suppliers as s')->join('supplier_product_types as spt', 'spt.supplier_id', '=', 's.id')
                ->whereIn('spt.product_type_id', array_unique($neighborTypes))->where('spt.is_included', 1)
                ->where('s.is_active', 1)->whereNotNull('s.website')->where('s.website', '!=', '')
                ->whereNotIn('s.id', $priced ?: [0])
                ->whereNotExists(fn ($w) => $w->from('supplier_product_types as x')->whereColumn('x.supplier_id', 's.id')->where('x.product_type_id', $typeId));
            if ($domains !== []) {
                $q->whereExists(fn ($w) => $w->from('supplier_domains as sd')->whereColumn('sd.supplier_id', 's.id')->whereIn('sd.domain_id', $domains)->where('sd.is_included', 1));
            }
            if ($restrictSuppliers !== null) {
                $q->whereIn('s.id', $restrictSuppliers ?: [0]);
            }
            foreach ($q->distinct()->limit(self::SITE_CHECK_MAX)->pluck('s.website') as $site) {
                $out['site_checks']++;
                $this->dry || DiscoverFromCampaignJob::dispatch((string) $site, $typeId, $domains[0] ?? null);
            }
        }
        // 3. Поиск новых в Яндексе по нескольким позициям.
        if (!$this->dry && $searchItems !== []) {
            $svc = SupplierTargetingService::make();
            foreach (array_slice($searchItems, 0, self::SEARCH_ITEMS_MAX) as $it) {
                $searched = 0;
                $found = $svc->searchWith($it, trim($it['name'] . ' ' . ($it['brand'] ?? '') . ' купить оптом'), $searched);
                if ($searched === 0) {
                    break;
                }
                $out['searched']++;
                $hosts = [];
                foreach ($found as $f) {
                    $hosts[(string) $f['host']] ??= $f['url'];
                }
                foreach (array_slice($hosts, 0, 10) as $url) {
                    DiscoverFromCampaignJob::dispatch((string) $url, $typeId, $it['domain_id'] ?? ($domains[0] ?? null));
                }
            }
        }

        return $out;
    }

    // ───────────────────────────── служебное ─────────────────────────────

    private function groupId(string $group): int
    {
        $r = DB::connection('reports');
        $id = ctype_digit($group) ? (int) $group : (int) ($r->table('product_types')->where('is_leaf', 0)->where('name', $group)->value('id') ?? 0);
        if ($id > 0 || $this->dry) {
            return $id;
        }

        return (int) $r->table('product_types')->insertGetId(['slug' => $this->uniqueSlug('product_types', 'g-' . Str::slug($group)), 'name' => $group,
            'parent_id' => null, 'keywords' => json_encode([]), 'is_leaf' => 0, 'is_active' => 1, 'status' => 'active', 'created_by' => 'manual',
            'sort_order' => 900, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function insertType(string $name, int $groupId, array $keywords): int
    {
        return (int) DB::connection('reports')->table('product_types')->insertGetId(['slug' => $this->uniqueSlug('product_types', Str::slug($name)),
            'name' => $name, 'parent_id' => $groupId, 'keywords' => json_encode(array_values(array_unique($keywords)), JSON_UNESCAPED_UNICODE),
            'is_leaf' => 1, 'is_active' => 1, 'status' => 'active', 'created_by' => 'manual', 'sort_order' => $groupId * 100 + 95,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function insertDomain(string $name, array $keywords): int
    {
        return (int) DB::connection('reports')->table('application_domains')->insertGetId(['slug' => $this->uniqueSlug('application_domains', Str::slug($name)),
            'name' => $name, 'parent_id' => null, 'keywords' => json_encode(array_values(array_unique($keywords)), JSON_UNESCAPED_UNICODE),
            'is_active' => 1, 'status' => 'active', 'created_by' => 'manual', 'sort_order' => 900, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Слаг, которого ещё нет (09.12.2026: совпадение слага затёрло группу дверей). */
    private function uniqueSlug(string $table, string $base): string
    {
        $base = $base !== '' ? mb_substr($base, 0, 90) : 'item';
        $slug = $base;
        for ($i = 2; DB::connection('reports')->table($table)->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    private function mergeKeywords(int $typeId, ?string $extraJson, array $extra = []): string
    {
        $cur = json_decode((string) DB::connection('reports')->table('product_types')->where('id', $typeId)->value('keywords'), true) ?: [];
        $add = array_merge(json_decode((string) $extraJson, true) ?: [], $extra);

        return json_encode(array_values(array_unique(array_merge($cur, $add))), JSON_UNESCAPED_UNICODE);
    }

    private function countTypeUsage(int $typeId): array
    {
        return [
            'report_items' => DB::connection('reports')->table('request_items')->where('product_type_id', $typeId)->count(),
            'staging' => DB::table('request_items_staging')->where('product_type_id', $typeId)->count(),
            'mon_products' => DB::table('mp_products')->where('product_type_id', $typeId)->count(),
            'suppliers' => DB::connection('reports')->table('supplier_product_types')->where('product_type_id', $typeId)->where('is_included', 1)->count(),
        ];
    }

    private function resolveCandidates(array $ids, string $status, array $resolution): void
    {
        if ($this->dry || $ids === []) {
            return;
        }
        DB::table('taxonomy_candidates')->whereIn('id', $ids)->update(['status' => $status,
            'resolution' => json_encode($resolution + ['at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
    }

    private function finish(string $action, array $params, array $result): array
    {
        if (!$this->dry) {
            DB::table('taxonomy_changes')->insert(['action' => $action, 'params' => json_encode($params, JSON_UNESCAPED_UNICODE),
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'created_at' => now()]);
        }

        return ['action' => $action, 'dry_run' => $this->dry] + $result;
    }
}
