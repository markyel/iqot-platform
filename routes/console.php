<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Расписание задач
Schedule::command('queue:work --stop-when-empty')->everyMinute()->withoutOverlapping();

// Проверка и списание средств за выполненные позиции (каждый час)
Schedule::command('balance:check-completed-items')->hourly();

// Разморозка средств за невыполненные заявки (меньше 3 ответов за неделю)
Schedule::command('balance:release-expired')->daily();

// Продление тарифов пользователей
Schedule::command('tariffs:renew')->daily();

// Синхронизация публичного каталога
Schedule::command('catalog:sync')->hourly();

// Публичный API: обработка inbox (классификация) — каждые 5 минут.
Schedule::command('api:inbox:process')->everyFiveMinutes()->withoutOverlapping();

// Публичный API: SLA модерации — неразобранная за 24ч позиция решается автоматически,
// позиции с истёкшим deadline до рассылки снимаются с разморозкой. Флаг
// API_MODERATION_SLA_ENABLED (команда сама проверяет).
Schedule::command('api:moderation-sla')->hourly()->withoutOverlapping();

// Рассылка: диспетчер очереди писем (замена n8n «Send Emails»).
// Рабочее окно — Пн–Пт 08:00–21:00 по Europe/Riga (как в n8n Within Work Hours).
Schedule::command('emails:dispatch-pending')
    ->everyMinute()
    ->timezone('Europe/Riga')
    ->weekdays()
    ->between('8:00', '21:00')
    ->withoutOverlapping();

// Досыл по пулу расширения (волна 2): раз в день в начале рабочего окна проверяем
// заявки с придержанной волной 2 (старше followup_delay_days) — при малом отклике
// отпускаем письма в рассылку, иначе отменяем. Флаг EMAILS_POOL_FOLLOWUP_ENABLED.
Schedule::command('emails:dispatch-followup')
    ->dailyAt('8:05')
    ->timezone('Europe/Riga')
    ->weekdays()
    ->withoutOverlapping();

