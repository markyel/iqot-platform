<?php

namespace App\Services\Generate;

use App\Jobs\DiscoverFromCampaignJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «Дожим» позиций заявок клиента (07.12.2026, решение владельца). Позиция, у которой цен меньше цели, а писем по ней не
 * было wait_days (пул исчерпан или заявка выпала из плана по возрасту), получает раунд поиска новых поставщиков:
 * Яндекс по позиции (раунд 1 — полный запрос, раунд 2 — артикул+бренд или название), найденные сайты, кроме уже
 * опрошенных по позиции, — в DiscoverFromCampaignJob (новый поставщик заводится, известный — расширяется типом товара).
 * Позиция помечается «в дожиме» на plan_days: план дня берёт её, даже если заявка старше окна свежести, и досылает
 * письма появившимся поставщикам. Не больше max_rounds раундов и max_new_per_item сайтов за раунд.
 */
class PoolBoost
{
    private const CONN = 'reports';

    private const PLANNABLE_KEY = 'pool-boost:plannable';

    /** @return array<int,int> позиции «в дожиме» (план дня берёт их вне окна свежести) */
    public static function plannableItemIds(): array
    {
        $now = now()->timestamp;

        return array_map('intval', array_keys(array_filter((array) Cache::get(self::PLANNABLE_KEY, []), fn ($until) => (int) $until > $now)));
    }

