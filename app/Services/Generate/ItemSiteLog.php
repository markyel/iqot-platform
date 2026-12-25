<?php

namespace App\Services\Generate;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Учёт сайтов, найденных поиском под позицию заявки, и итогов их проверки (request_item_sites) — для карточки заявки.
 * Только учёт: сбой записи рассылку не останавливает.
 */
class ItemSiteLog
{
    /** @param array<int,array<string,mixed>> $found из SupplierTargetingService::searchItems()/searchWith() */
    public static function found(int $requestId, int $itemId, array $found, string $source = 'plan'): void
    {
        self::safe(function () use ($requestId, $itemId, $found, $source) {
            $rows = [];
            foreach ($found as $f) {
                $host = mb_substr((string) ($f['host'] ?? ''), 0, 190);
                if ($host === '' || isset($rows[$host])) {
                    continue;
                }
                $rows[$host] = ['request_id' => $requestId, 'request_item_id' => $itemId, 'product_type_id' => $f['product_type_id'] ?? null,
                    'host' => $host, 'url' => mb_substr((string) ($f['url'] ?? ''), 0, 1000), 'source' => $source,
                    'created_at' => now(), 'updated_at' => now()];
            }
            foreach (array_chunk(array_values($rows), 200) as $chunk) {
                DB::table('request_item_sites')->insertOrIgnore($chunk);
            }
        });
    }

    /** Сайт отправлен на проверку (queued) или не поместился в лимит прогона (limit). */
    public static function mark(string $url, int $productTypeId, string $status): void
    {
        self::safe(fn () => self::rows($url, $productTypeId)
            ->where(fn ($q) => $q->whereNull('check_status')->orWhereIn('check_status', ['limit', 'skip', 'failed']))
            ->update(['check_status' => $status, 'updated_at' => now()]));
    }

    /** @param array<string,mixed> $res итог SupplierDiscoveryService::discoverFromUrl() */
    public static function result(string $url, int $productTypeId, array $res): void
    {
        self::safe(fn () => self::rows($url, $productTypeId)->update([
            'check_status' => mb_substr((string) ($res['status'] ?? 'failed'), 0, 12),
            'check_reason' => isset($res['reason']) ? mb_substr((string) $res['reason'], 0, 300) : null,
            'supplier_id' => $res['supplier_id'] ?? null,
            'checked_at' => now(), 'updated_at' => now(),
        ]));
    }

    /** Найденные под позиции сайты, кроме признанных неподходящими. @param array<int,int> $itemIds @return array<int,array<int,string>> */
    public static function hosts(array $itemIds): array
    {
        $out = [];
        self::safe(function () use ($itemIds, &$out) {
            foreach (DB::table('request_item_sites')->whereIn('request_item_id', $itemIds)
                ->where(fn ($q) => $q->whereNull('check_status')->orWhere('check_status', '!=', 'rejected'))->orderBy('id')->get(['request_item_id', 'host']) as $r) {
                $out[(int) $r->request_item_id][] = (string) $r->host;
            }
        });

        return $out;
    }

    /** @return array<int,string> сайты, признанные под эту позицию неподходящими */
    public static function rejectedHosts(int $itemId): array
    {
        $out = [];
        self::safe(function () use ($itemId, &$out) {
            $out = DB::table('request_item_sites')->where('request_item_id', $itemId)->where('check_status', 'rejected')->pluck('host')->all();
        });

        return $out;
    }

    /**
     * Лимит проверок — поровну между позициями (25.12.2026): по одному сайту каждой позиции по кругу. Сайты, которые
     * уже проверяли под этот тип без результата, — в хвосте.
     *
     * @param array<string,array<string,mixed>> $cands host => кандидат (item_id, url, product_type_id)
     * @param array<string,bool> $checked "host|тип"
     * @return array<string,array<string,mixed>>
     */
    public static function fairOrder(array $cands, array $checked = []): array
    {
        $queues = [[], []];
        foreach ($cands as $host => $c) {
            $queues[isset($checked[$host . '|' . (int) ($c['product_type_id'] ?? 0)]) ? 1 : 0][(int) ($c['item_id'] ?? 0)][$host] = $c;
        }
        $out = [];
        foreach ($queues as $byItem) {
            while ($byItem !== []) {
                foreach ($byItem as $iid => $list) {
                    $host = array_key_first($list);
                    $out[$host] = $list[$host];
                    unset($byItem[$iid][$host]);
                    if ($byItem[$iid] === []) {
                        unset($byItem[$iid]);
                    }
                }
            }
        }

        return $out;
    }

    /** @param array<int,string> $hosts @return array<string,bool> "host|тип" — проверены за 30 дней без результата */
    public static function checkedInVain(array $hosts): array
    {
        $out = [];
        self::safe(function () use ($hosts, &$out) {
            foreach (DB::table('request_item_sites')->whereIn('host', $hosts)->whereIn('check_status', ['rejected', 'skip', 'failed'])
                ->where('checked_at', '>=', now()->subDays(30))->distinct()->get(['host', 'product_type_id']) as $r) {
                $out[$r->host . '|' . (int) $r->product_type_id] = true;
            }
        });

        return $out;
    }

    /** Сайт проверяется под тип товара, поэтому итог — всем недавним позициям этого типа, где он нашёлся. */
    private static function rows(string $url, int $productTypeId): \Illuminate\Database\Query\Builder
    {
        $host = mb_strtolower((string) preg_replace('/^www\./i', '', (string) parse_url($url, PHP_URL_HOST)));

        return DB::table('request_item_sites')->where('host', $host)->where('product_type_id', $productTypeId)
            ->where('created_at', '>=', now()->subDays(30));
    }

    private static function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::warning('ItemSiteLog: ' . mb_substr($e->getMessage(), 0, 300));
        }
    }
}
