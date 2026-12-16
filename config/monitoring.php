<?php

/*
 * Мониторинг цен (IQOT-Lite / Гибрид). Дизайн: docs/monitoring-design.md, Ф0: docs/monitoring-f0-spec.md.
 * Без MONITORING_ENABLED плановые команды молчат (ручной прогон — --force).
 */
return [

    'enabled' => (bool) env('MONITORING_ENABLED', false),

    // Какие страницы товара видит каждая позиция (ListingItemAffinity, 08.12.2026): деталь вместо товара, страница ближе
    // к другой позиции. Пересчёт в refresh-coverage; выключить — false (скрытые пары останутся как есть).
    'item_affinity' => (bool) env('MONITORING_ITEM_AFFINITY', true),

    // Робот представляется своим именем, со страницей контактов (решение владельца 16.12.2026, после жалобы сайта
    // хостеру; до этого — UA браузера). В robots.txt на него действует группа IQOTBot, иначе «*».
    'user_agent' => env('MONITORING_UA', 'Mozilla/5.0 (compatible; IQOTBot/1.0; +https://iqot.ru/bot)'),

    'fetch' => [
        'timeout' => (int) env('MONITORING_FETCH_TIMEOUT', 20),
        'connect_timeout' => 10,
        'max_bytes' => 5_000_000,
        'respect_robots' => true,
        'robots_cache_hours' => 12,
        // Пилот 14.10: 1 запрос/с к небольшому B2B-сайту (lift-snab, Bitrix «Метрика») → бан IP сервера.
        'default_rate_ms' => (int) env('MONITORING_DOMAIN_RATE_MS', 4000),
        // Текста меньше порога → вероятная JS-заглушка → headless-фолбэк.
        'http_min_chars' => 300,
        'block_days' => 7,
        // Предел страниц с одного сайта в сутки (МСК), все виды обхода; 0 — без предела. Индексации — своя доля, index.site_per_day.
        'site_per_day' => (int) env('MONITORING_SITE_PER_DAY', 500),
        // Сайт подряд не отвечает → остановка на down_days (по нарастающей), см. SiteGuard.
        'down_after_fails' => 5,
        'down_after_minutes' => 10,
        'down_days' => [1, 3, 7, 30],
        'headless' => (bool) env('MONITORING_HEADLESS', true),
    ],

    // Исходящие каналы (EgressPool): JSON-список {"name","proxy"?,"fallback"?}. Пусто → только
    // «direct» (IP сервера IQOT). proxy — http://host:3128 (tinyproxy на наших хостах, доступ
    // по IP прода, deploy/relay/provision-egress-proxy.sh). fallback — канал только на случай,
    // когда основные забанены сайтом (хост, который сам обходит те же сайты или несёт почту).
    'egress' => [
        'channels' => json_decode((string) env('MONITORING_EGRESS', '[]'), true) ?: [],
        // Бан канала сайтом (401/403/капча) — на столько часов этот домен уходит на другой канал.
        'ban_hours' => (int) env('MONITORING_EGRESS_BAN_HOURS', 72),
        // Забанил столько каналов → сайт блокируется целиком (антибот против IP дата-центров:
        // перебор IP бесполезен и светит резервные каналы). 0 — перебирать все.
        // 1 (решение владельца 16.12.2026): сайт закрыл нам доступ — с другого адреса не заходим.
        'max_bans_per_site' => (int) env('MONITORING_EGRESS_MAX_BANS_PER_SITE', 1),
        // Отказ самого прокси — канал в хвост очереди на столько секунд (0 — выкл.).
        'down_seconds' => (int) env('MONITORING_EGRESS_DOWN_SECONDS', 300),
    ],

    // Ф3 «Гибрид»: проверочные КП к ценам сайтов. Отправка реальных писем поставщикам — только
    // при send_enabled (выбор позиций, сбор ответов и «бесплатные» сверки работают и без него).
    // Тарификация покрытых позиций (docs/monitoring-design.md §11a): начисление за сутки, списание с баланса
    // еженедельно и в конце периода подписки; при нехватке средств — предупреждение, через grace_days — пауза.
    'billing' => [
        'enabled' => (bool) env('MONITORING_BILLING_ENABLED', true),
        'start_date' => env('MONITORING_BILLING_FROM', '2026-10-15'), // решение владельца 16.10.2026: «со вчерашней»
        'charge_every_days' => (int) env('MONITORING_BILLING_EVERY_DAYS', 7),
        'grace_days' => (int) env('MONITORING_BILLING_GRACE_DAYS', 3),
        'timezone' => 'Europe/Moscow',
    ],

    'hybrid' => [
        'send_enabled' => (bool) env('MONITORING_HYBRID_SEND', false),
        // Сайты с ценой, но без поставщика IQOT → проверка как кандидата в поставщики (SiteSupplierDiscovery,
        // решение владельца 20.11.2026): сколько сайтов за прогон шага sync (каждые 30 мин), 0 — выключено.
        'site_discovery_per_run' => (int) env('MONITORING_SITE_DISCOVERY_PER_RUN', 20),
        // Профильный пул IQOT в кандидатах волн RfqPlanner (без него — только поставщики с товаром на сайте).
        // 16.10.2026 подборщик отдавал одних и тех же первых по id «универсалов» на все товары (3 783 запроса) —
        // теперь порядок по ожидаемой отдаче и только поставщики со свободной ёмкостью.
        'pool_enabled' => (bool) env('MONITORING_HYBRID_POOL', false),
        // Волны запросов КП (решение владельца 27.10.2026, RfqPlanner): цель — target_prices цен по позиции
        // (КП + надёжные цены сайтов, если target_counts_site); волна — по убыванию ожидаемой отдачи, пока ожидаемые
        // КП не покроют дефицит, не больше wave_max поставщиков; следующая — когда письма волны ушли и прошло
        // wave_wait_days без набора цели (замер: 93% КП приходят за 5 дней). 1 позиция = 1 письмо.
        'target_prices' => (int) env('MONITORING_HYBRID_TARGET_PRICES', 6),
        'target_counts_site' => (bool) env('MONITORING_HYBRID_TARGET_COUNTS_SITE', true),
        'wave_max' => (int) env('MONITORING_HYBRID_WAVE_MAX', 30),
        'wave_wait_days' => (int) env('MONITORING_HYBRID_WAVE_WAIT_DAYS', 5),
        // Ожидаемая отдача поставщика — доля писем с ценой за yield_window_days, подтянутая к средней с весом
        // yield_prior_weight писем (новичок — средняя); у кого товар найден на сайте — не ниже site_yield
        // (замер 27.10.2026: «по запросу» — 13% КП, основной режим — 0,89% на письмо).
        'yield_window_days' => (int) env('MONITORING_HYBRID_YIELD_DAYS', 180),
        'yield_prior_weight' => (int) env('MONITORING_HYBRID_YIELD_WEIGHT', 20),
        'site_yield' => (float) env('MONITORING_HYBRID_SITE_YIELD', 0.13),
        // Не спрашивать пул: наши и тестовые адреса (e-mail целиком или домен). Свои ящики владельца — в .env прода.
        // Однотипные позиции пула (HomogeneousKey: тип + бренд + название без цифр) — в одно письмо, до N штук
        // (решение владельца 19.10.2026); разнотипные — по одной, как в обычной рассылке.
        'pool_max_per_letter' => (int) env('MONITORING_HYBRID_POOL_PER_LETTER', 4),
        'pool_exclude' => array_values(array_filter(array_map('trim', explode(',', (string) env('MONITORING_HYBRID_POOL_EXCLUDE', 'liftway.ru'))))),
    ],

    // Суточные квоты (MonitoringGovernor). Общие на все программы.
    'quotas' => [
        'yandex_query' => (int) env('MONITORING_YANDEX_PER_DAY', 2000),
        'fetch_http' => (int) env('MONITORING_FETCHES_PER_DAY', 20000),
        'fetch_headless' => (int) env('MONITORING_HEADLESS_PER_DAY', 1500),
        // Обход карточек сайтов по sitemap (индекс заголовков/артикулов) — отдельно от проверок цен.
        'fetch_index' => (int) env('MONITORING_INDEX_PER_DAY', 60000),
        // Те же страницы каталога у сайтов, открывающихся только браузером (snab-lift, euromehanika) — рендер Chrome.
        'fetch_index_headless' => (int) env('MONITORING_INDEX_HEADLESS_PER_DAY', 4000),
        'llm_usd' => (float) env('MONITORING_LLM_USD_PER_DAY', 5),
        // Проверочные письма Гибрида (Ф3) в сутки — делят ящики и капы получателей с заявками.
        'email' => (int) env('MONITORING_EMAILS_PER_DAY', 100),
    ],

    // Индекс каталогов (шаг 3 плана лидеров, 26.11.2026): лидеры — сайты, где у нас ≥ leader_min_priced цен;
    // их страницы обновляются раз в leader_refresh_days и идут первыми, остальные — раз в refresh_days на остаток
    // квоты. Страницы, загруженные до того, как индекс начал сохранять цену (price_since), у лидеров перегружаются.
    'index' => [
        // Выключатель индексации: обход страниц каталога, sitemap --all, catalog-crawl --auto. Проверки цен не зависят.
        'enabled' => (bool) env('MONITORING_INDEX_ENABLED', true),
        'site_per_day' => (int) env('MONITORING_INDEX_SITE_PER_DAY', 300),
        'leader_min_priced' => (int) env('MONITORING_INDEX_LEADER_MIN_PRICED', 30),
        'leader_refresh_days' => (int) env('MONITORING_INDEX_LEADER_REFRESH_DAYS', 7),
        'refresh_days' => (int) env('MONITORING_INDEX_REFRESH_DAYS', 30),
        'price_since' => env('MONITORING_INDEX_PRICE_SINCE', '2026-11-25 12:00:00'),
    ],

    'llm' => [
        'model' => env('MONITORING_LLM_MODEL', 'gpt-4o-mini'),
        'timeout' => (int) env('MONITORING_LLM_TIMEOUT', 60),
        // Предел вызовов ИИ мониторингом в минуту — половина общего лимита прокси (300/мин), остальное письмам/ответам.
        'per_minute' => (int) env('MONITORING_LLM_PER_MINUTE', 150),
        'max_tokens' => 550, // + сверка ключевых признаков (attrs)
        // Окно текста вокруг упоминаний артикула/названия и общий потолок (не «первые 7000»).
        'window_chars' => 2500,
        'max_chars' => 8000,
    ],

    // Ключевые признаки товара из наименования (KeyAttributeExtractor): один вызов на товар.
    'key_attrs' => [
        'model' => env('MONITORING_KEY_ATTRS_MODEL', 'gpt-4.1-mini'),
    ],

    // $ за 1M токенов [вход, выход]. Поиск модели — точное имя, затем самый длинный префикс
    // (урок CE: «gpt-4o» перехватывал «gpt-4o-mini-2024-07-18» → учёт ×5).
    'llm_prices' => [
        'gpt-4o-mini' => [0.15, 0.60],
        'gpt-4o' => [2.50, 10.00],
        'gpt-4.1-mini' => [0.40, 1.60],
        'gpt-4.1-nano' => [0.10, 0.40],
        'gpt-5-nano' => [0.05, 0.40],
        'gpt-5-mini' => [0.25, 2.00],
        // RouterAI (₽ за токен из их /models, по 81,79 ₽/$ — как в mzCorp). Фактический расход — usage.cost в ₽ (ai_usage_daily).
        'qwen/qwen3.8-27b' => [0.23, 1.37],
    ],

    'sanity' => [
        'jump_ratio' => 3.0,           // скачок к текущей цене — только с повтором
        'jump_recheck_hours' => 36,    // повтор через 1–2 дня, не через цикл
        'jump_confirm_tolerance' => 0.05,
        'outlier_ratio' => 4.0,        // ×4 от медианы
        'outlier_min_prices' => 4,
    ],

    'retry' => [
        'backoff_minutes' => [60, 360, 1440],
        'max_fails' => 5,
    ],

    // Каденция переобхода листинга, если товар не входит ни в одну активную программу.
    'default_refresh_days' => 14,

    'schedule' => [
        'jitter_pct' => 10, // разброс next_check_at, чтобы не было пиков по домену
        'dispatch_batch' => (int) env('MONITORING_DISPATCH_BATCH', 500),
    ],

    'import' => [
        'max_rows_per_call' => 5000,
        'chunk' => 500,
    ],

    // Решение владельца (2026-10-14): маркетплейсы и агрегаторы игнорируем.
    // Совпадение по подстроке хоста (как SupplierTargetingService::BLOCKED).
    // Поиск листингов (Ф1). mode: sync — синхронный Search API (≈488 ₽/1000 днём), deferred —
    // отложенный (≈30,5 ₽/1000), требует квоты отложенного режима в Yandex Cloud (без неё 429).
    // Ставка НДС, %: сводка цен в API (best/min/median/max) приводится к базе «с НДС» (24.11.2026).
    'vat_percent' => (float) env('MONITORING_VAT_PERCENT', 22),

    'search' => [
        'mode' => env('MONITORING_SEARCH_MODE', 'sync'),
        'results_per_query' => (int) env('MONITORING_SEARCH_RESULTS', 10),
        // Дефолты агрессивности (пресет «Стандарт»); рабочие значения — MonitoringSettings
        // (/manage/monitoring/settings). Замер 14.10: 4 LLM-запроса/25 кандидатов ≈ 90% полноты от 8.
        'queries_per_product' => (int) env('MONITORING_SEARCH_QUERIES', 4),
        'max_candidates' => (int) env('MONITORING_SEARCH_MAX_CANDIDATES', 25),
        'max_per_domain' => 2,
        'deferred_poll_seconds' => 5,
        'deferred_max_wait_seconds' => 180,
        // Повтор поиска: найдено — раз в N дней (новые продавцы); не найдено — 30/60/90 дней.
        'research_found_days' => 30,
        'research_not_found_days' => [30, 60, 90],
        // «Дожим» (решение владельца 21.11.2026): поиск по пресету не дал ни одной цены — сразу следующие заходы
        // глубже, [запросов, кандидатов] (не меньше пресета), без повтора уже заданных запросов и найденных страниц.
        // После последней ступени — обычный повтор research_not_found_days, сразу на последней ступени.
        'escalation' => [[4, 25], [8, 25]],
        // Цена Яндекса за 1000 запросов, ₽ (для учёта расходов).
        'rub_per_1000' => ['sync' => 488.0, 'deferred' => 30.5],
    ],

    'blocked_domains' => [
        'ozon.', 'wildberries.', 'joom.', 'dns-shop.ru', 'onlinetrade.ru', 'vseinstrumenti.ru', 'lemanapro.ru',
        'megastroy.com', 'livemaster.ru', 'autopiter.ru', 'euroauto.ru', 'citilink.ru', 'mvideo.ru', 'eldorado.ru',
        'ozon.ru', 'wildberries.ru', 'market.yandex.ru', 'avito.ru', 'sbermegamarket.ru', 'megamarket.ru',
        'kazanexpress.ru', 'aliexpress.', 'alibaba.', 'made-in-china.', 'amazon.', 'ebay.', 'youla.ru',
        'tiu.ru', 'pulscen.ru', 'satom.ru', 'blizko.ru', 'all.biz', 'prom.ua', 'sima-land.ru',
        'sportmaster.ru', 'lamoda.ru', 'ostin.com', 'farpost.ru', 'olx.', 'emex.ru',
        // Собственные ресурсы (LazyLift) — не рынок: их цены не мониторим и в покрытие не считаем.
        'liftway.ru',
        // Сайты клиента mzCorp (24.11.2026): находились служебные страницы его поиска — 269 страниц, все мимо.
        'mylift.ru', 'myzip.ru',
        'yandex.ru', 'google.', 'youtube.', 'rutube.ru', 'dzen.ru', 'wikipedia.', 'vk.com', 'ok.ru',
        'facebook.', 'instagram.', 'twitter.', 'x.com', 'tiktok.', 'pinterest.', 'linkedin.',
        'hh.ru', 'vc.ru', 'pikabu.ru', 'otvet.mail.ru', 'forum.',
        '2gis.ru', 'yell.ru', 'zoon.ru', 'cataloxy.ru', 'flamp.ru', 'orgpage.ru', 'spr.ru',
        'rusprofile.ru', 'list-org.com', 'checko.ru', 'b2b-center.ru',
        'tr-page.', 'translate.', 'turbopages.org', 'manualslib.',
    ],

    // Внутренние коды учётных систем клиента — не артикул (урок LazyLift: КСУ НСИ, УПП, МТР, ЕИСЗ).
    'internal_code_patterns' => [
        '/\b(КСУ\s*НСИ|НСИ|УПП|МТР|ЕИСЗ|ЕНС|SAP)\b/u',
    ],

    // Токены «серий/линеек» из названий — не артикул (урок LazyLift: ECO3000 привязал чужой товар).
    'series_tokens' => [
        'ECO3000', 'GEN2', 'GEN3', 'MRL', 'MONOSPACE', 'MINISPACE', 'SYNERGY', 'EVOLUTION',
    ],

    // Синонимы брендов → канон (нормализуется BrandNormalizer).
    'brand_aliases' => [
        'THYSSENKRUPP' => 'TKE', 'THYSSEN' => 'TKE', 'TKELEVATOR' => 'TKE', 'TK' => 'TKE',
        'OTISELEVATOR' => 'OTIS',
        'KONECORPORATION' => 'KONE',
        'SCHINDLERGROUP' => 'SCHINDLER',
        'МЛЗ' => 'MLZ', 'MOGILEVLIFTMASH' => 'MLZ', 'МОГИЛЕВЛИФТМАШ' => 'MLZ',
        'ЩЛЗ' => 'SHLZ', 'ЩЕРБИНСКИЙЛИФТОСТРОИТЕЛЬНЫЙЗАВОД' => 'SHLZ',
        'КМЗ' => 'KMZ', 'КАРАЧАРОВСКИЙМЕХАНИЧЕСКИЙЗАВОД' => 'KMZ',
    ],
];
