<?php

namespace App\Jobs\Monitoring;

use App\Models\Monitoring\MpSite;
use App\Services\Analysis\HeadlessPageRenderer;
use App\Services\Monitoring\MonitoringGovernor;
use App\Services\Monitoring\Web\EgressPool;
use App\Services\Monitoring\Web\PageFetcher;
use App\Support\Monitoring\ProductPageDigest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Ф2: обход порции карточек одного сайта из sitemap → mp_site_pages.title/codes
 * (очередь monitor-index, отдельные воркеры — не занимают проверки цен).
 *
 * Страницы идут подряд с паузой сайта (слот домена — ожиданием, это один сайт), квота —
 * fetch_index (агрессивность). Бан (401/403/капча) — бан канала для домена и стоп; отказ
 * прокси — канал down и стоп; квота/время вышли — стоп. Недоделанные страницы снимаются
 * с очереди (index_queued_at = null) — их подберёт следующий тик диспетчера.
 */
class IndexSitePagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    /**
     * Меньше retry_after очереди database (умолчание фреймворка — 90 с, config/queue.php нет):
     * задача дольше считается зависшей и отдаётся второму воркеру → MaxAttemptsExceeded.
     * Остаток порции задача ставит следующей задачей сама — поток по сайту не прерывается.
     */
    private const TIME_BUDGET = 70;

    private const CAPTCHA_RE = '~captcha|подтвердите, что вы не робот|checking your browser|ddos-guard|cf-chl|проверка безопасности~u';

    /**
     * Цена карточки для индекса (25.11.2026): разметка товара, иначе рецепт сайта; НДС — подпись у цены / фраза сайта.
     * Без ИИ. Нет цены — поля пустые (страница без цены или список).
     *
     * @param array<int,string> $codes
     * @return array{price:?float, currency:?string, availability:?string, vat_included:?bool, price_source:?string}
     */
    public static function priceOf(MpSite $site, string $html, array $codes): array
    {
        $norms = array_values(array_filter(array_map(fn ($c) => \App\Support\Monitoring\ArticleNormalizer::normalize((string) $c), $codes)));
        $s = (new \App\Services\Monitoring\Extract\StructuredPriceExtractor())->extract($html, $norms);
        $source = 'markup';
        if ($s === null && ($recipe = \App\Services\Monitoring\Recipes\SiteRecipe::forSite($site)) !== null) {
            $s = $recipe->asStructured($html, $norms);
            $source = 'recipe';
        }
        $price = isset($s['price']) && (float) $s['price'] > 0 ? round((float) $s['price'], 2) : null;
        if ($price === null) {
            return ['price' => null, 'currency' => null, 'availability' => null, 'vat_included' => null, 'price_source' => null];
        }

        return ['price' => $price, 'currency' => mb_substr((string) ($s['currency'] ?? 'RUB'), 0, 3), 'availability' => $s['availability'] ?? null,
            'vat_included' => $s['vat_included'] ?? \App\Support\Monitoring\VatDetector::detect(\App\Support\Monitoring\HtmlText::toText($html), $price),
            'price_source' => $source];
    }

    /** @param array<int,int> $pageIds */
    public function __construct(private readonly int $siteId, private readonly array $pageIds)
    {
        $this->onQueue('monitor-index');
    }

    public function handle(PageFetcher $fetcher, MonitoringGovernor $governor): void
    {
        // Сайты, открывающиеся только браузером (snab-lift отдаёт HTTP-заглушку без названия), — рендер Chrome,
        // как у проверок цен; своя квота fetch_index_headless (26.11.2026).
        $headless = config('monitoring.fetch.headless') ? HeadlessPageRenderer::fromConfig((string) config('monitoring.user_agent')) : null;
        $started = time();
        $site = MpSite::find($this->siteId);
        $pool = EgressPool::make();
        $done = [];
        $continue = false; // остановились только по времени — остаток продолжит следующая задача
        try {
            if (!config('monitoring.index.enabled', true) || !$site || $site->isBlocked()) {
                return;
            }
            $pages = DB::table('mp_site_pages')->whereIn('id', $this->pageIds)->get(['id', 'url']);
            $renderFails = 0;
            foreach ($pages as $page) {
                // Адреса из sitemap бывают с «ёлочками»/пробелами — браузер их не принимает (snab-lift «strelka», 01.12.2026).
                $url = \App\Services\Monitoring\Discovery\CatalogCrawler::encodeUrl((string) $page->url);
                if (time() - $started > self::TIME_BUDGET) {
                    $continue = true;
                    break;
                }
                if (!$governor->available('fetch_index')) {
                    break;
                }
                $channel = $pool->exhaustedFor($site->domain) ? null : $pool->pick($site->domain, $site->egress);
                if ($channel === null) {
                    break;
                }
                $res = null;
                while (time() - $started <= self::TIME_BUDGET) {
                    $res = $fetcher->fetch($url, ['egress' => $channel, 'rate_ms' => (int) $site->rate_limit_ms, 'max_bytes' => 800_000, 'index' => true]);
                    if (!$res->deferred()) {
                        break;
                    }
                    usleep(min(5000, max(200, $res->retryAfterMs)) * 1000);
                }
                if ($res === null || $res->deferred()) {
                    $continue = true; // слот домена занят до конца бюджета — продолжит следующая задача
                    break;
                }
                if ($res->siteLimit) {
                    break; // дневной предел сайта — остаток возьмёт диспетчер завтра
                }
                $governor->record('fetch_index', 1, 0.0);
                if ($res->proxyFailed) {
                    $pool->markDown($channel['name'], (string) $res->error);
                    break;
                }
                $captcha = $res->ok() && strlen($res->body) < 30000 && preg_match(self::CAPTCHA_RE, mb_strtolower(mb_substr($res->body, 0, 20000)));
                if (in_array($res->status, [401, 403], true) || $captcha) {
                    $pool->markBanned($channel['name'], $site->domain, 'catalog index ' . ($captcha ? 'captcha' : "HTTP {$res->status}"));
                    break;
                }
                if ($res->status === 429) {
                    $site->forceFill(['rate_limit_ms' => min(60000, max((int) $site->rate_limit_ms, 1000) * 2)])->save();
                    break;
                }

                // Обрыв, 5xx, нет robots.txt — порцию бросаем, а не идём к следующей странице (серию отказов считает SiteGuard).
                if ($res->error !== null && !$res->blockedByRobots) {
                    break;
                }
                if ($res->status >= 500) {
                    // Саму страницу отмечаем: вечная 500 на одном адресе не должна держать очередь сайта.
                    DB::table('mp_site_pages')->where('id', $page->id)->update(['fetched_at' => now(), 'http_status' => $res->status, 'index_queued_at' => null]);
                    $done[] = $page->id;
                    break;
                }

                $html = $res->ok() && $res->isHtml() ? $res->body : null;
                if ($html !== null && $site->fetch_mode === 'headless' && $headless !== null) {
                    if (!$governor->available('fetch_index_headless')) {
                        break; // квота браузера вышла — страница остаётся в очереди на завтра
                    }
                    try {
                        $html = $headless->renderHtml($url, $channel['proxy'] ?? null);
                    } catch (\Throwable $e) {
                        $html = null;
                    }
                    $governor->record('fetch_index_headless', 1, 0.0);
                    if ($html === null) {
                        // Сбой на одной странице не должен стопорить сайт: раньше страница оставалась первой в очереди,
                        // и сайт стоял (snab-lift с 28.11). Страницу считаем загруженной без данных (повтор — при
                        // плановом обновлении); три сбоя подряд — браузер сломан, стоп.
                        if (++$renderFails >= 3) {
                            break;
                        }
                        DB::table('mp_site_pages')->where('id', $page->id)->update(['fetched_at' => now(), 'http_status' => $res->status ?: null, 'index_queued_at' => null]);
                        $done[] = $page->id;
                        continue;
                    }
                    $renderFails = 0;
                }

                $update = ['fetched_at' => now(), 'http_status' => $res->status ?: null, 'index_queued_at' => null];
                if ($html !== null) {
                    $digest = ProductPageDigest::fromHtml($html);
                    $update['title'] = $digest['title'];
                    $update['codes'] = $digest['codes'] ? implode(' ', $digest['codes']) : null;
                    $update += self::priceOf($site, $html, $digest['codes']);
                }
                DB::table('mp_site_pages')->where('id', $page->id)->update($update);
                $done[] = $page->id;
            }
        } finally {
            $left = array_values(array_diff($this->pageIds, $done));
            if ($left !== [] && $continue) {
                DB::table('mp_site_pages')->whereIn('id', $left)->update(['index_queued_at' => now()]);
                self::dispatch($this->siteId, $left);
            } elseif ($left !== []) {
                DB::table('mp_site_pages')->whereIn('id', $left)->update(['index_queued_at' => null]);
            }
        }
    }
}
