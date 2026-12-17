<?php

namespace App\Services\Monitoring\Web;

use App\Support\Monitoring\UrlCanonicalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Предохранитель на сайт (16.12.2026, жалоба elevator-shop.ru хостеру: 3,4 тыс. страниц за двое суток, а после закрытия
 * доступа мы продолжали стучаться — пустой ответ баном не считался):
 *  - дневной предел страниц с одного сайта — общий и отдельный для индексации каталога;
 *  - сайт подряд не отвечает (обрыв, пустой ответ, 5xx) → остановка на 1/3/7/30 дней. Считаем отказом сайта, только
 *    если за время отказов тот же исходящий канал открывал другие сайты, — иначе это сбой у нас.
 */
class SiteGuard
{
    /** Причина mp_sites.blocked_reason: сайт отказал нам, и с другого адреса мы к нему не ходим. */
    public const ACCESS_CLOSED = 'доступ закрыт';

    /** Сайт на паузе или закрыл нам доступ — не заходит никто: ни мониторинг, ни поиск поставщиков, ни разбор ссылок. */
    public static function closed(string $urlOrHost): bool
    {
        $host = mb_strtolower((string) (parse_url($urlOrHost, PHP_URL_HOST) ?: $urlOrHost));
        if ($host === '') {
            return false;
        }
        $closed = Cache::remember('mon:sites:closed', 300, function (): array {
            try {
                return DB::table('mp_sites')->where('blocked_until', '>', now())
                    ->where(fn ($q) => $q->whereNull('blocked_reason')->orWhere('blocked_reason', '<>', 'verify_mismatch'))
                    ->pluck('domain')->all();
            } catch (\Throwable) {
                return [];
            }
        });

        return in_array(UrlCanonicalizer::registrableDomain($host), $closed, true);
    }

    /** Сколько страниц ещё можно взять сегодня (МСК); PHP_INT_MAX — предел выключен. */
    public static function left(string $domain, bool $index = false): int
    {
        $left = self::leftOf('total', $domain, (int) config('monitoring.fetch.site_per_day', 500));

        return $index ? min($left, self::leftOf('index', $domain, (int) config('monitoring.index.site_per_day', 300))) : $left;
    }

    public static function hit(string $domain, bool $index = false): void
    {
        foreach ($index ? ['total', 'index'] : ['total'] as $kind) {
            $key = self::dayKey($kind, $domain);
            Cache::add($key, 0, now()->addDays(2));
            Cache::increment($key);
        }
    }

    public static function success(string $domain, ?string $channel): void
    {
        if (Cache::has(self::failKey($domain))) {
            Cache::forget(self::failKey($domain));
            Cache::forget(self::strikeKey($domain));
        }
        Cache::put(self::channelKey($channel), now()->getTimestamp(), now()->addDay());
    }

    /** @return int|null на сколько дней остановить сайт; null — пока продолжаем */
    public static function failure(string $domain, ?string $channel): ?int
    {
        $now = now()->getTimestamp();
        $s = Cache::get(self::failKey($domain)) ?: ['n' => 0, 'first' => $now];
        $s['n']++;
        Cache::put(self::failKey($domain), $s, now()->addDays(7));

        $siteFault = (int) Cache::get(self::channelKey($channel), 0) > $s['first'];
        if ($s['n'] < (int) config('monitoring.fetch.down_after_fails', 5)
            || $now - $s['first'] < 60 * (int) config('monitoring.fetch.down_after_minutes', 10) || !$siteFault) {
            return null;
        }
        $days = array_values((array) config('monitoring.fetch.down_days', [1, 3, 7, 30]));
        $strike = (int) Cache::get(self::strikeKey($domain), 0);
        // Следующая серия считается заново, счётчик остановок живёт до первого удачного ответа.
        Cache::put(self::strikeKey($domain), $strike + 1, now()->addDays(90));
        Cache::put(self::failKey($domain), ['n' => 0, 'first' => $now], now()->addDays(60));

        return (int) ($days[min($strike, count($days) - 1)] ?? 1);
    }

    private static function leftOf(string $kind, string $domain, int $limit): int
    {
        return $limit <= 0 ? PHP_INT_MAX : max(0, $limit - (int) Cache::get(self::dayKey($kind, $domain), 0));
    }

    private static function dayKey(string $kind, string $domain): string
    {
        return "mon:site:{$kind}:" . now('Europe/Moscow')->format('Ymd') . ":{$domain}";
    }

    private static function failKey(string $domain): string
    {
        return "mon:site:fails:{$domain}";
    }

    private static function strikeKey(string $domain): string
    {
        return "mon:site:strikes:{$domain}";
    }

    private static function channelKey(?string $channel): string
    {
        return 'mon:egress:lastok:' . ($channel ?? EgressPool::DIRECT);
    }
}
