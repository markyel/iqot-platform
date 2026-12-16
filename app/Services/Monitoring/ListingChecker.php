<?php

namespace App\Services\Monitoring;

use App\Models\Monitoring\MpListing;
use App\Models\Monitoring\MpPriceObservation;
use App\Models\Monitoring\MpSite;
use App\Services\Analysis\HeadlessPageRenderer;
use App\Services\Monitoring\Extract\KeyAttributeExtractor;
use App\Services\Monitoring\Extract\ListingIdentityVerifier;
use App\Services\Monitoring\Extract\LlmPriceExtractor;
use App\Services\Monitoring\Extract\StructuredPriceExtractor;
use App\Services\Monitoring\Web\EgressPool;
use App\Services\Monitoring\Web\FetchResult;
use App\Services\Monitoring\Web\PageFetcher;
use App\Support\Monitoring\ArticleNormalizer;
use App\Support\Monitoring\DomainPolicy;
use App\Support\Monitoring\HtmlText;
use App\Support\Monitoring\UrlCanonicalizer;
use Illuminate\Support\Facades\Log;

/**
 * Проверка цены известного листинга (docs/monitoring-f0-spec.md §7.4). Каркас —
 * PriceMonitor Content Engine, с правками уроков §8 дизайна:
 *  условный GET (304) → 404/мягкий 404 → капча/403 → headless-фолбэк → разметка →
 *  хеш блока товара (без LLM, если не изменился) → LLM → идентичность → санитария
 *  (скачок ×3 с повтором через 1–2 дня, выброс ×4 от медианы) → наблюдение.
 *  Цены нет — старую не держим. Сбои пишем в историю, повтор с отсрочкой.
 */
