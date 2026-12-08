<?php

namespace App\Services\Monitoring;

use App\Support\Monitoring\PageSubject;
use Illuminate\Support\Facades\DB;

/**
 * Какие страницы товара видит каждая позиция клиента (08.12.2026, решение владельца). Под одним OEM бывают разные
 * изделия (KM652435G16: вкладыш башмака и башмак в сборе), и код совпадает на страницах обоих. Страница скрывается от
 * позиции (mp_listing_item_hidden), если:
 *  - part_of — по предмету страницы (заголовок, без него — адрес) это деталь позиции или наоборот (PageSubject::partOf);
 *  - closer_item — позиций у товара несколько (в т. ч. у разных программ), они по-настоящему разные, и страница ближе
 *    к другой (PageSubject::closer).
 * Пересчёт целиком — в monitoring:refresh-coverage; позиции, у которых есть скрытые страницы, считают свежесть и цены
 * только по видимым (ItemScope::hiddenPairs).
 */
class ListingItemAffinity
{
    /**
     * @return array{products:int, listings:int, hidden:int, added:int, removed:int, by_reason:array<string,int>, sample:array<int,string>}
     */
    public function recompute(bool $dryRun = false, ?array $productIds = null): array
    {
        $out = ['products' => 0, 'listings' => 0, 'hidden' => 0, 'added' => 0, 'removed' => 0, 'by_reason' => [], 'sample' => []];
        $items = DB::table('program_items')->where('active', true)->whereNotNull('product_id')
            ->when($productIds, fn ($q) => $q->whereIn('product_id', $productIds))
            ->get(['id', 'program_id', 'product_id', 'client_ref', 'raw_name'])->groupBy('product_id');
        $productNames = DB::table('mp_products')->whereIn('id', $items->keys()->all())->pluck('name', 'id');

        foreach ($items->keys()->chunk(500) as $chunk) {
            $listings = DB::table('mp_listings')->whereIn('product_id', $chunk->all())->where('bench', false)
                ->whereIn('status', ['active', 'suspicious'])->get(['id', 'product_id', 'url', 'page_title'])->groupBy('product_id');
            $want = [];
            foreach ($chunk as $pid) {
                $group = $items[$pid];
                $names = [];
                foreach ($group as $i) {
                    $names[(int) $i->id] = trim((string) ($i->raw_name ?: ($productNames[$pid] ?? '')));
                }
                $out['products']++;
                foreach ($listings[$pid] ?? [] as $l) {
                    $out['listings']++;
                    $subject = PageSubject::subjectOf($l->page_title, (string) $l->url);
                    if ($subject === '') {
                        continue;
                    }
                    $visible = [];
                    foreach ($names as $iid => $name) {
                        if (($why = PageSubject::partOf($name, $subject)) !== null) {
                            $want[(int) $l->id . ':' . $iid] = ['part_of', $why];
                        } else {
                            $visible[$iid] = $name;
                        }
                    }
                    $progs = [];
                    foreach ($group as $i) {
                        $progs[(int) $i->id] = (int) $i->program_id;
                    }
                    foreach (PageSubject::closer($visible, $subject, $progs) as $iid => $best) {
                        $ref = (string) ($group->firstWhere('id', $best)->client_ref ?? $best);
                        $want[(int) $l->id . ':' . $iid] = ['closer_item', "ближе к {$ref}"];
                    }
                }
            }
            $listingIds = $listings->flatten(1)->pluck('id')->all();
            // Пары, которые заказчик отметил «верно», не скрываем; скрытые по отметке заказчика (client) — не наши.
            $want = array_diff_key($want, ClientFeedback::confirmedPairs($listingIds));
            $have = $ours = [];
            foreach (array_chunk($listingIds, 2000) as $ids) {
                foreach (DB::table('mp_listing_item_hidden')->whereIn('listing_id', $ids)->get(['listing_id', 'program_item_id', 'reason']) as $h) {
                    $have[$h->listing_id . ':' . $h->program_item_id] = true;
                    if (in_array($h->reason, ['part_of', 'closer_item'], true)) {
                        $ours[$h->listing_id . ':' . $h->program_item_id] = true;
                    }
                }
            }
            $add = array_diff_key($want, $have);
            $remove = array_diff_key($ours, $want);
            $out['hidden'] += count($want);
            $out['added'] += count($add);
            $out['removed'] += count($remove);
            foreach ($want as $k => [$reason]) {
                $out['by_reason'][$reason] = ($out['by_reason'][$reason] ?? 0) + 1;
            }
            foreach (array_slice($add, 0, 40 - count($out['sample']), true) as $k => [$reason, $detail]) {
                $out['sample'][] = "{$k} {$reason}: {$detail}";
            }
            if ($dryRun) {
                continue;
            }
            foreach (array_chunk(array_keys($remove), 500) as $keys) {
                foreach ($keys as $k) {
                    [$lid, $iid] = explode(':', $k);
                    DB::table('mp_listing_item_hidden')->where('listing_id', (int) $lid)->where('program_item_id', (int) $iid)
                        ->whereIn('reason', ['part_of', 'closer_item'])->delete();
                }
            }
            $rows = [];
            foreach ($add as $k => [$reason, $detail]) {
                [$lid, $iid] = explode(':', $k);
                $rows[] = ['listing_id' => (int) $lid, 'program_item_id' => (int) $iid, 'reason' => $reason,
                    'detail' => mb_substr((string) $detail, 0, 200), 'created_at' => now()];
            }
            foreach (array_chunk($rows, 500) as $r) {
                DB::table('mp_listing_item_hidden')->insertOrIgnore($r);
            }
        }

        return $out;
    }
}