    /**
     * @return array{candidates:int, boosted:int, queries:int, sites:int, plan:array<int,string>}
     */
    public function run(bool $dryRun = false): array
    {
        $out = ['candidates' => 0, 'boosted' => 0, 'queries' => 0, 'sites' => 0, 'plan' => []];
        $cfg = (array) config('services.pool_boost', []);
        $wait = max(1, (int) ($cfg['wait_days'] ?? 3));
        $maxRounds = max(1, (int) ($cfg['max_rounds'] ?? 2));
        $maxNew = max(1, (int) ($cfg['max_new_per_item'] ?? 30));
        $maxItems = max(1, (int) ($cfg['max_items_per_run'] ?? 20));
        $maxAge = (int) ($cfg['request_max_age_days'] ?? 30);
        $planDays = max(1, (int) ($cfg['plan_days'] ?? 10));

        $db = DB::connection(self::CONN);
        // Позиции заявок клиентов (не мониторинга): последнее письмо — давно, либо писем нет совсем, а позиции больше суток
        // (09.12.2026: позиция без пула раньше в дожим не попадала — REQ-20261209-3813). Без типа товара discovery
        // поставщика не заведёт — такие пропускаются ниже.
        $rows = $db->table('request_items as ri')->join('requests as r', 'r.id', '=', 'ri.request_id')
            ->leftJoin('request_item_responses as rir', 'rir.request_item_id', '=', 'ri.id')
            ->leftJoin('email_queue as eq', 'eq.id', '=', 'rir.email_queue_id')
            ->where(fn ($q) => $q->whereNull('r.source')->orWhere('r.source', '!=', 'monitoring'))
            ->whereNotIn('r.status', ['completed', 'cancelled', 'draft'])
            ->where('r.created_at', '>=', now()->subDays($maxAge))
            ->where(fn ($q) => $q->whereNull('r.collection_deadline')->orWhere('r.collection_deadline', '>', now()))
            ->groupBy('ri.id', 'ri.request_id', 'ri.name', 'ri.brand', 'ri.article', 'ri.product_type_id', 'ri.domain_id', 'r.offer_target', 'r.max_reach')
            ->havingRaw('(MAX(eq.created_at) IS NULL AND MAX(ri.created_at) < ?) OR MAX(eq.created_at) < ?', [now()->subDay(), now()->subDays($wait)])
            ->get(['ri.id', 'ri.request_id', 'ri.name', 'ri.brand', 'ri.article', 'ri.product_type_id', 'ri.domain_id', 'r.offer_target', 'r.max_reach']);
        if ($rows->isEmpty()) {
            return $out;
        }

        $coverage = new PositionCoverage();
        $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $priced = $coverage->pricedSupplierCounts($ids);
        $emailed = $coverage->emailedSuppliersPerItem($ids);
        $svc = SupplierTargetingService::make();
        $plannable = (array) Cache::get(self::PLANNABLE_KEY, []);

        foreach ($rows as $it) {
            $iid = (int) $it->id;
            $target = $it->offer_target !== null ? (int) $it->offer_target : $coverage->defaultTarget();
            if (!(int) $it->max_reach && (int) ($priced[$iid] ?? 0) >= $target) {
                continue;
            }
            $state = (array) Cache::get("pool-boost:item:{$iid}", ['round' => 0, 'at' => 0]);
            $round = (int) ($state['round'] ?? 0);
            if ($round >= $maxRounds || (int) ($state['at'] ?? 0) > now()->subDays($wait)->timestamp) {
                continue;
            }
            $out['candidates']++;
            if ($out['boosted'] >= $maxItems) {
                continue;
            }
            $item = (array) $it;
            $query = $this->queryFor($item, $round + 1, $svc);
            if ($query === '') {
                continue;
            }
            if ($dryRun) {
                $out['plan'][] = sprintf('поз.%d раунд %d: «%s» (цен %d из %d, опрошено %d)', $iid, $round + 1, $query,
                    (int) ($priced[$iid] ?? 0), $target, count($emailed[$iid] ?? []));
                $out['boosted']++;
                continue;
            }
            $searched = 0;
            $found = $svc->searchWith($item, $query, $searched);
            $out['queries'] += $searched;
            if ($searched === 0) {
                break; // дневной бюджет Яндекса выбран — остальные позиции в следующий прогон
            }
            ItemSiteLog::found((int) $it->request_id, $iid, $found, 'boost');
            // Сайты уже опрошенных по позиции поставщиков — мимо; остальные (новые и известные вне пула) — на проверку.
            $askedHosts = $svc->poolHostMap(array_map('intval', $emailed[$iid] ?? []));
            $hosts = [];
            foreach ($found as $f) {
                $h = (string) $f['host'];
                if (isset($askedHosts[$h]) || isset($askedHosts[$svc->baseDomain($h)]) || isset($hosts[$h])) {
                    continue;
                }
                $hosts[$h] = $f['url'];
                if (count($hosts) >= $maxNew) {
                    break;
                }
            }
            foreach ($hosts as $url) {
                if ((int) ($it->product_type_id ?? 0) <= 0) {
                    break; // без типа товара discovery не заведёт поставщика
                }
                ItemSiteLog::mark((string) $url, (int) $it->product_type_id, 'queued');
                DiscoverFromCampaignJob::dispatch((string) $url, (int) $it->product_type_id,
                    (int) ($it->domain_id ?? 0) > 0 ? (int) $it->domain_id : null, null, (int) $it->request_id);
            }
            $out['sites'] += count($hosts);
            Cache::put("pool-boost:item:{$iid}", ['round' => $round + 1, 'at' => now()->timestamp], now()->addDays(90));
            $plannable[$iid] = now()->addDays($planDays)->timestamp;
            $out['plan'][] = sprintf('поз.%d раунд %d: «%s» — найдено %d, на проверку %d', $iid, $round + 1, $query, count($found), count($hosts));
            $out['boosted']++;
        }
        if (!$dryRun) {
            $now = now()->timestamp;
            Cache::put(self::PLANNABLE_KEY, array_filter($plannable, fn ($until) => (int) $until > $now), now()->addDays(60));
        }

        return $out;
    }

    /** Раунд 1 — полный запрос позиции; раунд 2 — артикул + бренд (без названия), без артикула — название + «оптом». */
    private function queryFor(array $item, int $round, SupplierTargetingService $svc): string
    {
        if ($round <= 1) {
            return $svc->primaryQuery($item);
        }
        $article = trim((string) ($item['article'] ?? ''));
        if ($article !== '') {
            return trim(trim((string) ($item['brand'] ?? '')) . ' ' . $article . ' купить');
        }
        $name = trim((string) ($item['name'] ?? ''));

        return $name !== '' ? $name . ' оптом поставщик' : '';
    }
}
