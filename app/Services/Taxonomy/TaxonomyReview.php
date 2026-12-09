<?php

namespace App\Services\Taxonomy;

use App\Services\Api\OpenAIClassifierClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Еженедельный обзор таксономии (09.12.2026, решение владельца). Сигналы за период (по умолчанию 30 дней) без ИИ:
 * кандидаты, позиции в «Разном», позиции на проверке, исправления модератора, пул и цены по паре тип × область,
 * отказы поставщиков «не наш профиль» по типу, неиспользуемые типы; затем ИИ сводит их в предложения (создать /
 * разделить / объединить / переименовать / ключевые слова). Ничего не применяет — решение за владельцем.
 */
class TaxonomyReview
{
    /** Порог для «создать тип/область»: позиций и разных заявок/клиентов у кандидата за период. */
    private const MIN_ITEMS = 3;
    private const MIN_CLIENTS = 2;

    public function __construct(private readonly ?OpenAIClassifierClient $ai = null)
    {
    }

    /** @return array{id:int, signals:array, proposals:array, report:string} */
    public function run(int $days = 30, bool $withAi = true): array
    {
        $to = now();
        $from = now()->subDays($days);
        $signals = $this->signals($from, $to);
        $proposals = $withAi && $this->ai?->isConfigured() ? $this->propose($signals) : [];
        $report = $this->render($signals, $proposals, $from, $to);
        $id = DB::table('taxonomy_reviews')->insertGetId([
            'period_from' => $from, 'period_to' => $to, 'created_at' => now(), 'updated_at' => now(),
            'signals' => json_encode($signals, JSON_UNESCAPED_UNICODE), 'proposals' => json_encode($proposals, JSON_UNESCAPED_UNICODE),
            'report' => $report,
        ]);

        return ['id' => $id, 'signals' => $signals, 'proposals' => $proposals, 'report' => $report];
    }

