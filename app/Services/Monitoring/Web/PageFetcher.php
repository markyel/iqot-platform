<?php

namespace App\Services\Monitoring\Web;

use App\Models\Monitoring\MpSite;
use App\Support\Monitoring\HtmlText;
use App\Support\Monitoring\UrlCanonicalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Вежливый загрузчик страниц мониторинга (порт PageFetcher Content Engine).
 *
 * Отличия от CE:
 *  - лимит на домен — атомарный слот в БД (DomainSlots), без usleep: занят → deferred;
 *  - условный GET (If-None-Match / If-Modified-Since) реально используется;
 *  - финальный URL после редиректов отдаётся для детекта мягкого 404;
 *  - представляемся своим именем (IQOTBot), соблюдаем robots.txt, включая паузы; дневной предел страниц с сайта и
 *    остановка, когда сайт не отвечает, — SiteGuard.
 */
class PageFetcher
{
    public function __construct(private readonly DomainSlots $slots)
    {
    }

    /**
     * @param array{etag?: ?string, last_modified?: ?string, respect_robots?: bool, rate_ms?: int, skip_slot?: bool,
     *              egress?: ?array{name: string, proxy: ?string}, timeout?: int, max_bytes?: int, index?: bool, site_limit?: bool} $options
     *              index — страница индексации каталога (своя доля дневного предела сайта); site_limit=false — без предела (sitemap)
     *              egress — канал EgressPool (null → напрямую); timeout/max_bytes — для больших sitemap
     */
    public function fetch(string $url, array $options = []): FetchResult
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return FetchResult::failed($url, 'invalid url');
        }
        $egress = $options['egress'] ?? null;
        $egressName = $egress['name'] ?? null;
        $proxy = $egress['proxy'] ?? null;

        $domain = UrlCanonicalizer::registrableDomain($host);
        if (SiteGuard::closed($host)) {
            return FetchResult::failed($url, 'сайт на паузе', 0, false, $egressName);
        }
        $index = !empty($options['index']);
        $limited = $options['site_limit'] ?? true;
        if ($limited && SiteGuard::left($domain, $index) <= 0) {
            return FetchResult::siteLimit($url);
        }

        $robots = $this->robotsEntry($this->originOf($url), $egress);
        if ($robots['state'] === 'proxy') {
            return FetchResult::failed($url, 'robots.txt: proxy failure', 0, false, $egressName, true);
        }
        if ($options['respect_robots'] ?? (bool) config('monitoring.fetch.respect_robots', true)) {
            // Правил не знаем — не заходим (RFC 9309); файла нет (404) — ограничений нет.
            if ($robots['state'] === 'unavailable') {
                return FetchResult::failed($url, 'robots.txt недоступен', 0, false, $egressName);
            }
            if ($robots['robots'] !== null && !$robots['robots']->isAllowed($this->pathOf($url))) {
                return FetchResult::failed($url, 'disallowed by robots.txt', 0, true, $egressName);
            }
        }

        if (empty($options['skip_slot'])) {
            $wait = $this->slots->reserve($domain, max(
                (int) ($options['rate_ms'] ?? config('monitoring.fetch.default_rate_ms', 1000)),
                $robots['robots']?->delayMs() ?? 0
            ));
            if ($wait > 0) {
                return FetchResult::deferredFor($url, $wait);
            }
        }
        if ($limited) {
            SiteGuard::hit($domain, $index);
        }

        $headers = [
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'ru-RU,ru;q=0.9,en;q=0.6',
        ];
        if (!empty($options['etag'])) {
            $headers['If-None-Match'] = $options['etag'];
        }
        if (!empty($options['last_modified'])) {
            $headers['If-Modified-Since'] = $options['last_modified'];
        }

        $timeout = (int) ($options['timeout'] ?? config('monitoring.fetch.timeout', 20));
        $maxBytes = (int) ($options['max_bytes'] ?? config('monitoring.fetch.max_bytes', 5_000_000));

        try {
            $response = Http::withUserAgent((string) config('monitoring.user_agent'))
                ->withHeaders($headers)
                ->timeout($timeout)
                ->connectTimeout((int) config('monitoring.fetch.connect_timeout', 10))
                ->withOptions(array_filter([
                    'allow_redirects' => ['max' => 5, 'track_redirects' => true],
                    'proxy' => $proxy,
                ]))
                ->get($url);

            $body = $response->body();
            // Отказ по ACL прокси для http://-адреса приходит страницей самого tinyproxy, а не
            // ошибкой cURL — это сбой канала, не бан сайтом.
            if ($proxy !== null && in_array($response->status(), [403, 407], true) && stripos(substr($body, 0, 3000), 'tinyproxy') !== false) {
                return FetchResult::failed($url, "proxy refused (HTTP {$response->status()})", 0, false, $egressName, true);
            }
            $response->status() >= 500 ? $this->siteFailed($domain, $egressName, "HTTP {$response->status()}") : SiteGuard::success($domain, $egressName);
            if (strlen($body) > $maxBytes) {
                $body = substr($body, 0, $maxBytes);
            }
            $contentType = $response->header('Content-Type') ?: null;
            if ($body !== '' && !str_starts_with($body, '%PDF')
                && ($contentType === null || preg_match('~text/|xml|json|html~i', $contentType))) {
                $body = HtmlText::toUtf8($body, $contentType);
            }
            $redirects = $response->header('X-Guzzle-Redirect-History');
            $finalUrl = $redirects ? trim((string) last(explode(',', $redirects))) : $url;

            return new FetchResult(
                url: $url,
                finalUrl: $finalUrl ?: $url,
                status: $response->status(),
                body: $body,
                contentType: $contentType,
                headers: [
                    'etag' => $response->header('ETag') ?: null,
                    'last_modified' => $response->header('Last-Modified') ?: null,
                ],
                egress: $egressName,
            );
        } catch (ConnectionException $e) {
            $msg = $e->getMessage();
            $proxyFailed = EgressPool::isProxyFailure($msg, $proxy);
            if (!$proxyFailed) {
                $this->siteFailed($domain, $egressName, $msg);
            }

            return FetchResult::failed($url, 'connection: ' . mb_substr($msg, 0, 200), 0, false, $egressName, $proxyFailed);
        } catch (\GuzzleHttp\Exception\TooManyRedirectsException $e) {
            // Петля редиректов — ответ сайта по этой странице, не обрыв связи.
            return new FetchResult($url, $url, 310, '', null, egress: $egressName);
        } catch (\Throwable $e) {
            Log::warning('Monitoring PageFetcher failed', ['url' => $url, 'egress' => $egressName, 'error' => $e->getMessage()]);

            return FetchResult::failed($url, mb_substr($e->getMessage(), 0, 200), 0, false, $egressName, EgressPool::isProxyFailure($e->getMessage(), $proxy));
        }
    }

    /** @param ?array{name: string, proxy: ?string} $egress */
    public function robotsAllow(string $url, ?array $egress = null): bool
    {
        if (SiteGuard::closed($url)) {
            return false;
        }
        $r = $this->robotsEntry($this->originOf($url), $egress);

        return $r['state'] === 'ok' && ($r['robots'] === null || $r['robots']->isAllowed($this->pathOf($url)));
    }

    /** Пауза к сайту: наша или из robots.txt — что больше, мс. */
    public function intervalMs(string $url, int $rateMs, ?array $egress = null): int
    {
        return max($rateMs, $this->robotsEntry($this->originOf($url), $egress)['robots']?->delayMs() ?? 0);
    }

    /**
     * robots.txt сайта (кеш 12 ч; недоступен — 1 ч).
     *  ok — прочитан (robots) либо его нет: 404/410 или вместо него HTML-страница (robots = null, ограничений нет);
     *  unavailable — сайт не ответил, 5xx, 401/403/429: правил не знаем, на сайт не заходим (16.12.2026; раньше — «всё можно»);
     *  proxy — отказал наш канал, не сайт (не кешируем).
     *
     * @param ?array{name: string, proxy: ?string} $egress
     * @return array{state: string, robots: ?RobotsTxt}
     */
    public function robotsEntry(string $origin, ?array $egress = null): array
    {
        $host = mb_strtolower((string) parse_url($origin, PHP_URL_HOST));
        $key = 'mon:robots2:' . $host;
        $c = Cache::get($key);
        if (!is_array($c)) {
            $c = $this->loadRobots($origin, $egress);
            if ($c['state'] !== 'proxy') {
                Cache::put($key, $c, now()->addHours($c['state'] === 'ok' ? (int) config('monitoring.fetch.robots_cache_hours', 12) : 1));
            }
        }

        return ['state' => $c['state'], 'robots' => $c['body'] !== '' ? RobotsTxt::parse($c['body']) : null];
    }

    /** @return array{state: string, body: string} */
    private function loadRobots(string $origin, ?array $egress): array
    {
        $proxy = $egress['proxy'] ?? null;
        $domain = UrlCanonicalizer::registrableDomain((string) parse_url($origin, PHP_URL_HOST));
        try {
            $response = Http::withUserAgent((string) config('monitoring.user_agent'))
                ->timeout(10)->connectTimeout(5)
                ->withOptions(array_filter(['proxy' => $proxy]))
                ->get(rtrim($origin, '/') . '/robots.txt');
            $body = $response->body();
            $status = $response->status();
            if ($proxy !== null && in_array($status, [403, 407], true) && stripos(substr($body, 0, 3000), 'tinyproxy') !== false) {
                return ['state' => 'proxy', 'body' => ''];
            }
            if ($status >= 500) {
                $this->siteFailed($domain, $egress['name'] ?? null, "robots.txt HTTP {$status}");
            }
            if ($status >= 500 || in_array($status, [401, 403, 429], true)) {
                return ['state' => 'unavailable', 'body' => ''];
            }
            if ($status !== 200 || preg_match('/<html[\s>]/i', substr($body, 0, 500))) {
                return ['state' => 'ok', 'body' => ''];
            }
            // Файл режем, как поисковики (500 КБ), а не отбрасываем целиком.
            $body = substr($body, 0, 500_000);

            // robots в windows-1251 (комментарии по-русски) не ложился в кеш-таблицу utf8mb4: 1366 на каждой
            // проверке сайта, ~25 тыс. ошибок за 05.12.2026.
            return ['state' => 'ok', 'body' => mb_check_encoding($body, 'UTF-8') ? $body : mb_convert_encoding($body, 'UTF-8', 'Windows-1251')];
        } catch (\Throwable $e) {
            if (EgressPool::isProxyFailure($e->getMessage(), $proxy)) {
                return ['state' => 'proxy', 'body' => ''];
            }
            $this->siteFailed($domain, $egress['name'] ?? null, $e->getMessage());

            return ['state' => 'unavailable', 'body' => ''];
        }
    }

    /** Отказ сайта; серия отказов останавливает весь его обход (SiteGuard). */
    private function siteFailed(string $domain, ?string $channel, string $reason): void
    {
        $days = SiteGuard::failure($domain, $channel);
        if ($days === null) {
            return;
        }
        $until = now()->addDays($days);
        $n = MpSite::query()->where('domain', $domain)
            ->where(fn ($q) => $q->whereNull('blocked_until')->orWhere('blocked_until', '<', $until))
            ->update(['blocked_until' => $until, 'blocked_reason' => 'не отвечает', 'updated_at' => now()]);
        if ($n > 0) {
            Log::warning('Monitoring: сайт не отвечает — обход остановлен', ['domain' => $domain, 'days' => $days, 'reason' => mb_substr($reason, 0, 200)]);
        }
    }

    private function originOf(string $url): string
    {
        return (parse_url($url, PHP_URL_SCHEME) ?: 'https') . '://' . mb_strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    private function pathOf(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);

        return (parse_url($url, PHP_URL_PATH) ?: '/') . ($query !== null && $query !== false ? '?' . $query : '');
    }
}