class ListingChecker
{
    private const CAPTCHA_RE = '~captcha|подтвердите, что вы не робот|checking your browser|access denied|ddos-guard|cf-chl|подозрительн\w+ трафик~u';
    private const NOT_FOUND_RE = '~товар не найден|страница не найдена|нет такой страницы|page not found|товар снят с продажи|ошибка 404~u';

    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly StructuredPriceExtractor $structured,
        private readonly ListingIdentityVerifier $verifier,
        private readonly MonitoringGovernor $governor,
        private readonly ?LlmPriceExtractor $llm = null,
        private readonly ?HeadlessPageRenderer $headless = null,
        ?EgressPool $pool = null,
        private readonly ?KeyAttributeExtractor $keyAttrs = null,
    ) {
        $this->pool = $pool ?? EgressPool::make();
    }

    private readonly EgressPool $pool;

    public static function make(): self
    {
        return new self(
            app(PageFetcher::class),
            new StructuredPriceExtractor(),
            new ListingIdentityVerifier(),
            app(MonitoringGovernor::class),
            LlmPriceExtractor::make(),
            config('monitoring.fetch.headless') ? HeadlessPageRenderer::fromConfig((string) config('monitoring.user_agent')) : null,
            keyAttrs: KeyAttributeExtractor::make(),
        );
    }

    /**
     * @return array{status: string, method: ?string, price: ?float, note: ?string, retry_after_ms?: int, cost_usd?: float}
     */
    public function check(MpListing $listing): array
    {
        $listing->loadMissing(['product.identifiers', 'site']);
        $product = $listing->product;
        $site = $listing->site;
        if (!$product || !$site) {
            return $this->result('skipped', null, null, 'no product/site');
        }
        // Стоп-лист доменов действует и на уже найденные листинги (а не только на поиск):
        // дополнение списка сразу выключает их без похода на сайт.
        if (DomainPolicy::isBlocked($listing->url)) {
            $listing->forceFill(['status' => MpListing::STATUS_BLOCKED, 'checked_at' => now(), 'next_check_at' => null])->save();

            return $this->result('blocked', null, null, 'domain policy');
        }
        if ($site->isBlocked()) {
            // Статус не трогаем: «blocked» диспетчер обратно не берёт, и страница терялась после снятия паузы сайта.
            $listing->forceFill(['next_check_at' => $site->blocked_until])->save();

            return $this->result('blocked', null, null, 'site blocked until ' . $site->blocked_until);
        }
        // Только проверка остатка: списываем ниже, когда загрузка реально выполнена. Раньше
        // reserve() списывал и попытки, отложенные слотом домена (повтор джоба) — на пилоте
        // 14.10 из 20 000 единиц квоты ~половина ушла на такие повторы.
        if (!$this->governor->available('fetch_http')) {
            $listing->forceFill(['next_check_at' => now()->addDay()->startOfDay()->addHours(2)])->save();

            return $this->result('quota', null, null, 'fetch quota exhausted');
        }

        // Исходящий канал: закреплённый за сайтом, иначе по хешу домена; все забанены — блок сайта.
        $channel = $this->pool->exhaustedFor($site->domain) ? null : $this->pool->pick($site->domain, $site->egress);
        if ($channel === null) {
            $site->block('egress banned (' . $this->pool->bannedCount($site->domain) . ' channels)');
            $listing->forceFill(['status' => MpListing::STATUS_BLOCKED, 'next_check_at' => $site->blocked_until])->save();

            return $this->result(MpPriceObservation::STATUS_BLOCKED, null, null, 'all egress channels banned');
        }

        // Перепроверка выброса (OutlierRecheck): страницу грузим заново и без поблажек — ИИ обязателен.
        $strict = $listing->recheck_reason !== null;
        // Первой проверке и перепроверке ИИ нужен наверняка: свой шлюз недоступен, а резерв для мониторинга закрыт
        // (DeferredAi, 05.12.2026) — откладываем до загрузки, чтобы не тянуть страницу зря.
        if ($this->llm && ($strict || $listing->checked_at === null) && \App\Services\Api\DeferredAi::shouldWait()) {
            return $this->deferForAi($listing, 'gateway down');
        }
        $useConditional = !$strict && $listing->price !== null && $listing->status === MpListing::STATUS_ACTIVE;
        $res = $this->fetcher->fetch($listing->url, [
            'etag' => $useConditional ? $listing->etag : null,
            'last_modified' => $useConditional ? $listing->last_modified : null,
            'rate_ms' => (int) $site->rate_limit_ms,
            'egress' => $channel,
        ]);

        if ($res->deferred()) {
            return $this->result('deferred', null, null, 'domain slot busy') + ['retry_after_ms' => $res->retryAfterMs];
        }
        if ($res->siteLimit) {
            $listing->forceFill(['next_check_at' => now()->addDay()->startOfDay()->addMinutes(random_int(60, 900))])->save();

            return $this->result('quota', null, null, 'site daily limit');
        }
        $this->governor->record('fetch_http', 1, 0.0);
        // Отказал сам прокси (не сайт) — канал «down», проверка повторится через минуту
        // уже по другому каналу. Ни сайт, ни листинг не штрафуем.
        if ($res->proxyFailed) {
            $this->pool->markDown($channel['name'], (string) $res->error);

            return $this->result('deferred', null, null, 'egress down: ' . $channel['name']) + ['retry_after_ms' => 60_000];
        }
        if ($site->egress !== $channel['name']) {
            $site->forceFill(['egress' => $channel['name']])->save();
        }
        if ($res->blockedByRobots) {
            return $this->fail($listing, 'robots.txt disallow', MpPriceObservation::STATUS_FAILED);
        }
        if ($res->notModified()) {
            $this->observe($listing, $listing->price, MpPriceObservation::STATUS_OK, 'not_modified', 'HTTP 304', $listing->content_hash);
            $this->schedule($listing, ['observed_at' => now(), 'fail_count' => 0]);

            return $this->result(MpPriceObservation::STATUS_OK, 'not_modified', $listing->price, 'HTTP 304');
        }
        if (in_array($res->status, [404, 410], true)) {
            return $this->gone($listing, MpPriceObservation::STATUS_GONE, "HTTP {$res->status}");
        }
        // 429 «слишком часто» — не бан: удваиваем интервал к сайту и пауза 1 ч.
        if ($res->status === 429) {
            $site->forceFill([
                'rate_limit_ms' => min(60000, max((int) $site->rate_limit_ms, 1000) * 2),
                'blocked_until' => now()->addHour(),
                'blocked_reason' => 'HTTP 429 (rate)',
            ])->save();
            $listing->forceFill(['checked_at' => now(), 'next_check_at' => now()->addHours(2)])->save();

            return $this->result('deferred_rate', null, null, 'HTTP 429');
        }
        if (in_array($res->status, [401, 403], true) || ($res->ok() && $this->looksLikeCaptcha($res->body))) {
            $reason = $res->ok() ? 'captcha' : "HTTP {$res->status}";
            // Бан — это бан IP канала: сайт переезжает на следующий канал; блок сайта —
            // только когда забанены все.
            $this->pool->markBanned($channel['name'], $site->domain, $reason);
            $next = $this->pool->exhaustedFor($site->domain) ? null : $this->pool->pick($site->domain);
            if ($next !== null) {
                $site->forceFill(['egress' => $next['name']])->save();
                $this->observe($listing, null, MpPriceObservation::STATUS_BLOCKED, 'none', "{$reason} via {$channel['name']} → {$next['name']}");

                return $this->result('deferred', null, null, "{$reason} via {$channel['name']}, switched to {$next['name']}")
                    + ['retry_after_ms' => max(5_000, (int) $site->rate_limit_ms)];
            }
            $site->block($reason);
            $this->observe($listing, null, MpPriceObservation::STATUS_BLOCKED, 'none', $reason . ' (all egress)');
            $listing->forceFill(['status' => MpListing::STATUS_BLOCKED, 'checked_at' => now(), 'next_check_at' => $site->blocked_until])->save();

            return $this->result(MpPriceObservation::STATUS_BLOCKED, null, null, 'blocked');
        }
        if (!$res->ok() || !$res->isHtml()) {
            return $this->fail($listing, $res->error ?? ($res->ok() ? 'not html' : "HTTP {$res->status}"));
        }

        $html = $res->body;
        $text = HtmlText::toText($html);
        $via = 'http';

        // JS-заглушка / сайт помечен как headless → рендер браузером.
        if ($this->headless && ($site->fetch_mode === 'headless' || mb_strlen($text) < (int) config('monitoring.fetch.http_min_chars', 300))) {
            if ($this->governor->reserve('fetch_headless')) {
                $rendered = $this->headless->renderHtml($listing->url, $channel['proxy']);
                $renderedText = $rendered ? HtmlText::toText($rendered) : '';
                if (mb_strlen($renderedText) > mb_strlen($text)) {
                    $html = (string) $rendered;
                    $text = $renderedText;
                    $via = 'headless';
                    if ($site->fetch_mode !== 'headless') {
                        $site->forceFill(['fetch_mode' => 'headless'])->save();
                    }
                }
            }
        }

        // Мягкий 404: увели на корень/категорию или текст «товар не найден».
        $finalHash = UrlCanonicalizer::hash($res->finalUrl);
        if (($finalHash !== $listing->url_hash && UrlCanonicalizer::looksLikeNonProduct($res->finalUrl))
            || preg_match(self::NOT_FOUND_RE, mb_strtolower(mb_substr($text, 0, 3000)))) {
            return $this->gone($listing, MpPriceObservation::STATUS_SOFT404, 'soft404 → ' . mb_substr($res->finalUrl, 0, 150));
        }

        $codes = $product->articleCodes();
        $anchors = $product->articleValues() ?: array_slice(preg_split('/\s+/u', (string) $product->name) ?: [], 0, 3);
        $window = HtmlText::window($text, $anchors, (int) config('monitoring.llm.window_chars', 2500), (int) config('monitoring.llm.max_chars', 8000));
        $blockHash = sha1(preg_replace('/\s+/u', ' ', $window) ?? $window);

        $structured = $this->structured->extract($html, $codes);
        if ($structured !== null && $site->has_structured_markup !== true) {
            $site->forceFill(['has_structured_markup' => true])->save();
        }
        // Рецепт карточки сайта (профиль сайта, 24.11.2026): нет стандартной разметки — цена и артикул по селекторам
        // сайта, выведенным ИИ и проверенным на известных ценах (SiteRecipe). Только карточка: на списке — null.
        // Дальше страница идёт путём разметки: переобход с нашим кодом — без ИИ; первая проверка — ИИ сверяет товар.
        if ($structured === null && ($recipe = \App\Services\Monitoring\Recipes\SiteRecipe::forSite($site)) !== null) {
            $structured = $recipe->asStructured($html, $codes);
        }

        // Контекст для признаков аналога: адрес карточки (разделители → пробелы) + её заголовок.
        $pageTitle = trim((string) (\App\Support\Monitoring\ProductPageDigest::fromHtml($html)['title'] ?? ''));
        $context = str_replace(['-', '_', '/', '.'], ' ', rawurldecode((string) parse_url($listing->url, PHP_URL_PATH))) . ' ' . $pageTitle;
        // Заголовок — для «детали, а не товара» и ближайшей позиции (ListingItemAffinity, 08.12.2026); сохранится с проверкой.
        if ($pageTitle !== '') {
            $listing->page_title = mb_substr($pageTitle, 0, 500);
        }
        // Какие коды товара есть на странице: позиции клиента видят только страницы со СВОИМИ кодами
        // (ItemScope — кросс-номера разных вариантов, которые товару добавил другой клиент).
        $matchedCodes = $this->matchedCodes($codes, $window . ' ' . $context . ' ' . (string) ($structured['evidence'] ?? ''));

        // Блок товара не изменился и разметки нет — цена та же, LLM не нужен.
        if (!$strict && $structured === null && $listing->content_hash === $blockHash && $listing->checked_at !== null
            && $listing->status === MpListing::STATUS_ACTIVE) {
            $this->observe($listing, $listing->price, MpPriceObservation::STATUS_OK, 'unchanged', null, $blockHash);
            $this->schedule($listing, ['observed_at' => $listing->price !== null ? now() : $listing->observed_at, 'fail_count' => 0,
                'matched_codes' => $matchedCodes], $res, $finalHash);

            return $this->result(MpPriceObservation::STATUS_OK, 'unchanged', $listing->price, 'block unchanged');
        }

        // Ключевые признаки товара (сторона, типоразмер, модель…) — один ИИ-вызов на товар, до первой проверки.
        if ($this->keyAttrs && $product->key_attrs_at === null && $this->governor->hasLlmBudget()) {
            try {
                if (($kaCost = $this->keyAttrs->ensure($product)) > 0) {
                    $this->governor->record('llm_call', 1, $kaCost);
                }
            } catch (\App\Services\Api\AiDeferredException $e) {
                return $this->deferForAi($listing, $e->getMessage());
            }
        }

        $pageTokensHaveCode = $codes !== [] && array_intersect($codes, array_keys(ArticleNormalizer::tokens($window))) !== [];
        // Первая проверка страницы — всегда с ИИ (решение владельца 20.11.2026): совпавший код не гарантирует товар
        // (armtek: «468881» в артикуле тормозных колодок; snab-lift: наш код в описании блока БУАД — цена блока;
        // nlp-group: наша качалка упомянута на странице замка). Дальше при переобходе — как раньше, по коду.
        $firstCheck = $listing->checked_at === null;
        $needLlm = $strict || $firstCheck || $structured === null || (!$structured['sku_matched'] && !$pageTokensHaveCode);
        $llm = null;
        $cost = 0.0;
        if ($needLlm && $this->llm) {
            if (!$this->governor->hasLlmBudget()) {
                $listing->forceFill(['next_check_at' => now()->addDay()->startOfDay()->addHours(2)])->save();

                return $this->result('quota', null, null, 'llm budget exhausted');
            }
            // Свой предел вызовов ИИ в минуту: прокси общий (300/мин на IP прода), пики мониторинга давали 429
            // разбору ответов поставщиков и генерации писем (20.10.2026: 20 тыс. отказов за 17–18.10). Сверх предела —
            // перенос проверки на 5–15 мин без наблюдения и без счётчика неудач.
            $perMinute = (int) config('monitoring.llm.per_minute', 150);
            if ($perMinute > 0) {
                $key = 'mon:llm:rpm:' . now()->format('YmdHi');
                \Illuminate\Support\Facades\Cache::add($key, 0, 120);
                if ((int) \Illuminate\Support\Facades\Cache::increment($key) > $perMinute) {
                    $listing->forceFill(['next_check_at' => now()->addMinutes(random_int(5, 15))])->save();

                    return $this->result('quota', null, null, 'llm per-minute limit');
                }
            }
            try {
                $llm = $this->llm->extract($product, $listing->url, $window);
            } catch (\App\Services\Api\AiDeferredException $e) {
                return $this->deferForAi($listing, $e->getMessage());
            }
            $cost = (float) $llm['cost_usd'];
            $this->governor->record('llm_call', 1, $cost);
            // На перепроверке выброса без ответа ИИ решать нельзя — сбой ИИ и при разметке; перегрузка ИИ-прокси
            // на любой проверке — повтор (иначе первая проверка прошла бы по одному коду без ИИ).
            // 402 — кончился баланс ИИ (RouterAI, 23.11.2026: 2 283 проверки ушли в отказ/«чужой товар» за 2 ч) — тоже повтор.
            $transientLlm = $llm['error'] !== null && preg_match('/HTTP (402|429|5\d\d)/', (string) $llm['error']);
            if ($llm['error'] !== null && ($structured === null || $strict || $transientLlm)) {
                // Отказ ИИ-прокси по перегрузке (nginx limit_req → 503, 429, 5xx) — не про страницу:
                // повтор через 30–60 мин без счётчика неудач (иначе 5 отказов подряд = листинг failed навсегда).
                if (preg_match('/HTTP (402|429|5\d\d)/', (string) $llm['error'])) {
                    $this->observe($listing, null, MpPriceObservation::STATUS_FAILED, 'none', 'llm: ' . $llm['error'], null, $cost);
                    $listing->forceFill(['checked_at' => now(), 'next_check_at' => now()->addMinutes(random_int(30, 60))])->save();

                    return $this->result(MpPriceObservation::STATUS_FAILED, null, null, 'llm transient: ' . $llm['error']) + ['cost_usd' => $cost];
                }

                return $this->fail($listing, 'llm: ' . $llm['error'], MpPriceObservation::STATUS_FAILED, $cost);
            }
        }

        $identity = $this->verifier->verify($product, $window, $structured, $llm, $context);
        // Страница-список без нашего артикула: модель «опознаёт» товар по общему названию среди соседних
        // карточек (M02384: «Отводка дверей кабины лифта (правая)» китайских BLT принята за отводку OTIS).
        // Карточка товара с блоком «похожие товары» тоже набирает цены и артикулы — её узнаём по заголовку:
        // опознанное моделью название и есть заголовок страницы (s-mechanics, M02384).
        if ($identity['accepted'] && $identity['method'] === 'llm_verified' && $this->looksLikeListingPage($window)
            && !ListingIdentityVerifier::quoteOnPage((string) $identity['evidence'], $context)) {
            $identity = ['accepted' => false, 'method' => null, 'confidence' => 0.0, 'reason' => 'list_page_no_code', 'evidence' => $identity['evidence']];
        }
        // Страница-список: цена модели должна стоять в карточке нашего товара (по разметке). M02384: у карточки
        // «TECHNA/DO2000, правая» на liftcomplete цены нет («Заказать») — модель взяла 9 847 ₽ соседней «Prima 3100RII».
        if ($identity['accepted'] && $structured === null && ($llm['price'] ?? null) !== null && $this->looksLikeListingPage($window)
            && !ListingIdentityVerifier::quoteOnPage((string) ($llm['evidence_identity'] ?? ''), $context)
            && \App\Support\Monitoring\ListCards::priceInOwnCard($html, $codes, (string) ($llm['evidence_identity'] ?? ''), (float) $llm['price']) === false) {
            $identity = ['accepted' => false, 'method' => null, 'confidence' => 0.0, 'reason' => 'price_other_card',
                'evidence' => mb_substr((string) ($llm['evidence_price'] ?? ''), 0, 400)];
        }
        // Перепроверка выброса: совпадения кода мало — ИИ обязан признать товар своим, а его цена — сойтись с ценой
        // разметки (armtek M00183: код в разметке совпал, на странице тормозные колодки за 6 804 ₽).
        if ($strict && $identity['accepted'] && $this->llm) {
            $identity = self::confirmOnRecheck($identity, $llm, $structured);
        }
        if (!$identity['accepted']) {
            $this->observe($listing, null, MpPriceObservation::STATUS_MISMATCH, $structured ? 'structured' : 'llm', $identity['reason'], $blockHash, $cost);
            if ($listing->price !== null) {
                $this->markChanged($listing);
            }
            $listing->forceFill([
                'status' => MpListing::STATUS_MISMATCH,
                'price' => null,
                'match_evidence' => $identity['evidence'] ?: $identity['reason'],
                'matched_codes' => $matchedCodes,
                'checked_at' => now(),
                'next_check_at' => null,
            ] + ($strict ? ['recheck_reason' => null, 'outlier_checked_at' => now()] : []))->save();

            return $this->result(MpPriceObservation::STATUS_MISMATCH, null, null, $identity['reason']) + ['cost_usd' => $cost];
        }

        // Разметка описывает основной товар страницы — её цена приоритетнее цены от модели
        // (бенч 14.10, nlp-group: разметка 268 ₽ верна, модель взяла 600 ₽ соседнего товара).
        // Модель при наличии разметки — только для проверки идентичности.
        $method = $structured !== null ? 'structured' : 'llm';
        $found = $method === 'structured' ? $structured : $llm;
        // Рецепт сайта и ИИ разошлись в цене (>25%) — цена по рецепту, расхождение в пометке для разбора.
        if (($structured['source'] ?? null) === 'recipe' && (float) ($llm['price'] ?? 0) > 0
            && abs((float) $llm['price'] - (float) $structured['price']) / max((float) $llm['price'], (float) $structured['price']) > 0.25) {
            $identity['extra_note'] = trim(($identity['extra_note'] ?? '') . ' recipe≠llm: ' . $llm['price']);
        }
        $price = $found['price'] ?? null;

        // Страница-список (категория, «похожие товары»): цену от модели принимаем, только если
        // в цитате с ценой есть наш артикул — иначе высок риск взять цену чужой позиции.
        if ($method === 'llm' && $price !== null && $codes !== [] && $this->looksLikeListingPage($window)) {
            $evidenceTokens = ArticleNormalizer::tokens((string) ($llm['evidence_price'] ?? '') . ' ' . (string) ($llm['evidence_identity'] ?? ''));
            if (array_intersect($codes, array_map('strval', array_keys($evidenceTokens))) === []) {
                $price = null;
                $found['price_kind'] = null;
            }
        }
        // Цена-заглушка сайта (одно значение у большой доли его товаров — «по запросу» под видом
        // цены; snab-lift: 1 500 ₽ у 41% и 15 000 ₽ у 23% карточек) — не цена.
        $placeholders = array_map('floatval', (array) (($site->stats_30d ?? [])['placeholder_prices'] ?? []));
        if ($price !== null && $placeholders !== [] && in_array(round((float) $price, 2), $placeholders, true)) {
            $price = null;
            $found['price_kind'] = 'on_request';
        }
        $fields = [
            'currency' => $price !== null ? (string) ($found['currency'] ?? 'RUB') : null,
            'price_kind' => $found['price_kind'] ?? ($price === null ? 'on_request' : 'retail'),
            // Разметка НДС не знает, ИИ видит его не всегда — подпись у цены / общая фраза сайта (VatDetector).
            'vat_included' => $found['vat_included'] ?? ($price !== null ? \App\Support\Monitoring\VatDetector::detect($text, (float) $price) : null),
            'price_unit' => $found['price_unit'] ?? null,
            'price_unit_qty' => $found['price_unit_qty'] ?? null,
            'min_order_qty' => $llm['min_order_qty'] ?? null,
            'availability' => $found['availability'] ?? ($llm['availability'] ?? null),
            'stock_qty' => $llm['stock_qty'] ?? null,
            'lead_days' => $llm['lead_days'] ?? null,
            'price_evidence' => mb_substr((string) ($method === 'llm' ? ($llm['evidence_price'] ?? '') : ($structured['source'] ?? '') . ' ' . ($structured['evidence'] ?? '')), 0, 400),
            'match_method' => $identity['method'],
            'match_confidence' => $identity['confidence'],
            'match_evidence' => $identity['evidence'],
            'matched_codes' => $matchedCodes,
        ];
        if ($strict) {
            $fields += ['recheck_reason' => null, 'outlier_checked_at' => now(), 'outlier_checked_price' => $price];
        }
        $siteFlags = ['publishes_prices' => $price !== null ? true : $site->publishes_prices];
        if (($fields['availability'] ?? null) && $fields['availability'] !== 'unknown') {
            $siteFlags['publishes_stock'] = true;
        }
        $site->forceFill($siteFlags)->save();

        // Цены нет («по запросу») — старую НЕ держим (урок CE), листинг жив.
        if ($price === null) {
            if ($listing->price !== null) {
                $this->markChanged($listing);
            }
            $this->observe($listing, null, MpPriceObservation::STATUS_NO_PRICE, $method, $this->noteWithAttr('no price', $identity), $blockHash, $cost, $fields);
            $this->schedule($listing, $fields + ['price' => null, 'price_method' => $method, 'status' => MpListing::STATUS_ACTIVE, 'fail_count' => 0], $res, $finalHash, $blockHash);

            return $this->result(MpPriceObservation::STATUS_NO_PRICE, $method, null, 'no price') + ['cost_usd' => $cost];
        }

        // Скачок ×3 к текущей цене — только с повтором (через 1–2 дня, не через цикл).
        $reference = $listing->price;
        $markupFixesLlm = $method === 'structured' && $listing->price_method === 'llm';
        $ratio = (float) config('monitoring.sanity.jump_ratio', 3.0);
        // На перепроверке выброса цена только что подтверждена ИИ — повтор «скачка» через 1–2 дня не нужен.
        if (!$strict && !$markupFixesLlm && $reference && $reference > 0 && ($price / $reference > $ratio || $reference / $price > $ratio)) {
            $prev = MpPriceObservation::query()->where('listing_id', $listing->id)->orderByDesc('observed_at')->orderByDesc('id')->first();
            $tol = (float) config('monitoring.sanity.jump_confirm_tolerance', 0.05);
            $confirmed = $prev && $prev->status === MpPriceObservation::STATUS_SUSPICIOUS && $prev->price
                && abs($prev->price - $price) / $price <= $tol;
            if (!$confirmed) {
                $this->observe($listing, $price, MpPriceObservation::STATUS_SUSPICIOUS, $method, "jump from {$reference}", $blockHash, $cost, $fields);
                $listing->forceFill([
                    'status' => MpListing::STATUS_SUSPICIOUS,
                    'checked_at' => now(),
                    'next_check_at' => now()->addHours((int) config('monitoring.sanity.jump_recheck_hours', 36)),
                ])->save();

                return $this->result(MpPriceObservation::STATUS_SUSPICIOUS, $method, $price, "jump from {$reference}") + ['cost_usd' => $cost];
            }
        }

        $status = $this->isOutlier($listing, $price, $matchedCodes, count($codes)) ? MpListing::STATUS_SUSPICIOUS : MpListing::STATUS_ACTIVE;
        if ($reference === null || abs($reference - $price) >= 0.01 || $listing->status !== $status) {
            $this->markChanged($listing);
        }
        $this->observe($listing, $price, $status === MpListing::STATUS_ACTIVE ? MpPriceObservation::STATUS_OK : MpPriceObservation::STATUS_SUSPICIOUS,
            $method, $this->noteWithAttr($status === MpListing::STATUS_ACTIVE ? ($via === 'headless' ? 'headless' : null) : 'outlier vs median', $identity), $blockHash, $cost, $fields);
        $this->schedule($listing, $fields + [
            'price' => $price,
            'price_method' => $method,
            'status' => $status,
            'observed_at' => now(),
            'fail_count' => 0,
        ], $res, $finalHash, $blockHash);

        return $this->result($status === MpListing::STATUS_ACTIVE ? MpPriceObservation::STATUS_OK : MpPriceObservation::STATUS_SUSPICIOUS, $method, $price, $via) + ['cost_usd' => $cost];
    }

    /**
     * Расхождение ключевого признака при совпавшем артикуле — в заметку наблюдения («attr≠code: сторона: левая»):
     * по ним отчёт «проверьте наименование позиции» (решение владельца 22.10.2026).
     */
    /**
     * Перепроверка выброса: принятую страницу подтверждаем ИИ — товар тот же (is_same_product=true) и цена ИИ
     * (если он её видит) сходится с ценой разметки в пределах 25% (НДС, округления). Иначе — «чужой товар».
     *
     * @param array{accepted: bool, method: ?string, confidence: float, reason: string, evidence: string} $identity
     * @param array<string,mixed>|null $llm
     * @param array<string,mixed>|null $structured
     * @return array{accepted: bool, method: ?string, confidence: float, reason: string, evidence: string}
     */
    public static function confirmOnRecheck(array $identity, ?array $llm, ?array $structured): array
    {
        $reject = fn (string $reason, string $evidence) => ['accepted' => false, 'method' => null, 'confidence' => 0.0,
            'reason' => $reason, 'evidence' => mb_substr($evidence, 0, 400)];
        if ($llm === null || ($llm['is_same_product'] ?? null) !== true) {
            return $reject('recheck_unconfirmed', (string) ($llm['evidence_identity'] ?? ''));
        }
        $llmPrice = isset($llm['price']) ? (float) $llm['price'] : 0.0;
        $markupPrice = isset($structured['price']) ? (float) $structured['price'] : 0.0;
        if ($llmPrice > 0 && $markupPrice > 0 && abs($llmPrice - $markupPrice) / max($llmPrice, $markupPrice) > 0.25) {
            return $reject('recheck_price_unconfirmed', "markup {$markupPrice} vs llm {$llmPrice}: " . (string) ($llm['evidence_price'] ?? ''));
        }

        return $identity;
    }

    private function noteWithAttr(?string $note, array $identity): ?string
    {
        $attr = $identity['attr_note'] ?? null;
        $note = $attr ? trim(($note ? $note . '; ' : '') . 'attr≠code: ' . $attr) : $note;
        if (!empty($identity['extra_note'])) {
            $note = trim(($note ? $note . '; ' : '') . $identity['extra_note']);
        }

        return $note !== null ? mb_substr($note, 0, 250) : null;
    }

    /** Цены позиции изменились — курсор выдачи (GET …/prices?updated_since) их подхватит. */
    private function markChanged(MpListing $listing): void
    {
        if ($listing->bench) {
            return;
        }
        \Illuminate\Support\Facades\DB::table('program_items')->where('product_id', $listing->product_id)
            ->update(['prices_changed_at' => now()]);
    }

    /**
     * Коды товара, найденные ТОКЕНОМ в тексте страницы.
     *
     * @param array<int,string> $codes
     * @return array<int,string>
     */
    private function matchedCodes(array $codes, string $text): array
    {
        if ($codes === []) {
            return [];
        }
        $tokens = array_map('strval', array_keys(ArticleNormalizer::tokens($text)));

        return array_values(array_intersect(array_map('strval', $codes), $tokens));
    }

    /**
     * Выброс ×4 от медианы при ≥4 ценах (флаг храним в БД, не считаем на лету). Сравниваем с ценами
     * ТОГО ЖЕ варианта: если страница сопоставлена по конкретным кодам, а у товара их несколько, —
     * только со страницами, где есть хотя бы один из этих кодов (M02502: ремни 550/600/650 мм под
     * одним товаром — 550 ₽ за D4×600 считался выбросом на фоне 5 000 ₽ за другие длины).
     */
    private function isOutlier(MpListing $listing, float $price, array $mine = [], int $productCodeCount = 0): bool
    {
        $rows = MpListing::query()
            ->where('product_id', $listing->product_id)->where('id', '!=', $listing->id)
            ->where('status', MpListing::STATUS_ACTIVE)->where('bench', false)->whereNotNull('price')
            ->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', 'RUB'))
            ->get(['price', 'matched_codes', 'match_method', 'match_evidence']);
        if ($mine !== [] && $productCodeCount > 1) {
            $rows = $rows->filter(fn ($r) => array_intersect(
                \App\Support\Monitoring\ItemScope::listingCodes($r->matched_codes, $r->match_method, $r->match_evidence), $mine) !== []);
        }
        $others = $rows->pluck('price')->map(fn ($p) => (float) $p)->all();
        $all = array_merge($others, [$price]);
        if (count($all) < (int) config('monitoring.sanity.outlier_min_prices', 4)) {
            return false;
        }
        sort($all);
        $n = count($all);
        $median = $n % 2 ? $all[intdiv($n, 2)] : ($all[$n / 2 - 1] + $all[$n / 2]) / 2;
        $r = (float) config('monitoring.sanity.outlier_ratio', 4.0);

        return $median > 0 && ($price / $median > $r || $median / $price > $r);
    }

    private function gone(MpListing $listing, string $obsStatus, string $note): array
    {
        if ($listing->price !== null) {
            $this->markChanged($listing);
        }
        $this->observe($listing, null, $obsStatus, 'none', $note);
        $listing->forceFill([
            'status' => MpListing::STATUS_GONE,
            'price' => null,
            'checked_at' => now(),
            'next_check_at' => null,
        ])->save();

        return $this->result(MpPriceObservation::STATUS_GONE, null, null, $note);
    }

    private function fail(MpListing $listing, string $note, string $obsStatus = MpPriceObservation::STATUS_FAILED, float $cost = 0.0): array
    {
        $this->observe($listing, null, $obsStatus, 'none', $note, null, $cost);
        $fails = (int) $listing->fail_count + 1;
        $backoff = (array) config('monitoring.retry.backoff_minutes', [60, 360, 1440]);
        $max = (int) config('monitoring.retry.max_fails', 5);
        $listing->forceFill([
            'fail_count' => $fails,
            'status' => $fails >= $max ? MpListing::STATUS_FAILED : $listing->status,
            'checked_at' => now(),
            'next_check_at' => now()->addMinutes((int) ($backoff[min($fails - 1, count($backoff) - 1)] ?? 1440)),
        ])->save();
        Log::info('ListingChecker: fail', ['listing_id' => $listing->id, 'fails' => $fails, 'note' => $note]);

        return $this->result(MpPriceObservation::STATUS_FAILED, null, null, $note) + ['cost_usd' => $cost];
    }

    /** @param array<string,mixed> $fields */
    private function schedule(MpListing $listing, array $fields, ?FetchResult $res = null, ?string $finalHash = null, ?string $blockHash = null): void
    {
        $days = $this->refreshDaysFor((int) $listing->product_id);
        $jitter = (int) config('monitoring.schedule.jitter_pct', 10);
        $minutes = (int) round($days * 1440 * (1 + random_int(-$jitter, $jitter) / 100));
        $update = $fields + [
            'checked_at' => now(),
            'next_check_at' => now()->addMinutes($minutes),
        ];
        if ($res) {
            $update['etag'] = $res->headers['etag'] ?? null;
            $update['last_modified'] = $res->headers['last_modified'] ?? null;
        }
        if ($finalHash) {
            $update['final_url_hash'] = $finalHash;
        }
        if ($blockHash) {
            $update['content_hash'] = $blockHash;
        }
        $listing->forceFill($update)->save();
    }

    /**
     * Каденция переобхода = самая частая site_refresh_days среди активных программ,
     * где есть этот товар (иначе дефолт).
     */
    private function refreshDaysFor(int $productId): int
    {
        $days = \Illuminate\Support\Facades\DB::table('program_items as pi')
            ->join('monitoring_programs as p', 'p.id', '=', 'pi.program_id')
            ->where('pi.product_id', $productId)->where('pi.active', true)
            ->where('p.status', 'active')->whereNull('p.deleted_at')
            ->min('p.site_refresh_days');

        return max(1, (int) ($days ?: config('monitoring.default_refresh_days', 14)));
    }

    /** @param array<string,mixed> $fields */
    private function observe(MpListing $listing, ?float $price, string $status, string $method, ?string $note, ?string $hash = null, float $cost = 0.0, array $fields = []): void
    {
        MpPriceObservation::create([
            'listing_id' => $listing->id,
            'product_id' => $listing->product_id,
            'price' => $price,
            'currency' => $price !== null ? ($fields['currency'] ?? $listing->currency ?? 'RUB') : null,
            'price_kind' => $fields['price_kind'] ?? null,
            'vat_included' => $fields['vat_included'] ?? null,
            'price_unit' => $fields['price_unit'] ?? null,
            'availability' => $fields['availability'] ?? null,
            'method' => $method,
            'status' => $status,
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'content_hash' => $hash,
            'cost_usd' => $cost,
            'observed_at' => now(),
        ]);
    }

    /** В окне вокруг товара много разных цен — похоже на категорию/список товаров. */
    private function looksLikeListingPage(string $window): bool
    {
        if (!preg_match_all('~(\d[\d \x{00A0}]{1,9}(?:[.,]\d{1,2})?)\s?(?:₽|руб|р\.)~u', $window, $m)) {
            return false;
        }
        $distinct = array_unique(array_map(fn ($v) => preg_replace('~[\s\x{00A0}]~u', '', $v), $m[1]));
        // Каталог с карточками «Артикул: … Цена» (liftcomplete, M02384): в окне 2–3 цены, но артикулов много.
        $cards = preg_match_all('~артикул\s*:~iu', $window);

        return count($distinct) >= 4 || (count($distinct) >= 2 && $cards >= 3);
    }

    private function looksLikeCaptcha(string $body): bool
    {
        return strlen($body) < 30000 && preg_match(self::CAPTCHA_RE, mb_strtolower(mb_substr($body, 0, 20000))) === 1;
    }

    /**
     * Нет места на своём ИИ-шлюзе (DeferredAi): проверка — через 20–40 мин, без наблюдения и без счётчика неудач.
     * Днём шлюз занят — такие проверки сами уходят на ночь, когда места свободны.
     */
    private function deferForAi(MpListing $listing, string $why): array
    {
        $listing->forceFill(['next_check_at' => now()->addMinutes(random_int(20, 40))])->save();

        return $this->result('quota', null, null, 'ai deferred: ' . $why);
    }

    private function result(string $status, ?string $method, ?float $price, ?string $note): array
    {
        return ['status' => $status, 'method' => $method, 'price' => $price, 'note' => $note];
    }
}