    public function signals(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $r = DB::connection('reports');
        $types = $r->table('product_types as t')->leftJoin('product_types as g', 'g.id', '=', 't.parent_id')
            ->where('t.is_leaf', 1)->where('t.is_active', 1)->get(['t.id', 't.name', 'g.name as group_name'])->keyBy('id');
        $domains = $r->table('application_domains')->where('is_active', 1)->pluck('name', 'id');
        $tname = fn ($id) => $id ? (($types[$id]->name ?? "#{$id}")) : '—';
        $miscId = (int) $r->table('product_types')->where('slug', 'misc')->value('id');

        // 1. Кандидаты: позиции за период.
        $cands = [];
        foreach (DB::table('taxonomy_candidates as c')->join('taxonomy_candidate_items as i', 'i.candidate_id', '=', 'c.id')
            ->where('c.status', 'open')->whereBetween('i.created_at', [$from, $to])
            ->groupBy('c.id', 'c.kind', 'c.name', 'c.group_name')
            ->selectRaw('c.id, c.kind, c.name, c.group_name, COUNT(*) n, COUNT(DISTINCT COALESCE(i.client, i.id)) clients,
                COUNT(DISTINCT CONCAT(COALESCE(i.ref_table, ""), ":", COALESCE(i.ref_id, i.id))) refs, SUM(i.fit = "none") none_fit')
            ->orderByDesc('n')->limit(60)->get() as $c) {
            $items = DB::table('taxonomy_candidate_items')->where('candidate_id', $c->id)->whereBetween('created_at', [$from, $to])
                ->orderByDesc('id')->limit(6)->get(['item_name', 'source', 'assigned_type_id', 'assigned_domain_id']);
            $cands[] = ['id' => $c->id, 'kind' => $c->kind, 'name' => $c->name, 'group' => $c->group_name, 'items' => (int) $c->n,
                'clients' => (int) $c->clients, 'none_fit' => (int) $c->none_fit,
                'meets_threshold' => (int) $c->n >= self::MIN_ITEMS && (int) $c->clients >= self::MIN_CLIENTS,
                'examples' => $items->map(fn ($x) => $x->item_name . ' [' . $x->source . ' → ' . $tname($x->assigned_type_id)
                    . ' / ' . ($domains[$x->assigned_domain_id] ?? '—') . ']')->all()];
        }

        // Позиции заявок клиентов (не мониторинг) за период.
        $clientItems = fn () => $r->table('request_items as ri')->join('requests as rq', 'rq.id', '=', 'ri.request_id')
            ->where(fn ($q) => $q->whereNull('rq.source')->orWhere('rq.source', '!=', 'monitoring'))
            ->whereBetween('ri.created_at', [$from, $to]);

        // 2. «Разное».
        $misc = $clientItems()->where('ri.product_type_id', $miscId)->limit(15)->pluck('ri.name')->all();
        $miscCount = $clientItems()->where('ri.product_type_id', $miscId)->count();

        // 3. На проверке (низкая уверенность / неточный тип) — по типу.
        $review = [];
        foreach ($clientItems()->where('ri.classification_needs_review', 1)->groupBy('ri.product_type_id')
            ->selectRaw('ri.product_type_id pt, COUNT(*) n')->orderByDesc('n')->limit(20)->get() as $x) {
            $review[] = ['type' => $tname($x->pt), 'items' => (int) $x->n];
        }

        // 4. Исправления модератора (API).
        $moder = [];
        foreach (DB::table('request_items_staging')->where('classification_source', 'moderator')->whereBetween('updated_at', [$from, $to])
            ->groupBy('product_type_id')->selectRaw('product_type_id pt, COUNT(*) n, MIN(name) example')->orderByDesc('n')->limit(20)->get() as $x) {
            $moder[] = ['to_type' => $tname($x->pt), 'items' => (int) $x->n, 'example' => $x->example];
        }

        // 5. Пул и цены по паре тип × область (позиции клиентов за период).
        $pairs = [];
        foreach ($clientItems()->groupBy('ri.product_type_id', 'ri.domain_id')
            ->selectRaw('ri.product_type_id pt, ri.domain_id dm, COUNT(*) n,
                SUM(EXISTS (SELECT 1 FROM request_item_responses x WHERE x.request_item_id = ri.id AND x.email_queue_id IS NOT NULL)) asked,
                SUM(COALESCE(ri.offers_count, 0) >= 3) priced3')
            ->orderByDesc('n')->limit(40)->get() as $x) {
            $sup = ($x->pt && $x->dm) ? $r->table('supplier_product_types as spt')
                ->join('supplier_domains as sd', fn ($j) => $j->on('sd.supplier_id', '=', 'spt.supplier_id')->where('sd.domain_id', '=', $x->dm)->where('sd.is_included', '=', 1))
                ->join('suppliers as s', 's.id', '=', 'spt.supplier_id')->where('s.is_active', 1)
                ->where('spt.product_type_id', $x->pt)->where('spt.is_included', 1)->distinct()->count('spt.supplier_id') : null;
            $pairs[] = ['type' => $tname($x->pt), 'domain' => $domains[$x->dm] ?? '—', 'items' => (int) $x->n,
                'without_letters' => (int) $x->n - (int) $x->asked, 'with_3_prices' => (int) $x->priced3, 'suppliers' => $sup];
        }

        // 6. Отказы «не наш профиль» (карма по ответам) по типу.
        $karma = [];
        foreach ($r->table('supplier_product_types')->whereBetween('last_signal_at', [$from, $to])->groupBy('product_type_id')
            ->selectRaw('product_type_id pt, SUM(negative_signals) neg, SUM(positive_signals) pos, COUNT(*) sup')
            ->havingRaw('SUM(negative_signals) > 0')->orderByDesc('neg')->limit(15)->get() as $x) {
            $karma[] = ['type' => $tname($x->pt), 'negative' => (int) $x->neg, 'positive' => (int) $x->pos, 'suppliers' => (int) $x->sup];
        }

        // 7. Неиспользуемые типы: ни позиций заявок, ни товаров мониторинга за 90 дней.
        $used = $r->table('request_items')->where('created_at', '>=', now()->subDays(90))->whereNotNull('product_type_id')
            ->distinct()->pluck('product_type_id')->map(fn ($v) => (int) $v)->all();
        $usedMon = DB::table('mp_products')->whereNotNull('product_type_id')->distinct()->pluck('product_type_id')->map(fn ($v) => (int) $v)->all();
        $unused = [];
        foreach ($types as $id => $t) {
            if (!in_array((int) $id, $used, true) && !in_array((int) $id, $usedMon, true)) {
                $unused[$t->group_name ?? '—'][] = $t->name;
            }
        }

        // 8. Позиции по областям.
        $byDomain = [];
        foreach ($clientItems()->groupBy('ri.domain_id')->selectRaw('ri.domain_id dm, COUNT(*) n')->orderByDesc('n')->get() as $x) {
            $byDomain[$domains[$x->dm] ?? '—'] = (int) $x->n;
        }

        return ['candidates' => $cands, 'misc' => ['count' => $miscCount, 'examples' => $misc], 'needs_review' => $review,
            'moderator_fixes' => $moder, 'pairs' => $pairs, 'not_our_profile' => $karma, 'unused_90d' => $unused,
            'items_by_domain' => $byDomain, 'thresholds' => ['min_items' => self::MIN_ITEMS, 'min_clients' => self::MIN_CLIENTS]];
    }

    /** @return array<int,array<string,mixed>> */
    private function propose(array $signals): array
    {
        $r = DB::connection('reports');
        $tree = '';
        foreach ($r->table('product_types as g')->where('g.is_leaf', 0)->where('g.is_active', 1)->orderBy('g.sort_order')->get(['g.id', 'g.name']) as $g) {
            $tree .= "[{$g->name}] " . $r->table('product_types')->where('parent_id', $g->id)->where('is_active', 1)->orderBy('sort_order')->pluck('name')->implode('; ') . "\n";
        }
        $domains = $r->table('application_domains')->where('is_active', 1)->orderBy('sort_order')->pluck('name')->implode('; ');
        $system = "Ты куратор таксономии закупочной платформы. Тип товара — что за товар (конечный тип = набор поставщиков, которые его продают). "
            . "Область — отрасль, у которой свои поставщики запчастей. По сигналам за период предложи изменения таксономии. Правила:\n"
            . "- create_type — только если у кандидата meets_threshold=true или позиции клиентов без пула/в «Разном» явно одного вида; укажи group (существующую или новую), keywords.\n"
            . "- create_domain — только если есть позиции отрасли со своими поставщиками и её нет среди областей.\n"
            . "- split_type — тип слишком широкий: много отказов «не наш профиль» или разные по поставщикам товары в одном типе.\n"
            . "- merge_types / rename_type / add_keywords — по необходимости.\n"
            . "Не предлагай лишнего: если оснований нет — пустой список. Каждое предложение — с reason (по-русски, 1–2 предложения) и evidence (цифры из сигналов).\n"
            . "JSON: {\"proposals\":[{\"action\":\"create_type|create_domain|split_type|merge_types|rename_type|add_keywords\",\"name\":\"\",\"group\":\"\",\"types\":[],\"keywords\":[],\"reason\":\"\",\"evidence\":\"\"}]}";
        $user = "Текущее дерево:\n{$tree}\nОбласти: {$domains}\n\nСигналы:\n" . json_encode($signals, JSON_UNESCAPED_UNICODE);
        try {
            $res = $this->ai->jsonCompletion($this->ai->modelFull(), $system, mb_substr($user, 0, 60000), 3000);

            return array_values(array_filter((array) ($res['proposals'] ?? []), 'is_array'));
        } catch (\Throwable $e) {
            Log::warning('TaxonomyReview: предложения не получены', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return [];
        }
    }

    public function render(array $s, array $proposals, \DateTimeInterface $from, \DateTimeInterface $to): string
    {
        $L = [];
        $L[] = 'Обзор таксономии за ' . $from->format('d.m.Y') . ' — ' . $to->format('d.m.Y');
        $L[] = '';
        $L[] = '1. Кандидаты (позиция легла не точно): ' . count($s['candidates']);
        foreach ($s['candidates'] as $c) {
            $L[] = sprintf('   %s «%s»%s — позиций %d, клиентов %d%s', $c['kind'] === 'domain' ? 'область' : 'тип', $c['name'],
                $c['group'] ? " в «{$c['group']}»" : '', $c['items'], $c['clients'], $c['meets_threshold'] ? ' — ПОРОГ' : '');
            foreach (array_slice($c['examples'], 0, 3) as $e) {
                $L[] = '      · ' . $e;
            }
        }
        $L[] = '2. В «Разном»: ' . $s['misc']['count'] . ($s['misc']['examples'] ? ' — ' . implode('; ', array_slice($s['misc']['examples'], 0, 5)) : '');
        $L[] = '3. На проверке по типам: ' . (implode(', ', array_map(fn ($x) => "{$x['type']} {$x['items']}", $s['needs_review'])) ?: 'нет');
        $L[] = '4. Исправления модератора: ' . (implode(', ', array_map(fn ($x) => "{$x['to_type']} {$x['items']}", $s['moderator_fixes'])) ?: 'нет');
        $L[] = '5. Тип × область (позиций / без писем / с 3 ценами / поставщиков в пуле):';
        foreach (array_slice($s['pairs'], 0, 20) as $p) {
            $L[] = sprintf('   %s × %s: %d / %d / %d / %s', $p['type'], $p['domain'], $p['items'], $p['without_letters'], $p['with_3_prices'], $p['suppliers'] ?? '—');
        }
        $L[] = '6. «Не наш профиль» по типам: ' . (implode(', ', array_map(fn ($x) => "{$x['type']} −{$x['negative']}/+{$x['positive']}", $s['not_our_profile'])) ?: 'нет');
        $L[] = '7. Типов без позиций за 90 дней: ' . array_sum(array_map('count', $s['unused_90d']));
        $L[] = '8. Позиции по областям: ' . (implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($s['items_by_domain']), $s['items_by_domain'])) ?: 'нет');
        $L[] = '';
        $L[] = 'Предложения: ' . (count($proposals) ?: 'нет');
        foreach ($proposals as $i => $p) {
            $L[] = sprintf('  %d) %s «%s»%s%s — %s [%s]', $i + 1, $p['action'] ?? '?', $p['name'] ?? '', !empty($p['group']) ? " в «{$p['group']}»" : '',
                !empty($p['types']) ? ' (' . implode(', ', (array) $p['types']) . ')' : '', $p['reason'] ?? '', $p['evidence'] ?? '');
        }

        return implode("\n", $L);
    }
}
