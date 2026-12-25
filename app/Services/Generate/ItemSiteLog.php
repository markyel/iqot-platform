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