// Повтор отложенных гейтом качества батчей (discovery-first): когда discovery добрал
// поставщиков (deferred_batches.status=ready) — генерим повторно без гейта. Каждые 15
// мин. Флаг EMAILS_POOL_GATE_ENABLED (команда сама проверяет).
Schedule::command('emails:retry-deferred')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Накопительная отсрочка по загрузке получателей (Version A): выпуск накопленных
// анонимных батчей (reason='recipient_load'), когда набралось target однородных позиций
// / пул разгрузился / истёк max_hold. Каждые 15 мин. Флаг EMAILS_LOAD_DEFER_ENABLED
// (команда сама проверяет).
Schedule::command('emails:process-load-deferred')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// «Ящик на батч»: удаление ящиков с истёкшим сроком (дедлайн + 7 дн / 21 день) в Beget.
// Не зависит от ALIAS_EXP_ENABLED — при выключенной ветке живые ящики всё равно доживают и удаляются.
Schedule::command('alias-exp drop-expired')
    ->dailyAt('03:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Пробационный возврат отсидевшихся спам-отключённых ящиков (дополняет спам-гвард,
// чей авто-возврат мёртв из-за замкнутого круга). Раз в сутки рано утром по МСК,
// ПЕРЕД прогревом. Флаг EMAILS_REVIVAL_ENABLED (команда сама проверяет).
// Восстановлено 16.10.2026 (случайно удалено 09.07 в 904004e).
Schedule::command('emails:revive-senders')
    ->dailyAt('04:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Прогрев отправителей (Phase 3): суточный пересчёт senders.daily_limit — рампа за
// успешный день / сброс+блок при бане. Флаг EMAILS_WARMUP_ENABLED (команда сама
// проверяет). Раз в сутки рано утром по МСК (до рабочего окна рассылки).
Schedule::command('emails:warmup-ramp')
    ->dailyAt('04:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Адаптивный дневной cap получателей по вовлечённости (ответил → к max 15; нет
// реакции/баунсы → к min 5; иначе база 10). Раз в сутки рано утром по МСК.
Schedule::command('emails:recompute-recipient-caps')
    ->dailyAt('04:45')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Пополнение основного пула ящиков до цели на живых доменах Beget (решение владельца 27.10.2026): после возврата
// (04:00) и прогрева (04:30) — счёт рабочих учитывает вернувшихся; до плана дня (07:30) — новый ящик со стартовым
// лимитом успевает в план. Флаг EMAILS_MAILBOX_REPLENISH_ENABLED (команда сама проверяет).
Schedule::command('emails:replenish-mailboxes')
    ->weekdays()
    ->dailyAt('05:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Стиль писем новых ящиков (17.12.2026): в домене поровну «как пишет клиент» и по шаблону, до плана дня (07:30).
Schedule::command('emails:letter-style assign')
    ->dailyAt('05:20')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Адресаты на Mail.ru — только с чистых доменов ящиков (23.11.2026): ежедневно до плана дня (07:30) и мониторинга
// (08:40) — пауза для сгоревших доменов продлевается, новые поставщики на Mail.ru подхватываются.
Schedule::command('emails:mailru-guard')
    ->dailyAt('06:50')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Автомат «домен ящиков → почтовая служба получателя» (17.12.2026): оценка до плана дня; контрольные письма — по понедельникам
// до неё. EMAILS_ROUTE_GUARD=watch — только показывает (работает ручной список выше), on — управляет сам.
Schedule::command('emails:route-probe')
    ->weeklyOn(1, '06:15')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->runInBackground();
Schedule::command('emails:route-guard')
    ->dailyAt('06:52')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Выпуск отсрочек по капасити прогрева (Phase 3b): остатки батчей, не влезшие в
// дневные лимиты (sender_capacity), и адресаты, снятые при бане ящика
// (ban_containment), — перегенерация другими ящиками, когда лимиты освободились.
// Каждые 30 мин. Флаг EMAILS_WARMUP_ENABLED (команда сама проверяет).
Schedule::command('emails:process-capacity-deferred')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// Гвард спам-реджекта: отключение/возврат отправителей по ДОЛЕ спам-реджекта за окно
// (корректная атрибуция по ящику, на чей IMAP пришёл NDR). Каждые 2 часа.
// Флаг EMAILS_SPAM_GUARD_ENABLED (команда сама проверяет).
Schedule::command('emails:spam-reject-guard')
    ->everyTwoHours()
    ->withoutOverlapping();

// Личные ящики клиентов (05.12.2026): выдать отсутствующие, заменить отключённые гвардами; резерв ящиков без истории.
Schedule::command('senders:personal-check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('emails:replenish-reserve')->hourly()->withoutOverlapping();

// Курсы ЦБ РФ для пересчёта цен поставщиков в рубли (PDF-отчёт; до сбоя — n8n). ЦБ публикует курс на завтра днём.
Schedule::command('currency:update-rates')->dailyAt('08:05')->timezone('Europe/Moscow')->withoutOverlapping();
Schedule::command('currency:update-rates')->dailyAt('16:05')->timezone('Europe/Moscow')->withoutOverlapping();

// Карма поставщиков по ответам и жизненный цикл заявок (26.11.2026, замена n8n «Status Manager»).
Schedule::command('suppliers:collect-signals')
    ->everyTwoHours()
    ->withoutOverlapping();
Schedule::command('requests:update-statuses')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// Приём почты: диспетчер опроса IMAP активных ящиков (замена n8n «Receive and
// Route Emails v3»). Ответы приходят в любое время — без рабочего окна. Защита
// от наложения: withoutOverlapping + Cache::lock на ящик внутри job.
Schedule::command('emails:receive-dispatch')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// AI-анализ ответов поставщиков (замена n8n «Process Email Conversations», раз в
// 10 мин — с 20.10.2026, чтобы ответ поставщику уходил за ~15 мин). По умолчанию молчит, пока флаг EMAILS_ANALYZE_ENABLED=false —
// включать ТОЛЬКО после отключения n8n-воркфлоу (multi/questions не идемпотентны).
Schedule::command('emails:analyze-replies')
    ->everyTenMinutes()
    ->withoutOverlapping();

// Триаж вопросов поставщиков (замена n8n «Process Supplier Questions»). Гоним
// каждую минуту — ответы генерим оперативно, без искусственной задержки (в n8n
// был крон раз в 120 мин). Безопасно при частом запуске: ProcessSupplierQuestionJob
// клеймит вопрос (Cache::lock + повторная проверка status='pending'), повторный
// диспатч того же вопроса отваливается. По умолчанию молчит, пока флаг
// EMAILS_QUESTIONS_ENABLED=false — включать ТОЛЬКО после отключения n8n-воркфлоу
// (author_questions/question_consolidation/outgoing_replies не идемпотентны).
Schedule::command('emails:process-questions')
    ->everyMinute()
    ->withoutOverlapping();

// Отправка готовых ответов поставщикам (замена n8n «Send Outgoing Replies»).
// Каждую минуту в рабочем окне Пн–Пт 08:00–21:00 по Europe/Riga (как массовая
// рассылка) — чтобы сгенерённый триажем ответ уходил оперативно, а не ждал тика.
// Диспетчер клеймит ответ (status='sending'), повторный тик его не подхватит. По
// умолчанию молчит, пока флаг EMAILS_REPLIES_ENABLED=false — включать ТОЛЬКО после
// отключения n8n-воркфлоу (иначе двойная отправка).
Schedule::command('emails:dispatch-replies')
    ->everyMinute()
    ->timezone('Europe/Riga')
    ->weekdays()
    ->between('8:00', '21:00')
    ->withoutOverlapping();
// Ежедневная проверка отправленных ответов (08.12.2026): после окна отправки (22:00 МСК) — правила + оценка ИИ.
Schedule::command('emails:audit-replies')
    ->dailyAt('22:20')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Идентификация неопознанных писем (второй проход, замена n8n «Process Unidentified
// Emails v4»). Письма с потерянным токеном, не привязанные на приёме. В n8n был крон
// раз в 120 мин; гоним каждые 30 мин, чтобы быстрее разгребать бэклог pending. По
// умолчанию молчит, пока флаг EMAILS_IDENTIFY_ENABLED=false — включать ТОЛЬКО после
// отключения n8n-воркфлоу (миграция письма создаёт боевые строки — иначе дубли).
Schedule::command('emails:identify-unidentified')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// Генерация рассылок (замена n8n «Create Email Queue v4 (AI)», каждые 5 мин).
// Собирает заявки draft/new/active, бьёт позиции на батчи, AI-генерит тело и токен
// по стилю отправителя (анти-фингерпринтинг), рендерит уникальный HTML на каждого
// поставщика и пишет письма в email_queue(pending) (их потребляет emails:dispatch-
// pending). По умолчанию молчит, пока флаг EMAILS_GENERATE_ENABLED=false — включать
// ТОЛЬКО после отключения n8n-воркфлоу (INSERT'ы email_batches/email_queue не
// идемпотентны — иначе двойная рассылка). Очередь `generate` (нужен воркер на проде).
Schedule::command('emails:generate-queue')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Фаза 2 (планировщик, за флагом EMAILS_PLANNER_ENABLED — команды сами молчат, пока
// off). Билдер backlog интентов + ленивый рендер под ёмкость получателей. Включать
// ВМЕСТЕ с выключением EMAILS_GENERATE_ENABLED (иначе оба обрабатывают заявки).
Schedule::command('emails:build-intents')
    ->everyTenMinutes()
    ->runInBackground()
    ->withoutOverlapping();
Schedule::command('emails:plan-render')
    ->everyFiveMinutes()
    ->timezone('Europe/Riga')
    ->weekdays()
    ->between('8:00', '20:00')
    ->runInBackground()
    ->withoutOverlapping();

// v2 ДНЕВНОЙ планировщик (за флагом EMAILS_DAYPLAN_ENABLED — команда сама молчит,
// пока off). Раз в сутки утром до открытия окна рассылки (8:00 Riga = 9:00 МСК)
// строит план дня (позиции→пулы→Яндекс-бюджет→аффинность→назначатель) и рендерит
// его в email_queue. Тяжёлый прогон (минуты) — строго runInBackground. При
// включении перевести plan-render в режим top-up новых поставщиков.
// Пересборка писем с запасным текстом после сбоя ИИ (21.10.2026: кончился бюджет OpenAI — весь утренний план
// с одним текстом). Пока ИИ недоступен — команда сама откладывает; трогает только pending-письма.
Schedule::command('emails:rebody')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('emails:plan-day')
    ->dailyAt('07:30')
    ->timezone('Europe/Moscow')
    ->weekdays()
    ->runInBackground()
    ->withoutOverlapping();
// Шаг 0 по заявке клиента (07.12.2026): позицию нашли в мониторинге — пишем поставщикам с её сайтов (до утреннего плана
// и далее каждые 30 мин по новым заявкам). Флаг EMAILS_SITE_RFQ_ENABLED.
Schedule::command('emails:site-rfq')
    ->everyThirtyMinutes()
    ->weekdays()
    ->between('7:00', '19:30')
    ->timezone('Europe/Moscow')
    ->runInBackground()
    ->withoutOverlapping();
// «Дожим» позиций с исчерпанным пулом (07.12.2026): Яндекс → проверка новых сайтов за ночь → утренний план досылает.
// Флаг EMAILS_POOL_BOOST_ENABLED.
Schedule::command('emails:pool-boost')
    ->dailyAt('16:00')
    ->timezone('Europe/Moscow')
    ->weekdays()
    ->runInBackground()
    ->withoutOverlapping();
// Дневной прогон для заявок, пришедших после утреннего плана (ни одного письма ещё нет) — 04.12.2026.
Schedule::command('emails:plan-day --fresh-only')
    ->dailyAt('13:00')
    ->timezone('Europe/Moscow')
    ->weekdays()
    ->runInBackground()
    ->withoutOverlapping();

// Авто-закрытие зависших вопросов к автору: спустя N дней (по умолч. 4) без ответа
// автора шлём поставщику «информации нет» и закрываем вопрос. Дозированно (--limit).
// Молчит, пока EMAILS_AUTOCLOSE_ENABLED=false.
Schedule::command('emails:auto-close-questions')
    ->dailyAt('09:00')
    ->timezone('Europe/Riga')
    ->weekdays()
    ->withoutOverlapping();

// Мониторинг цен (docs/monitoring-f0-spec.md): переобход листингов, у которых подошёл
// срок. Флаг MONITORING_ENABLED (команда сама проверяет). Очередь `monitor`.
Schedule::command('monitoring:dispatch-checks')
    ->everyFiveMinutes()
    ->withoutOverlapping();
// Поиск листингов (Ф1): товары программ в состоянии new / повтор по next_search_at.
Schedule::command('monitoring:dispatch-discovery')
    ->everyTenMinutes()
    ->withoutOverlapping();
// Еженедельный обзор таксономии (09.12.2026): кандидаты и сигналы за 30 дней → предложения; разбирает владелец.
Schedule::command('taxonomy:review')
    ->weeklyOn(1, '06:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();
// Отметки заказчиков (08.12.2026): итоги строгих перепроверок отмеченных страниц.
Schedule::command('monitoring:feedback resolve')
    ->everyTenMinutes()
    ->withoutOverlapping();
// Итоги поиска (found/not_found), свежесть позиций, покрытие программ.
Schedule::command('monitoring:refresh-coverage')
    ->everyFifteenMinutes()
    ->withoutOverlapping();
// Ф2: поиск по сайтам продавцов без Яндекса — индекс sitemap (раз в неделю, сайты с ценами),
// обход карточек (заголовки/артикулы, квота fetch_index, очередь monitor-index), ежедневное
// сопоставление проиндексированных страниц с товарами всех активных программ.
Schedule::command('monitoring:sitemap index --all')
    ->dailyAt('01:30')
    ->withoutOverlapping();
Schedule::command('monitoring:index-pages')
    ->everyFifteenMinutes()
    ->withoutOverlapping();
Schedule::command('monitoring:sitemap match --all --create')
    ->dailyAt('05:00')
    ->withoutOverlapping();
// Профиль сайта (24.11.2026): рецепты карточек частых сайтов без стандартной разметки (до 10 новых в сутки)
// и еженедельная перепроверка рабочих — сайт сменил вёрстку → рецепт снимается и выводится заново.
Schedule::command('monitoring:site-recipe auto')
    ->dailyAt('03:40')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();
// Обход каталога лидеров без полного sitemap (25.11.2026): воскресенье ночью, адреса карточек → индекс.
Schedule::command('monitoring:catalog-crawl --auto')
    ->weeklyOn(0, '01:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();
// НДС по корзине (24.11.2026): сайты без признака НДС на страницах — разовая проба корзины браузером, до 10 в сутки.
Schedule::command('monitoring:vat-cart-probe')
    ->dailyAt('04:10')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping();
// Ф3 «Гибрид»: выборка и отправка проверочных КП — будни ПОСЛЕ plan-day (07:30 МСК), чтобы
// заявки клиентов заняли ящики и капы получателей первыми; сбор ответов/сверок — каждые 30 мин.
Schedule::command('monitoring:hybrid daily')
    ->weekdays()->dailyAt('08:40')->timezone('Europe/Moscow')
    ->withoutOverlapping();
Schedule::command('monitoring:hybrid sync')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// Тарификация мониторинга (docs/monitoring-design.md §11a): начисление за сутки в конце дня (МСК),
// списание накопленного — раз в 7 дней и в конце периода подписки (команда сама решает, пора ли).
Schedule::command('monitoring:billing accrue')
    ->dailyAt('23:50')->timezone('Europe/Moscow')
    ->withoutOverlapping();
Schedule::command('monitoring:billing charge')
    ->dailyAt('00:20')->timezone('Europe/Moscow')
    ->withoutOverlapping();

// Публичный API: оркестратор Discovery поставщиков — каждые 10 минут (§7).
Schedule::job(new \App\Jobs\Api\DiscoveryOrchestratorJob())->everyTenMinutes()->withoutOverlapping();

// Публичный API: перепроверка awaiting_suppliers — каждый час (§6.3).
Schedule::job(new \App\Jobs\Api\RecheckAwaitingSuppliersJob())->hourly()->withoutOverlapping();

// Публичный API: reconcile промоушена (heartbeat cross-DB) — каждые 5 минут (§6.5).
Schedule::job(new \App\Jobs\Api\ReconcilePromotionJob())->everyFiveMinutes()->withoutOverlapping();

// Публичный API: физическое удаление revoked ключей (>30 дней) — раз в сутки (§9.5).
Schedule::job(new \App\Jobs\Api\CleanupRevokedApiKeysJob())->daily();

// Служебные проверки прода (диск, ошибки почты, зависшие очереди, релеи) → Telegram-бот IQOT.
// Введено после инцидента 15.10.2026 (диск 100% ~2,5 ч). Без OPS_ALERT_TELEGRAM_CHAT_ID — только лог.
Schedule::command('ops:health-check')
    ->everyFiveMinutes()
    ->withoutOverlapping();
