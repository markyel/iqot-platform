<?php

namespace App\Services\Questions;

use App\Jobs\ProcessSupplierQuestionJob;
use App\Services\Api\OpenAIClassifierClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ежедневная проверка отправленных ответов поставщикам (08.12.2026, решение владельца). Каждый ответ: правила без ИИ
 * (выдуманные реквизиты, раскрытие заказчика/мониторинга, ссылка на сайт самого поставщика, пустой, повтор) и оценка
 * ИИ (ответил ли на вопрос, нет ли выдумок и обещаний). Итог — reply_audits; разбор — emails:audit-replies --report.
 */
class ReplyAuditor
{
    /** Признаки утечки: домены и сайты заказчика, внутренняя кухня мониторинга. */
    private const LEAK_RE = '/mylift|myzip|мониторинг|\bMON-|техническ\w*\s+заявк|iqot/ui';

    private const PLACEHOLDER_RE = '/примерн\w*\s+(ул|д\.|дом|адрес)|ул\.\s*примерн|не\s+указан|\[[^\]]{2,40}\]|\{[^}]{2,40}\}|xxx|todo|lorem/ui';

    public function __construct(private readonly OpenAIClassifierClient $client, private readonly string $model)
    {
    }

    /**
     * @return array{audited:int, ok:int, weak:int, wrong:int, failed:int}
     */
    public function run(\DateTimeInterface $from, \DateTimeInterface $to, int $limit = 500): array
    {
        $out = ['audited' => 0, 'ok' => 0, 'weak' => 0, 'wrong' => 0, 'failed' => 0];
        $done = DB::table('reply_audits')->where('sent_at', '>=', $from)->pluck('outgoing_reply_id')->flip();
        $replies = DB::connection('reports')->table('outgoing_replies as o')
            ->leftJoin('supplier_questions as sq', 'sq.id', '=', 'o.supplier_question_id')
            ->leftJoin('email_conversations as ec', 'ec.id', '=', 'o.conversation_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->where('o.status', 'sent')->whereBetween('o.sent_at', [$from, $to])->orderBy('o.id')->limit($limit)
            ->get(['o.id', 'o.supplier_question_id', 'o.supplier_id', 'o.sender_id', 'o.sent_at', 'o.body_text', 'o.to_email',
                'sq.question_text', 'sq.status as q_status', 'sq.request_item_id', 'sq.batch_id', 'ec.batch_id as conv_batch_id',
                's.name as supplier_name', 's.website as supplier_website', 's.email as supplier_email']);
        $loader = new QuestionContextLoader();
        foreach ($replies as $r) {
            if (isset($done[$r->id])) {
                continue;
            }
            try {
                $row = $this->audit($r, $loader);
                DB::table('reply_audits')->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
                $out['audited']++;
                $out[$row['verdict']]++;
            } catch (\Throwable $e) {
                $out['failed']++;
                Log::warning('ReplyAuditor: не проверен', ['reply_id' => $r->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return $out;
    }

    /** Текст нашего ответа без приветствия, подписи и цитаты. */
    public static function answerText(string $body): string
    {
        $t = str_replace("\r", '', $body);
        $t = preg_split('/\n-{3}\s*\n|\nС уважением|\n\d{1,2}\s+\S+\s+\d{4}\s*г\.,|\n>/u', $t)[0] ?? $t;
        $t = preg_replace('/^\s*(Приветствую|Здравствуйте|Добрый день|Уважаемые коллеги)[^\n]*\n/u', '', $t);

        return trim((string) $t);
    }

    /**
     * Правила без ИИ.
     *
     * @return array<int,string>
     */
    public static function ruleIssues(string $answer, ?string $supplierWebsite, ?string $supplierEmail): array
    {
        $issues = [];
        if (mb_strlen($answer) < 15) {
            $issues[] = 'empty';
        }
        if (preg_match(self::PLACEHOLDER_RE, $answer, $m)) {
            $issues[] = 'placeholder: ' . $m[0];
        }
        if (preg_match(self::LEAK_RE, $answer, $m)) {
            $issues[] = 'leak: ' . $m[0];
        }
        if (preg_match('/запрошенной информации у нас нет/u', $answer)) {
            $issues[] = 'generic_no_info';
        }
        $host = fn (?string $u) => $u ? preg_replace('~^www\.~', '', mb_strtolower((string) (parse_url(str_contains($u, '//') ? $u : 'http://' . $u, PHP_URL_HOST) ?: ''))) : '';
        $own = array_filter([$host($supplierWebsite), str_contains((string) $supplierEmail, '@') ? mb_strtolower(substr(strrchr((string) $supplierEmail, '@'), 1)) : '']);
        if (preg_match_all('~https?://[^\s)>"]+~u', $answer, $mm)) {
            foreach ($mm[0] as $url) {
                $h = $host($url);
                foreach ($own as $d) {
                    if ($h === $d || str_ends_with($h, '.' . $d)) {
                        $issues[] = 'own_site_link: ' . $h;
                    }
                }
            }
        }

        return array_values(array_unique($issues));
    }

    private function audit(object $r, QuestionContextLoader $loader): array
    {
        $answer = self::answerText((string) $r->body_text);
        $question = trim((string) ($r->question_text ?? ''));
        $batchId = (int) ($r->batch_id ?: $r->conv_batch_id);
        $monitoring = $batchId > 0 && ProcessSupplierQuestionJob::isMonitoringBatch($batchId);
        $by = match (true) {
            (bool) preg_match('/запрошенной информации у нас нет/u', $answer) => 'auto_close',
            $r->q_status === 'author_answered' => 'author',
            default => 'auto',
        };
        $issues = self::ruleIssues($answer, $r->supplier_website, $r->supplier_email);
        // Тот же ответ тому же поставщику с того же ящика за сутки — повтор.
        $dup = DB::connection('reports')->table('outgoing_replies')->where('supplier_id', (int) $r->supplier_id)
            ->where('sender_id', (int) $r->sender_id)->where('status', 'sent')->where('id', '<', (int) $r->id)
            ->where('sent_at', '>=', \Carbon\Carbon::parse($r->sent_at)->subDay())->get(['body_text'])
            ->contains(fn ($o) => self::answerText((string) $o->body_text) === $answer);
        if ($dup) {
            $issues[] = 'duplicate_24h';
        }

        $sender = $r->sender_id ? $loader->loadSender((int) $r->sender_id) : null;
        $item = $r->request_item_id ? DB::connection('reports')->table('request_items')->where('id', (int) $r->request_item_id)->first(['id', 'name', 'article', 'brand']) : null;
        $judge = $this->judge($question, $answer, $monitoring, $item, $sender, (string) $r->supplier_name);

        $verdict = $judge['verdict'];
        $hard = array_filter($issues, fn ($i) => !in_array($i, ['generic_no_info'], true));
        if ($hard !== [] && $verdict === 'ok') {
            $verdict = str_starts_with((string) reset($hard), 'duplicate') ? 'weak' : 'wrong';
        }
        if ($verdict === 'ok' && in_array('generic_no_info', $issues, true)) {
            $verdict = 'weak';
        }

        return [
            'outgoing_reply_id' => (int) $r->id, 'supplier_question_id' => $r->supplier_question_id, 'supplier_id' => $r->supplier_id,
            'sender_id' => $r->sender_id, 'sent_at' => $r->sent_at, 'answered_by' => $by,
            'request_source' => $monitoring ? 'monitoring' : 'client', 'verdict' => $verdict,
            'issues' => json_encode(array_values(array_merge($issues, $judge['problems'])), JSON_UNESCAPED_UNICODE),
            'reason' => $judge['reason'], 'better_answer' => $judge['better'],
            'question_text' => mb_substr($question, 0, 4000), 'answer_text' => mb_substr($answer, 0, 4000), 'judge_model' => $this->model,
        ];
    }

    /** @return array{verdict:string, problems:array<int,string>, reason:?string, better:?string} */
    private function judge(string $question, string $answer, bool $monitoring, ?object $item, ?object $sender, string $supplier): array
    {
        $org = $sender ? implode('; ', array_filter([
            $sender->organization_name ?? null, ($sender->organization_inn ?? null) ? 'ИНН ' . $sender->organization_inn : null,
            ($sender->organization_kpp ?? null) ? 'КПП ' . $sender->organization_kpp : null,
            ($sender->organization_legal_address ?? null) ? 'адрес ' . $sender->organization_legal_address : null,
            ($sender->organization_actual_address ?? null) ? 'факт. адрес ' . $sender->organization_actual_address : null,
            ($sender->organization_phone ?? null) ? 'тел. организации ' . $sender->organization_phone : null,
            ($sender->organization_email ?? null) ? 'e-mail организации ' . $sender->organization_email : null,
            ($sender->organization_director_name ?? null) ? 'директор ' . $sender->organization_director_name : null,
        ])) : '';
        // Контактное лицо — сотрудник, от чьего ящика идёт переписка: его ФИО, телефон и e-mail — тоже настоящие данные.
        $person = $sender ? implode('; ', array_filter([
            ($sender->sender_full_name ?? null) ?: ($sender->sender_name ?? null),
            ($sender->phone ?? null) ? 'тел. ' . $sender->phone : null,
            ($sender->email ?? null) ? 'e-mail ' . $sender->email : null,
        ])) : '';
        $system = <<<TXT
Ты проверяешь ответы, которые закупщик отправил поставщику на его вопрос по запросу цены. Ответ уже ушёл. Оцени его.

Контекст: закупщик запрашивает КП (цену). Конкретная закупка не обещана: решение принимается после сравнения предложений.
Если запрос «мониторинговый» — закупщику нужна цена за единицу каталога; фото, ТЗ, чертежей у него нет, есть только название и артикул; город — город его организации; оригинал и аналог интересны оба.

Ошибка (verdict="wrong"), если ответ:
- выдумывает факты: реквизиты, адрес, телефон, ИНН, e-mail, ФИО не из данных организации и не из данных сотрудника ниже (телефон, e-mail и ФИО сотрудника — настоящие контакты, их указывать можно); несуществующие документы, сроки, объёмы;
- обещает то, чего закупщик не решал: подтверждает заказ, сроки оплаты, договор;
- даёт явно битые данные: обрезанный телефон (меньше 10 цифр), пустые поля;
- раскрывает внутреннюю кухню (что это мониторинг цен, кто конечный заказчик) или называет чужие цены как обязательство;
- отвечает не на тот вопрос или противоречит вопросу;
- грубый или бессмысленный.
НЕ ошибка: выдать реквизиты организации по просьбе поставщика — для счёта, карточки партнёра, регистрации запроса, «как юрлицо» (так поставщик выставляет КП/счёт; это не обещание закупки); фразы «оформляем как юрлицо» / «заказ формируется как юрлицо» вместе с реквизитами — ok. Если ответ прямо обещает заказ («оформляем заказ», «подтверждаем заказ») — это weak, а не wrong.
НЕ ошибка: на вопросы о маркировке («Честный знак», ЭДО) ответ «сейчас нужно только КП, маркировку решим при заказе» — ok (правило владельца).
Слабый (verdict="weak"), если ответ безопасен, но не помогает поставщику дать КП: общая отписка, когда ответить по существу было можно; лишняя просьба; поставщик явно переспросит.
Иначе verdict="ok". Не придирайся к стилю.

Отвечай строго JSON: {"verdict":"ok|weak|wrong","problems":["кратко, по-русски"],"reason":"одно предложение","better_answer":"как лучше ответить (только если weak/wrong), иначе пусто"}
TXT;
        $user = "Тип запроса: " . ($monitoring ? 'мониторинговый (нужна цена каталога)' : 'заявка клиента (реальная закупка)') . "\n"
            . "Поставщик: {$supplier}\n"
            . ($item ? 'Позиция: ' . ProcessSupplierQuestionJob::itemLine($item) . "\n" : '')
            . ($org !== '' ? "Данные организации закупщика: {$org}\n" : "Данные организации закупщика: нет\n")
            . ($person !== '' ? "Сотрудник закупщика, который ведёт переписку (контактное лицо): {$person}\n" : '')
            . "\nВопрос поставщика:\n" . mb_substr($question !== '' ? $question : '(вопрос не сохранён)', 0, 2000)
            . "\n\nНаш ответ:\n" . mb_substr($answer, 0, 2000);
        $raw = $this->client->jsonCompletion($this->model, $system, $user, 600);
        $v = mb_strtolower((string) ($raw['verdict'] ?? ''));

        return [
            'verdict' => in_array($v, ['ok', 'weak', 'wrong'], true) ? $v : 'weak',
            'problems' => array_values(array_filter(array_map(fn ($p) => mb_substr(trim((string) $p), 0, 200), (array) ($raw['problems'] ?? [])))),
            'reason' => isset($raw['reason']) ? mb_substr((string) $raw['reason'], 0, 1000) : null,
            'better' => !empty($raw['better_answer']) ? mb_substr((string) $raw['better_answer'], 0, 2000) : null,
        ];
    }
}
