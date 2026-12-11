<?php

namespace App\Jobs;

use App\Services\Api\OpenAIClassifierClient;
use App\Services\Questions\QuestionAutoAnswerClassifier;
use App\Services\Questions\QuestionConsolidator;
use App\Services\Questions\QuestionContextLoader;
use App\Services\Questions\ReplyEmailBuilder;
use App\Services\Questions\SupplierQuestionPersister;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Триаж одного вопроса поставщика — порт цикла n8n «Process Supplier Questions»
 * (Get Pending Questions → Get*Context → AI Agent → Parse → ветки Auto/Author).
 *
 * Поток:
 *  1. claim (Cache::lock + повторная проверка status='pending');
 *  2. сбор контекста (QuestionContextLoader);
 *  3. AI #1 (QuestionAutoAnswerClassifier) — можно ли ответить автоматически;
 *  4а. ДА → ReplyEmailBuilder → SupplierQuestionPersister::persistAuto;
 *  4б. НЕТ → QuestionConsolidator (AI #2, дедуп по позиции). Если группа уже имеет
 *      ответ автора → апгрейд до авто-ответа (persistAuto). Иначе → persistAuthor.
 *
 * Идемпотентность: вставки outgoing_replies/author_questions/question_consolidation
 * НЕ идемпотентны на уровне БД, поэтому двойную обработку отсекаем Cache::lock +
 * повторной проверкой status='pending'; вставки дедуплицируются в персистере.
 */
class ProcessSupplierQuestionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;

    // Потолок неудачных прогонов вопроса (исключения), дальше — status=skipped.
    private const MAX_ATTEMPTS = 5;

    public int $tries = 1;

    public function __construct(private readonly int $questionId)
    {
        $this->onQueue('questions');
    }

    public function handle(): void
    {
        $lock = Cache::lock("questions:q:{$this->questionId}", 110);
        if (!$lock->get()) {
            return;
        }

        try {
            $cfg = config('services.email_questions');
            $loader = new QuestionContextLoader((int) ($cfg['history_limit'] ?? 15));

            $question = $loader->loadQuestion($this->questionId);
            if ($question === null) {
                return; // уже обработан (status != pending) или не найден — claim не прошёл
            }

            $batchId = (int) ($question->batch_id ?: $question->conversation_batch_id);
            $batch = $loader->loadBatch($batchId);
            $sender = $batch !== null ? $loader->loadSender((int) $batch->sender_id) : null;
            // Повтор того же вопроса после нашего автоответа (CRM поставщика переспрашивает на каждое письмо —
            // ДелоЛифт 19.10.2026: 6 автоответов за 2,5 часа) — не отвечаем автоматически, вопрос автору заявки.
            if (self::isRepeatAfterAutoAnswer($question)) {
                // Повторная просьба реквизитов (07.12.2026, решение владельца): реквизиты ещё раз, но не чаще раза в
                // сутки тому же поставщику с того же ящика — иначе тихо закрываем. Автору такие уходили впустую,
                // через 4 дня поставщик получал «запрошенной информации у нас нет».
                // То же для типовых ответов мониторинга и «решение по счёту?»: по мониторингу каждая позиция — своё
                // письмо, поставщик переспрашивает «сколько метров / какой город» по каждой.
                $typical = self::requisitesAnswer($question, $sender)
                    ?? (self::isMonitoringBatch($batchId) ? self::monitoringAnswer($question, $sender) : null)
                    ?? self::phoneAnswer($question, $sender)
                    ?? self::followUpAnswer($question);
                if ($typical !== null) {
                    if (self::sameAnswerSent($question, $batch, $typical) || self::recentlyRepliedTo($question, $batch, 24)) {
                        self::closeSilently($question);
                        Log::info('ProcessSupplierQuestionJob: повтор типового вопроса за сутки — закрыт без ответа', ['question_id' => $this->questionId]);
                    } else {
                        $this->autoAnswer($loader, $batch, $sender, $question, self::forced($typical, $question));
                    }

                    return;
                }
                $this->forwardToAuthor($loader, $batchId, $question, ['related_item_id' => $question->request_item_id ?? null], []);
                Log::info('ProcessSupplierQuestionJob: повтор после автоответа — автору', ['question_id' => $this->questionId]);

                return;
            }
            // Типовые вопросы мониторинга и «решение по КП/счёту?» — правилом до ИИ: модель отвечала на них невпопад
            // («просим подготовить КП» на уже присланное КП; «нужен оригинал Otis» по запросу мониторинга).
            // Просьбу реквизитов (часто вместе с другими вопросами) по-прежнему отвечает ИИ, правило реквизитов — после.
            $typical = self::requisitesAnswer($question, $sender ?? (object) ['organization_name' => 'x']) !== null ? null
                : ((self::isMonitoringBatch($batchId) ? self::monitoringAnswer($question, $sender) : null)
                    ?? self::phoneAnswer($question, $sender) ?? self::followUpAnswer($question));
            if ($typical !== null) {
                // Тот же ответ по правилу уже ушёл этому поставщику с этого ящика (09.12.2026: ЛифтКомпани дважды
                // попросил фото, ЭТМ дважды спросил про аналог — дважды ушёл одинаковый текст) — повтор ничего не даёт.
                if (self::sameAnswerSent($question, $batch, $typical)) {
                    self::closeSilently($question);
                    Log::info('ProcessSupplierQuestionJob: тот же ответ по правилу уже отправлен — закрыт без ответа', ['question_id' => $this->questionId]);
                } else {
                    $this->autoAnswer($loader, $batch, $sender, $question, self::forced($typical, $question));
                }

                return;
            }
            // Реквизиты уже ушли этому поставщику с этого ящика за сутки (10.12.2026, ЭТМ: «карточку предприятия»
            // через 18 ч после «реквизиты для КП» — текст другой, проверка повтора по сходству не сработала, ИИ выслал
            // реквизиты ещё раз). Не повторяем: параметр позиции заявки клиента — автору, остальное закрываем тихо.
            if (self::requisitesAnswer($question, $sender) !== null && self::requisitesSentRecently($question, $batch, $sender, 24)) {
                if (!self::isMonitoringBatch($batchId) && self::asksItemParameter($question)) {
                    $this->forwardToAuthor($loader, $batchId, $question, ['related_item_id' => $question->request_item_id ?? null], []);
                } else {
                    self::closeSilently($question);
                }
                Log::info('ProcessSupplierQuestionJob: реквизиты уже отправлены за сутки — без повтора', ['question_id' => $this->questionId]);

                return;
            }
            // Реквизиты вместе с параметром позиции (09.12.2026, БК-Сибирь: «укажите длину болта и предоставьте
            // реквизиты» — ушли только реквизиты). Параметр знает только заказчик: реквизиты — автоответом, вопрос —
            // автору заявки. В заявках мониторинга такие вопросы закрывают правила выше.
            if (!self::isMonitoringBatch($batchId) && ($req = self::requisitesAnswer($question, $sender)) !== null && self::asksItemParameter($question)) {
                $this->autoAnswer($loader, $batch, $sender, $question, self::forced(
                    $req . "\n\nВопрос по характеристикам позиции передали заказчику — ответим отдельным письмом.", $question));
                $this->forwardToAuthor($loader, $batchId, $question, ['related_item_id' => $question->request_item_id ?? null], []);

                return;
            }
            $items = $loader->loadRequestItems($batchId);
            $authorAnswers = $loader->loadAuthorAnswers($batchId);

            $decision = (new QuestionAutoAnswerClassifier($this->makeClient($cfg), [
                'model' => (string) ($cfg['model'] ?? 'gpt-4o-mini'),
                'max_tokens' => (int) ($cfg['max_tokens'] ?? 1024),
            ]))->classify($question, $sender ?? (object) [], $items, $authorAnswers);

            // Детерминированный override: фото-запрос+артикул → ответ артикулом;
            // «не вижу таблицу/вышлите ещё раз» → повтор позиций. LLM на длинном
            // промпте эти случаи стабильно не ловит, поэтому решаем в коде.
            if (!$decision['can_auto_answer']) {
                $forced = self::requisitesAnswer($question, $sender) ?? $this->forcedAnswer($question, $items, $decision);
                if ($forced !== null) {
                    $decision['can_auto_answer'] = true;
                    $decision['answer_text'] = $forced;
                    $decision['used_history_index'] = null;
                    $decision['original_reply_id'] = null;
                    $decision['has_files_to_copy'] = false;
                }
            }

            if ($decision['can_auto_answer']) {
                $this->autoAnswer($loader, $batch, $sender, $question, $decision);

                return;
            }

            // Ветка автору: сперва дедуп через консолидацию (AI #2). Может апгрейдить
            // решение до авто-ответа, если в группе уже есть ответ автора.
            $consolidation = (new QuestionConsolidator($this->makeClient($cfg), [
                'model' => (string) ($cfg['model'] ?? 'gpt-4o-mini'),
                'max_tokens' => (int) ($cfg['max_tokens'] ?? 1024),
            ]))->consolidate($question, $decision['related_item_id']);

            if ($consolidation['can_auto_answer']) {
                $decision['answer_text'] = $consolidation['answer_text'];
                $decision['original_reply_id'] = null;
                $decision['has_files_to_copy'] = false;
                $this->autoAnswer($loader, $batch, $sender, $question, $decision);

                return;
            }

            $this->forwardToAuthor($loader, $batchId, $question, $decision, $consolidation);
        } catch (\Throwable $e) {
            // Потолок попыток: упавший вопрос остаётся pending, а команда берёт 10 самых
            // старых каждую минуту — «ядовитые» вопросы бесконечно жгли AI и при 10+
            // штуках блокировали всю очередь. После MAX_ATTEMPTS → skipped (виден в админке).
            $key = "questions:attempts:{$this->questionId}";
            Cache::add($key, 0, now()->addDays(2));
            $attempts = (int) Cache::increment($key);
            if ($attempts >= self::MAX_ATTEMPTS) {
                DB::connection('reports')->table('supplier_questions')
                    ->where('id', $this->questionId)
                    ->where('status', 'pending')
                    ->update(['status' => 'skipped']);
            }
            Log::error('ProcessSupplierQuestionJob: failed', [
                'question_id' => $this->questionId,
                'attempt' => $attempts,
                'skipped' => $attempts >= self::MAX_ATTEMPTS,
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ветка авто-ответа: сборка письма и запись в outgoing_replies (pending).
     *
     * @param array<string,mixed> $decision
     */
    private function autoAnswer(
        QuestionContextLoader $loader,
        ?object $batch,
        ?object $sender,
        object $question,
        array $decision
    ): void {
        $originalMessage = $loader->loadOriginalMessage((int) $question->conversation_id);
        $templateId = $sender !== null
            ? (int) ($sender->preferred_template_id ?: $sender->template_id ?: 0)
            : 0;
        $template = $loader->loadTemplate($templateId > 0 ? $templateId : null);

        $context = [
            'question_id' => (int) $question->question_id,
            'conversation_id' => (int) $question->conversation_id,
            'sender_id' => $batch !== null ? (int) $batch->sender_id : 0,
            'supplier_id' => (int) $question->supplier_id,
            'sender_email' => $sender->email ?? null,
            'sender_full_name' => $sender->sender_full_name ?? null,
            'sender_phone' => $sender->phone ?? null,
            'sender_position' => null,
            'sender_greeting' => $sender->email_greeting ?? 'Здравствуйте',
            'organization_name' => $sender->organization_name ?? null,
            'tracking_token' => $batch->tracking_token ?? null,
            'answer_text' => $decision['answer_text'] ?? '',
            'original_reply_id' => $decision['original_reply_id'] ?? null,
            'has_files_to_copy' => $decision['has_files_to_copy'] ?? false,
        ];

        $reply = (new ReplyEmailBuilder())->build($context, $originalMessage, $template);
        (new SupplierQuestionPersister())->persistAuto($reply);

        Log::info('ProcessSupplierQuestionJob: auto-answered', [
            'question_id' => $this->questionId,
            'has_files' => $context['has_files_to_copy'],
        ]);
    }

    /**
     * Ветка направления автору: автор заявки + author_questions + смена статусов.
     *
     * @param array<string,mixed> $decision
     * @param array<string,mixed> $consolidation
     */
    /**
     * Тот же поставщик за последние REPEAT_DAYS уже получил автоответ на похожий вопрос (≥ 75% совпадения
     * нормализованного текста) от ТОГО ЖЕ ящика (любая беседа: CRM поставщика переспрашивает на каждое письмо
     * ящика). Разные ящики — разные наши организации: просьба реквизитов у каждого — не повтор (20.10.2026).
     */
    public static function isRepeatAfterAutoAnswer(object $question, int $days = 7): bool
    {
        $norm = fn ($t) => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $t)));
        $text = $norm($question->question_text ?? '');
        if ($text === '') {
            return false;
        }
        $db = DB::connection('reports');
        $senderId = (int) $db->table('email_batches')->where('id', (int) ($question->batch_id ?: $question->conversation_batch_id ?? 0))->value('sender_id');
        $prev = $db->table('supplier_questions as q')
            ->leftJoin('email_batches as b', 'b.id', '=', 'q.batch_id')
            ->where('q.supplier_id', $question->supplier_id)->where('q.id', '!=', $question->question_id)
            ->where('q.status', 'auto_answered')->where('q.created_at', '>=', now()->subDays($days))
            ->when($senderId > 0, fn ($w) => $w->where('b.sender_id', $senderId))
            ->pluck('q.question_text');
        foreach ($prev as $p) {
            $p = $norm($p);
            similar_text($text, $p, $pct);
            if ($p !== '' && ($p === $text || $pct >= 75)) {
                return true;
            }
        }

        return false;
    }

    private function forwardToAuthor(
        QuestionContextLoader $loader,
        int $batchId,
        object $question,
        array $decision,
        array $consolidation
    ): void {
        $authorUserId = $loader->loadAuthorUserId($batchId);

        (new SupplierQuestionPersister())->persistAuthor([
            'question_id' => (int) $question->question_id,
            'conversation_id' => (int) $question->conversation_id,
            'batch_id' => $batchId,
            'related_item_id' => $decision['related_item_id'] ?? null,
            'consolidation_id' => $consolidation['consolidation_id'] ?? null,
            'author_user_id' => $authorUserId,
        ]);

        Log::info('ProcessSupplierQuestionJob: forwarded to author', [
            'question_id' => $this->questionId,
            'consolidation_id' => $consolidation['consolidation_id'] ?? null,
            'is_similar' => $consolidation['is_similar'] ?? false,
        ]);
    }

    /**
     * Детерминированный авто-ответ для случаев, которые LLM-классификатор стабильно
     * не ловит на длинном промпте: запрос фото при наличии артикула позиции, и
     * просьба повторить заявку («не вижу таблицу / вышлите ещё раз»).
     *
     * @param array<int,object> $items
     * @param array<string,mixed> $decision
     */
    /**
     * Просьба реквизитов / карточки предприятия / ИНН (решение владельца 20.10.2026): отвечаем реквизитами
     * организации ящика текстом в теле письма (файла с печатью у нас нет). ИИ такие вопросы часто отдавал автору
     * («карточка с печатью», «вместе с заявкой») — ДелоЛифт, ЧипДип, asutpro ждали ответа. null — не про реквизиты
     * или у организации нет даже названия/ИНН.
     */
    public static function requisitesAnswer(object $question, ?object $sender): ?string
    {
        $text = mb_strtolower((string) ($question->question_text ?? ''));
        // «Карточку с печатью вашей организации» (07.12.2026) — между «карточку» и «организации» есть слова.
        if (!preg_match('/реквизит|карт(очк)?\w*\s+(предприят|компани|организац|контрагент|фирм)|карточк\w*.{0,40}(предприят|компани|организац|печат)|\bинн\b/u', $text)) {
            return null;
        }
        if ($sender === null || (trim((string) ($sender->organization_name ?? '')) === '' && trim((string) ($sender->organization_inn ?? '')) === '')) {
            return null;
        }
        // Данные из выгрузок: «ООО АДЕПТ ПЛЮС"» (кавычка без пары), «197342, 197342, Г.…» (индекс дважды).
        $name = \App\Support\Senders\OrgText::name($sender->organization_name ?? null);
        $address = \App\Support\Senders\OrgText::address($sender->organization_legal_address ?? null);
        $lines = [];
        foreach ([
            'Наименование' => $name,
            'ИНН' => $sender->organization_inn ?? null,
            'КПП' => $sender->organization_kpp ?? null,
            'Юридический адрес' => $address,
            'Телефон' => ($sender->phone ?? null) ?: ($sender->organization_phone ?? null),
            'Email' => $sender->email ?? null,
            'Контактное лицо' => $sender->sender_full_name ?? null,
        ] as $label => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $lines[] = "{$label}: {$value}";
            }
        }

        return "Направляем реквизиты нашей организации:\n" . implode("\n", $lines)
            . "\n\nПришлите, пожалуйста, коммерческое предложение по позициям из запроса.";
    }

    /** Решение «ответить этим текстом» в форме решения классификатора. */
    private static function forced(string $text, object $question): array
    {
        return ['can_auto_answer' => true, 'answer_text' => $text, 'related_item_id' => $question->request_item_id ?? null,
            'used_history_index' => null, 'original_reply_id' => null, 'has_files_to_copy' => false];
    }

    /** Батч — техническая заявка мониторинга (requests.source='monitoring'): автора-человека у неё нет. */
    public static function isMonitoringBatch(int $batchId): bool
    {
        $db = DB::connection('reports');
        $first = json_decode((string) $db->table('email_batches')->where('id', $batchId)->value('request_items'), true)[0] ?? null;
        if (!$first) {
            return false;
        }

        return $db->table('request_items as ri')->join('requests as r', 'r.id', '=', 'ri.request_id')
            ->where('ri.id', (int) $first)->value('r.source') === 'monitoring';
    }

    /**
     * Типовые вопросы по запросам мониторинга (07.12.2026, решение владельца). Мониторингу нужна цена за единицу
     * каталога, а не конкретная закупка: длина/метраж/бухта — цена за метр; город — город организации ящика; оригинал
     * или аналог — цены на оба. Остальное — автору (в админке «Вопросы»), через 4 дня — auto-close.
     */
    public static function monitoringAnswer(object $question, ?object $sender, ?object $item = null): ?string
    {
        $text = mb_strtolower((string) ($question->question_text ?? ''));
        // Ответы владельца 08.12.2026 по типовым вопросам мониторинга — дальше правилом (позиция — только название и артикул).
        $about = function () use ($question, &$item): string {
            $item ??= self::monitoringItem($question);

            return self::itemLine($item);
        };
        // Ссылка на этот товар на другом сайте — к ответам «фото / ТЗ / код / доп. данные» (без БД — в тестах — без неё).
        $link = function () use ($question, &$item): string {
            try {
                $url = self::otherSiteLink($question, $item ??= self::monitoringItem($question));
            } catch (\Throwable) {
                $url = null;
            }

            return $url !== null ? " Для ориентира — этот товар на другом сайте: {$url}" : '';
        };
        if (preg_match('/скрин|доказательств|подтвержд\w*\s+(наличи\w*\s+)?цен|где\s+(вы\s+)?(видел|увидел|нашл|взял)\w*\s+.{0,20}цен|откуда\s+(у\s+вас\s+)?(эта\s+)?цен/u', $text)) {
            return 'Пришлите, пожалуйста, актуальную цену на эту позицию — будем ориентироваться на неё.';
        }
        if (preg_match('/расхожд|не\s+совпада|не\s+соответству|по\s+данным\s+производител|ошибк\w*\s+в\s+(описани|названи|наименовани)|неточност|опечатк/u', $text)) {
            $art = self::itemArticle($item ??= self::monitoringItem($question));

            return 'Да, в нашем описании возможна неточность — ориентируйтесь на ' . ($art !== null ? "артикул производителя {$art}" : 'данные производителя')
                . '. Пришлите, пожалуйста, КП на этот товар.';
        }
        if (preg_match('/фото|фотограф|снимок|шильд|черт[её]ж|схем[ау]|изображени|общ\w*\s+вид|внешн\w*\s+вид|(?<![а-яё])тз(?![а-яё])|техническ\w*\s+задани|опросн\w*\s+лист/u', $text)) {
            return 'Фото, ТЗ и чертежей нет — есть только название и артикул. ' . $about() . ' Подберите, пожалуйста, по артикулу производителя.' . $link();
        }
        // Маркировка «Честный знак», ЭДО — не доверенность и не способ получения (их отвечает ИИ: «самовывоз»).
        if (preg_match('/маркировк|честн\w*\s+знак|(?<![а-яё])чз(?![а-яё])|вывод\w*\s+из\s+оборот|(?<![а-яё])эдо(?![а-яё])|диадок|сбис/u', $text)) {
            return 'Сейчас нужно только КП для согласования закупки; маркировку и оформление документов решим при заказе.';
        }
        if (preg_match('/код\w*\s+товара|ваш\w*\s+код|код\w*\s+(по\s+)?(наш|ваш)\w*\s+(каталог|сайт|номенклатур)|наш\w*\s+код/u', $text)) {
            return 'Кода по вашему каталогу у нас нет. ' . $about() . ' Подберите, пожалуйста, по артикулу производителя.' . $link();
        }
        // «Для подбора аналога нужны характеристики», «по каким параметрам подбирать аналог?» (ЭТМ 09.12.2026: ушло
        // «интересуют оба варианта» — мимо вопроса). Характеристик у нас нет — подбор по артикулу.
        if (preg_match('/аналог|замен/u', $text) && preg_match('/характеристик|параметр|по\s+каким|для\s+подбора|габарит|размер/u', $text)) {
            return 'Характеристик сверх названия и артикула у нас нет. ' . $about()
                . ' Подберите, пожалуйста, аналог по артикулу производителя; если подобрать нельзя — так и напишите.' . $link();
        }
        if (preg_match('/дополнительн\w*\s+(данн|информац|сведени)|(более\s+)?(подробн|полн)\w*\s+(данн|информац|описани|наименовани)|подробнее\s+(о|про|по)\s+позици/u', $text)) {
            return 'Других данных по позиции нет. ' . $about() . ' Если нужно что-то конкретное — напишите, что именно.' . $link();
        }
        if (preg_match('/оригинал|аналог|замен/u', $text)) {
            // «Оригинал не поставляется / снят с производства» — нужен только аналог.
            if (preg_match('/не\s+(поставля|производ|выпуска|возим|прода)\w*|снят\w*\s+с\s+производств|нет\s+в\s+(наличи|продаж)|недоступ/u', $text)) {
                return 'Тогда интересует аналог: пришлите, пожалуйста, цену аналога с указанием производителя. ' . $about();
            }

            return 'Интересуют оба варианта: укажите, пожалуйста, цены и на оригинал, и на аналог (с производителем аналога).';
        }
        // «Дата планируемой оплаты (подтверждение заказа), нужно ли резервирование?» (10.12.2026: ИИ выдумал «оплата
        // после получения и проверки товара»). Заказа по мониторингу нет — решение не принято, резерв не нужен.
        if (preg_match('/оплат\w*.{0,40}сч[её]т|дат\w*\s+(планируем\w*\s+)?оплат|когда\s+(планируете\s+|будете\s+)?оплат|резервир|подтвержд\w*\s+заказ/u', $text)) {
            return 'Спасибо, предложение получили. Решение по закупке пока не принято, дату оплаты назвать пока не можем, резервировать не нужно. '
                . 'Укажите, пожалуйста, в КП срок действия цены и наличие.';
        }
        // «Какие документы требуются?» (09.12.2026: ИИ ответил «для оформления заказа…» — звучит как обещание заказа).
        if (preg_match('/как\w*\s+(именно\s+)?(документ|бумаг)|документ\w*\s+(нужн|требу|потребу|необходим)|(нужн|требу)\w*\s+(ли\s+)?(закрывающ|сопроводит|отгрузочн)\w*\s+документ/u', $text)) {
            return 'Сейчас нужно только КП. При заказе — счёт и УПД (или ТОРГ-12 и счёт-фактура); сертификаты и паспорта, если есть, приложите к КП.';
        }
        // Условия поставщика («только Китай, партия от 5 шт. — устраивает?»). Не физлицо/чек — там ИИ отвечает «работаем как юрлицо».
        if (preg_match('/устраива|устроит|подойд[её]т\s+ли|подходит\s+ли|рассмотрите\s+ли|готовы\s+ли\s+(вы\s+)?(взять|купить|приобрест)|минимальн\w*\s+(парти|заказ)|кратност/u', $text)
            && !preg_match('/физ\w*\s*\.?\s*лиц|физлиц|чек/u', $text)) {
            return 'Готовы рассмотреть. Если ещё не прислали — пришлите, пожалуйста, КП с ценой и условиями (производитель, минимальная партия, срок поставки).';
        }
        if (preg_match('/длин|метраж|метров|сколько\s+метр|бухт|отрез|намотк/u', $text)) {
            return 'Нужна цена за метр (или за единицу, в которой вы продаёте); точную длину и количество уточним при заказе. '
                . 'Если продаёте только бухтами или отрезками — укажите, пожалуйста, длину бухты/отрезка и цену.';
        }
        // «По какому адресу удобнее забирать?», «выберите способ получения» (10.12.2026: ИИ отвечал «адрес пришлём при
        // согласовании заказа»); количество в том же вопросе — цена за штуку (#1424: спросили город и количество).
        if (preg_match('/город|регион|куда\s+(доставк|отгруз|везти)|адрес\w*.{0,30}(забира|получ|доставк|отгруз)|где\s+(получ|забира)|способ\w*\s+(получени|доставк)|самовывоз\w*.{0,40}(или|доставк)/u', $text)) {
            $city = self::cityOf($sender->organization_legal_address ?? null);
            if ($city !== null) {
                return "Город: {$city}. Укажите, пожалуйста, цену со склада (самовывоз); доставку при необходимости согласуем при заказе."
                    . (preg_match('/кол-?во|количеств|сколько\s+(штук|нужно|надо|шт)/u', $text) ? ' Количество — нужна цена за 1 шт.; объём уточним при заказе.' : '');
            }
        }

        return null;
    }

    /** Позиция вопроса мониторинга: по request_item_id, иначе первая позиция письма (в письме мониторинга она одна). */
    public static function monitoringItem(object $question): ?object
    {
        $db = DB::connection('reports');
        $id = (int) ($question->request_item_id ?? 0);
        if ($id <= 0) {
            $batchId = (int) (($question->batch_id ?? null) ?: ($question->conversation_batch_id ?? 0));
            $id = (int) (json_decode((string) $db->table('email_batches')->where('id', $batchId)->value('request_items'), true)[0] ?? 0);
        }

        return $id > 0 ? $db->table('request_items')->where('id', $id)->first(['id', 'name', 'article', 'brand']) : null;
    }

    /**
     * Страница этого товара на ДРУГОМ сайте (решение владельца 08.12.2026: «вот такой товар» вместо фото/ТЗ/кода).
     * Из найденных мониторингом: активная, сайт не на паузе, не сайт спрашивающего поставщика, не домены заказчика
     * (reports.blocked_domains) и не стоп-лист пула; видимая позиции программы (ItemScope, скрытые пары). Первыми — с
     * артикулом на странице (oem_exact / structured_sku), затем с ценой и доверием сайта.
     */
    public static function otherSiteLink(object $question, ?object $item): ?string
    {
        if ($item === null) {
            return null;
        }
        $ask = DB::table('mp_asks')->where('request_item_id', (int) $item->id)
            ->orderByRaw('supplier_id = ? desc', [(int) ($question->supplier_id ?? 0)])->first(['product_id', 'program_id', 'site_id']);
        if ($ask === null) {
            return null;
        }
        $reports = DB::connection('reports');
        $supplier = $reports->table('suppliers')->where('id', (int) ($question->supplier_id ?? 0))->first(['email', 'website']);
        $host = fn (?string $u) => $u ? preg_replace('~^www\.~', '', mb_strtolower((string) (parse_url(str_contains($u, '//') ? $u : 'http://' . $u, PHP_URL_HOST) ?: ''))) : '';
        $own = array_filter([$host($supplier->website ?? null),
            str_contains((string) ($supplier->email ?? ''), '@') ? mb_strtolower(substr(strrchr((string) $supplier->email, '@'), 1)) : '']);
        $stop = array_merge(array_map('mb_strtolower', (array) config('monitoring.hybrid.pool_exclude', [])),
            $reports->table('blocked_domains')->pluck('domain')->map(fn ($d) => mb_strtolower((string) $d))->all());
        $pi = DB::table('program_items')->where('program_id', (int) $ask->program_id)->where('product_id', (int) $ask->product_id)->first();
        $productCodes = \App\Support\Monitoring\ItemScope::productCodes([(int) $ask->product_id])[(int) $ask->product_id] ?? [];

        $rows = DB::table('mp_listings as l')->join('mp_sites as s', 's.id', '=', 'l.site_id')
            ->where('l.product_id', (int) $ask->product_id)->where('l.bench', false)->where('l.status', 'active')
            ->where(fn ($w) => $w->whereNull('s.blocked_until')->orWhere('s.blocked_until', '<', now()))
            ->when($ask->site_id, fn ($w) => $w->where('l.site_id', '!=', (int) $ask->site_id))
            ->where(fn ($w) => $w->whereNull('s.supplier_id')->orWhere('s.supplier_id', '!=', (int) ($question->supplier_id ?? 0)))
            ->orderByRaw("l.match_method in ('oem_exact','structured_sku') desc")->orderByRaw('l.price is not null desc')
            ->orderByDesc('s.trust_level')->orderByDesc('l.checked_at')
            ->limit(30)->get(['l.id', 'l.url', 'l.matched_codes', 'l.match_method', 'l.match_evidence', 's.domain']);
        $hidden = $pi ? \App\Support\Monitoring\ItemScope::hiddenPairs($rows->pluck('id')->all()) : [];
        foreach ($rows as $l) {
            $d = preg_replace('~^www\.~', '', mb_strtolower((string) $l->domain));
            $blocked = fn (string $x) => $x !== '' && ($d === $x || str_ends_with($d, '.' . $x));
            if (array_filter($own, $blocked) || array_filter($stop, $blocked)) {
                continue;
            }
            if ($pi && (isset($hidden[$l->id . ':' . $pi->id]) || !\App\Support\Monitoring\ItemScope::allows(
                \App\Support\Monitoring\ItemScope::itemCodes($pi), $productCodes,
                \App\Support\Monitoring\ItemScope::listingCodes($l->matched_codes, $l->match_method, $l->match_evidence)))) {
                continue;
            }

            return (string) $l->url;
        }

        return null;
    }

    private static function itemArticle(?object $item): ?string
    {
        $art = trim((string) ($item->article ?? ''), " +\t");

        return ($art !== '' && mb_strtolower($art) !== 'не указан') ? $art : null;
    }

    /** «Позиция: «Реле миниатюрное 24VDC», артикул 2961105 (Phoenix).» — без цены сайта из названия проверочного запроса. */
    public static function itemLine(?object $item): string
    {
        if ($item === null) {
            return 'Позиция — как в нашем запросе.';
        }
        $name = trim((string) preg_replace('/\s+—\s+на\s+вашем\s+сайте.*$/u', '', (string) ($item->name ?? '')));
        $art = self::itemArticle($item);
        $brand = trim((string) ($item->brand ?? ''));

        return 'Позиция: «' . $name . '»' . ($art !== null ? ", артикул {$art}" : '') . ($brand !== '' ? " ({$brand})" : '') . '.';
    }

    /** Город из адреса организации: «г. Казань», «Г.САНКТ-ПЕТЕРБУРГ», «Санкт-Петербург, улица …». */
    public static function cityOf(?string $address): ?string
    {
        $a = trim((string) preg_replace('/федеральн\w*\s+территори\w*\s+/iu', 'г. ', (string) $address));
        if ($a === '') {
            return null;
        }
        $title = fn (string $s) => mb_convert_case(mb_strtolower(trim($s, " .,\t")), MB_CASE_TITLE);
        if (preg_match('/(?:^|[\s,])(?:город\s+|гор\.\s*|г\.\s*|г\s+)([а-яё][а-яё\-]+(?:\s+[а-яё][а-яё\-]+)?)\s*(?:,|$)/iu', $a, $m)) {
            return $title($m[1]);
        }
        if (preg_match('/москв|санкт-петербург/ui', $a, $m)) {
            return mb_stripos($m[0], 'москв') !== false ? 'Москва' : 'Санкт-Петербург';
        }
        foreach (array_map('trim', explode(',', $a)) as $part) {
            if ($part !== '' && !preg_match('/\d|област|край|район|респ|округ|ул\.|улица/ui', $part)) {
                return $title($part);
            }
        }

        return null;
    }

    /** «Приняли ли решение по нашему счёту/КП?», «пришёл ли файл?» (07.12.2026) — вежливый ответ вместо «информации нет». */
    public static function followUpAnswer(object $question): ?string
    {
        $text = mb_strtolower((string) ($question->question_text ?? ''));
        // «Ознакомились ли с КП? Нужно ли подготовить счёт?» (Liftway, 07.12.2026): ИИ ответил «просим подготовить КП» на
        // уже присланное КП — эти вопросы решаем правилом до ИИ.
        if (preg_match('/(решени|рассмотрел|актуал(ен|ьн))\w*.{0,60}(сч[её]т|кп\b|коммерческ|предложени)|(сч[её]т|кп\b|коммерческ\w*\s+предложени).{0,60}(решени|актуал(ен|ьн)|рассмотр)|(пришл|пришёл|пришел|получил|дошл|дошёл|дошел|ознакомил)\w*\s+ли\b|нужно\s+ли\s+(подготовить|выставить|сформировать)\s+сч[её]т/u', $text)) {
            return 'Спасибо, ваше предложение получили. Решение по закупке пока не принято — по итогам рассмотрения предложений вернёмся к вам.';
        }
        // «Счёт выставляем?» (09.12.2026: ИИ ответил «условия оплаты обсуждаются индивидуально» — мимо вопроса).
        if (preg_match('/сч[её]т\w*\s+(вам\s+)?выставля(ем|ть|ете|ю)|выставля(ем|ть|ете|ю)\s+(ли\s+)?(вам\s+)?сч[её]т|выставить\s+(вам\s+)?сч[её]т|сч[её]т\s+(вам\s+)?выставить/u', $text)) {
            return 'Пока нужно только КП — счёт попросим после согласования закупки.';
        }

        return null;
    }

    /**
     * «Дайте другой номер / не можем дозвониться» (10.12.2026, #1444: повторили тот же номер). В легенде ящика общего
     * пула телефон — номер реальной организации, сотрудник вымышленный: другого номера нет, связь — по почте. Личный
     * ящик клиента (его настоящие контакты) — не трогаем, решает ИИ/заказчик.
     */
    public static function phoneAnswer(object $question, ?object $sender): ?string
    {
        if ($sender === null || ($sender->pool ?? null) === 'personal' || (int) ($sender->is_personal ?? 0) === 1) {
            return null;
        }
        $text = mb_strtolower((string) ($question->question_text ?? ''));
        if (!preg_match('/(друг\w*|ин\w*|дополнительн\w*|мобильн\w*|прям\w*)\s+(номер|телефон|контакт)|не\s+(можем|могу|получается|удалось|удаётся|удается)\s+(до\s*звонить|дозвонит\w*|связаться)|не\s+дозвон|(номер|телефон)\w*.{0,30}(не\s+отвеча|не\s+доступ|недоступ|не\s+существ|неверн|не\s+работа|не\s+берут|занят)/u', $text)) {
            return null;
        }
        $email = trim((string) ($sender->email ?? ''));

        return 'Другого номера, к сожалению, нет — удобнее всего держать связь по почте' . ($email !== '' ? " ({$email})" : '')
            . ': все вопросы по КП можно задать в ответ на это письмо, ответим оперативно.';
    }

    /** Тому же поставщику с того же ящика уже отправляли ответ за последние $hours часов. */
    private static function recentlyRepliedTo(object $question, ?object $batch, int $hours): bool
    {
        return DB::connection('reports')->table('outgoing_replies')
            ->where('supplier_id', (int) $question->supplier_id)
            ->when($batch !== null, fn ($w) => $w->where('sender_id', (int) $batch->sender_id))
            ->where('created_at', '>=', now()->subHours($hours))
            ->exists();
    }

    /** Вопрос о параметре позиции, который знает только заказчик: длина, размер, исполнение, материал… */
    public static function asksItemParameter(object $question): bool
    {
        $text = mb_strtolower((string) ($question->question_text ?? ''));

        return (bool) preg_match('/длин\w*|диаметр|габарит|размер(?!\w*\s+(парти|заказ|скидк))|исполнени|материал|марк\w*\s+стали|класс\w*\s+прочност|характеристик|параметр|модел\w*\s+(оборудован|лифт|станк|техник)|какой\s+(именно|нужен)|какая\s+(именно|нужна)|какое\s+(именно|нужно)/u', $text);
    }

    /**
     * Этот же текст ответа уже уходил поставщику с того же ящика за $days дней (сравнение без пробелов/регистра по
     * началу ответа — в письме он стоит после приветствия, дальше цитата).
     */
    public static function sameAnswerSent(object $question, ?object $batch, string $answer, int $days = 7): bool
    {
        $norm = fn ($t) => trim((string) preg_replace('/\s+/u', ' ', mb_strtolower((string) $t)));
        $head = mb_substr($norm($answer), 0, 120);
        if (mb_strlen($head) < 20) {
            return false;
        }

        return DB::connection('reports')->table('outgoing_replies')
            ->where('supplier_id', (int) $question->supplier_id)
            ->when($batch !== null, fn ($w) => $w->where('sender_id', (int) $batch->sender_id))
            ->where('created_at', '>=', now()->subDays($days))->where('status', '!=', 'failed')
            ->pluck('body_text')->contains(fn ($b) => str_contains($norm($b), $head));
    }

    /** Реквизиты организации ящика (по ИНН, иначе по заголовку ответа) уже уходили поставщику с этого ящика за $hours ч. */
    public static function requisitesSentRecently(object $question, ?object $batch, ?object $sender, int $hours): bool
    {
        $inn = trim((string) ($sender->organization_inn ?? ''));

        return DB::connection('reports')->table('outgoing_replies')
            ->where('supplier_id', (int) $question->supplier_id)
            ->when($batch !== null, fn ($w) => $w->where('sender_id', (int) $batch->sender_id))
            ->where('created_at', '>=', now()->subHours($hours))->where('status', '!=', 'failed')
            ->where('body_text', 'like', '%' . ($inn !== '' ? $inn : 'реквизиты нашей организации') . '%')
            ->exists();
    }

    /** Закрыть вопрос без письма (как silent-close у auto-close-questions). */
    private static function closeSilently(object $question): void
    {
        $db = DB::connection('reports');
        $db->table('supplier_questions')->where('id', (int) $question->question_id)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'answered_at' => now()]);
        $db->table('email_conversations')->where('id', (int) $question->conversation_id)->update(['has_pending_question' => 0]);
    }

    private function forcedAnswer(object $question, array $items, array $decision): ?string
    {
        $text = mb_strtolower((string) ($question->question_text ?? ''));

        // Просьба повторить заявку / «не вижу таблицу».
        if (preg_match('/не\\s*вид\\w*\\s+табл|таблиц\\w*\\s+не\\s+(виж|вид|приш|откр)|(вышлите|отправьте|пришлите|скиньте|продублируйте)\\s+.{0,30}(ещ[её]\\s*раз|повторно|заново|снова)|продублир|повтор\\w*\\s+(спис|позиц|заявк|запрос)/u', $text)) {
            $repeat = $this->repeatItemsText($items);
            if ($repeat !== null) {
                return $repeat;
            }
        }

        // Запрос фото/файла + у позиции есть артикул → предлагаем артикул вместо фото.
        if (preg_match('/фото|фотограф|снимок|шильд|чертеж|чертёж|схем|изображени/u', $text)) {
            $art = $this->relatedArticle($items, $decision);
            if ($art !== null) {
                return 'Фотографию предоставить не можем, но известен артикул производителя: ' . $art
                    . '. Сможете подобрать/предложить по этому артикулу? При необходимости пришлём дополнительные данные из заявки.';
            }
        }

        return null;
    }

    /**
     * Артикул позиции, к которой относится вопрос (по related_item_id; для заявки
     * из одной позиции — её артикул). null, если артикула нет / неоднозначно.
     *
     * @param array<int,object> $items
     * @param array<string,mixed> $decision
     */
    private function relatedArticle(array $items, array $decision): ?string
    {
        $itemId = (int) ($decision['related_item_id'] ?? 0);
        if ($itemId > 0) {
            foreach ($items as $it) {
                if ((int) ($it->id ?? 0) === $itemId) {
                    $art = trim((string) ($it->article ?? ''));

                    return ($art !== '' && mb_strtolower($art) !== 'не указан') ? $art : null;
                }
            }

            return null;
        }
        if (count($items) === 1) {
            $art = trim((string) ($items[0]->article ?? ''));

            return ($art !== '' && mb_strtolower($art) !== 'не указан') ? $art : null;
        }

        return null;
    }

    /**
     * Текстовый повтор запрошенных позиций (дубль заявки без вложений).
     *
     * @param array<int,object> $items
     */
    private function repeatItemsText(array $items): ?string
    {
        if ($items === []) {
            return null;
        }
        $lines = ['Дублируем заявку — запрошенные позиции:'];
        $n = 0;
        foreach ($items as $it) {
            $n++;
            $name = trim((string) ($it->name ?? ''));
            $art = trim((string) ($it->article ?? ''));
            $qty = trim((string) ($it->quantity ?? ''));
            $qn = str_replace(',', '.', $qty);
            if (is_numeric($qn)) {
                $qf = (float) $qn;
                $qty = (floor($qf) === $qf) ? (string) (int) $qf : rtrim(rtrim(number_format($qf, 3, '.', ''), '0'), '.');
            }
            $unit = trim((string) ($it->unit ?? ''));
            $artPart = ($art !== '' && mb_strtolower($art) !== 'не указан') ? (', артикул: ' . $art) : '';
            $qtyPart = ($qty !== '') ? (', кол-во: ' . $qty . ' ' . $unit) : '';
            $lines[] = $n . '. ' . $name . $artPart . $qtyPart;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string,mixed> $cfg блок config('services.email_questions')
     */
    private function makeClient(array $cfg): OpenAIClassifierClient
    {
        $oc = config('services.openai_classifier');

        return new OpenAIClassifierClient(
            baseUrl: rtrim((string) ($oc['base_url'] ?? ''), '/'),
            apiKey: (string) ($oc['api_key'] ?? ''),
            proxyKey: (string) ($oc['proxy_key'] ?? ''),
            modelMini: (string) ($oc['model_mini'] ?? 'gpt-4o-mini'),
            modelFull: (string) ($oc['model_full'] ?? 'gpt-4o'),
            timeout: (int) ($cfg['timeout'] ?? 60),
        );
    }
}
