<?php

namespace App\Services\Generate;

/**
 * Манера письма ящика (решение владельца 17.12.2026): вместо готового шаблона с таблицей и карточками — короткое
 * письмо, как пишут настоящие клиенты. Привычки (приветствие, знаки, порядок, запись позиции, подпись, шрифт, тема,
 * номер) выбираются по id ящика и не меняются из письма в письмо; между ящиками — разные сочетания.
 * Доли взяты из разбора 3 576 первых писем клиентов mzcorp; сами тексты, имена и компании не использованы.
 *
 * Фразы не зависят от рода отправителя и не склоняют название позиции («цену на кнопка» — нельзя).
 */
final class HumanManner
{
    /** @var array<string,mixed> */
    private array $cache = [];

    public function __construct(private readonly int $seed)
    {
    }

    // ── Привычки ящика ──────────────────────────────────────────────────────

    /** Приветствие с его знаком: ['Добрый день', '!'] либо ['', '']. */
    public function greeting(): array
    {
        $word = $this->habit('greet', ['Добрый день' => 62, 'Здравствуйте' => 20, 'Доброго дня' => 6, 'Приветствую' => 2, '' => 10]);

        return $word === '' ? ['', ''] : [$word, $this->habit('greet_mark', ['!' => 45, ',' => 25, '.' => 20, '' => 10])];
    }

    /** Текст — в одной строке с приветствием. */
    public function greetingInline(): bool
    {
        return $this->habit('greet_inline', [1 => 35, 0 => 65]) === 1;
    }

    /** ask — просьба и список; need — «нужно: …» и вопрос; woven — позиция внутри вопроса; item_first — сначала позиция. */
    public function layout(): string
    {
        return $this->habit('layout', ['ask' => 40, 'need' => 28, 'woven' => 18, 'item_first' => 14]);
    }

    /** Где номер запроса: lead — в просьбе, tail — отдельной фразой в конце текста, head — сразу после приветствия. */
    public function numberPlace(): string
    {
        return $this->habit('number', ['tail' => 50, 'lead' => 30, 'head' => 20]);
    }

    public function blankAfterGreeting(): bool
    {
        return $this->habit('blank_greet', [1 => 45, 0 => 55]) === 1;
    }

    public function blankAroundItems(): bool
    {
        return $this->habit('blank_items', [1 => 35, 0 => 65]) === 1;
    }

    /** Точка в конце последней фразы. */
    public function finalDot(): bool
    {
        return $this->habit('dot', [1 => 65, 0 => 35]) === 1;
    }

    /** Запись позиции. */
    public function itemForm(): string
    {
        return $this->habit('item', [
            '{name} {brand}, арт. {article}' => 22,
            '{name} {brand} {article}' => 22,
            '{name} {brand}, артикул {article}' => 14,
            '{name} {brand} ({article})' => 14,
            '{article} {name} {brand}' => 12,
            '{name} {article} {brand}' => 10,
            '{name}, {article}, {brand}' => 6,
        ]);
    }

    /** Запись количества: {q} — число, {u} — единица, {w} — единица словом («штука»). */
    public function quantityForm(): string
    {
        return $this->habit('qty', [' - {q} {u}' => 26, ' - {q} {u}.' => 14, ', {q} {u}' => 14, ' – {q} {u}.' => 10, ' {q} {u}' => 12, ' - {q}{u}' => 8, ', {q} {w}' => 8, ' ({q} {u})' => 8]);
    }

    /** Метка строки, когда позиций несколько. */
    public function bullet(): string
    {
        return $this->habit('bullet', ['' => 45, '1. ' => 30, '- ' => 15, '1) ' => 10]);
    }

    /** @return array{close:string,name:string,org:bool,role:string} */
    public function signature(): array
    {
        return [
            'close' => $this->habit('close', ['' => 34, 'С уважением,' => 26, 'С уважением' => 8, '--' => 16, 'Спасибо' => 6, 'Спасибо!' => 4, 'Заранее спасибо' => 6]),
            'name' => $this->habit('sign_name', ['full' => 16, 'last_first' => 22, 'first_last' => 34, 'first' => 16, 'initials' => 12]),
            'org' => $this->habit('sign_org', [1 => 45, 0 => 55]) === 1,
            'role' => $this->habit('sign_role', ['' => 70, 'отдел снабжения' => 10, 'снабжение' => 8, 'закупки' => 6, 'отдел закупок' => 6]),
        ];
    }

    /** Стиль письма целиком; '' — почтовая программа ничего не задала. */
    public function font(): string
    {
        return $this->habit('font', [
            '' => 34,
            'font-family:Calibri,sans-serif;font-size:11pt' => 22,
            'font-family:Arial,sans-serif;font-size:10pt' => 12,
            'font-family:Arial,sans-serif;font-size:15px' => 10,
            'font-family:Roboto,Arial,sans-serif;font-size:14px' => 8,
            'font-family:\'Times New Roman\',serif;font-size:12pt' => 8,
            'font-family:Tahoma,sans-serif;font-size:10pt' => 6,
        ]);
    }

    /** Перенос строк: div — как веб-почта, br — одним куском, p — как Outlook. */
    public function lineTag(): string
    {
        return $this->habit('line', ['div' => 50, 'br' => 25, 'p' => 25]);
    }

    /** Тема; {n} — номер, {item} — короткое название. */
    public function subjectForm(): string
    {
        return $this->words($this->habit('subject', [
            '{Nom} {n}' => 19, 'Запрос цены {n}' => 7, 'Запрос КП {n}' => 5, '{item}, {nom} {n}' => 14, '{item} ({n})' => 12,
            '{Nom} {n} {item}' => 19, '{item} {nom} {n}' => 8, '{item} - цена? ({n})' => 6, 'Запрос: {item} ({n})' => 10,
        ]));
    }

    /** Тема ветки «ящик на батч»: без номера. */
    public function subjectFormPlain(): string
    {
        return $this->habit('subject_plain', ['{item}' => 40, 'Запрос: {item}' => 12, '{item} цена' => 12, 'Запрос цены' => 12, 'Запрос' => 10, 'Заявка' => 8, 'Запрос КП' => 6]);
    }

    public function subjectWithArticle(): bool
    {
        return $this->habit('subject_article', [1 => 30, 0 => 70]) === 1;
    }

    public function showsPhone(): bool
    {
        return $this->habit('sign_phone', [1 => 50, 0 => 50]) === 1;
    }

    /** Ящик называет это либо запросом, либо заявкой — в теме и в тексте одинаково. */
    public function words(string $text): string
    {
        $w = $this->habit('word', ['запрос' => 50, 'заявка' => 50]) === 'запрос'
            ? ['{nom}' => 'запрос', '{Nom}' => 'Запрос', '{dat}' => 'запросу', '{our}' => 'наш запрос', '{Our}' => 'Наш запрос', 'нашей {dat}' => 'нашему запросу']
            : ['{nom}' => 'заявка', '{Nom}' => 'Заявка', '{dat}' => 'заявке', '{our}' => 'наша заявка', '{Our}' => 'Наша заявка', 'нашей {dat}' => 'нашей заявке'];

        return strtr($text, $w);
    }

    /** Знак перед номером. */
    public function numberSign(): string
    {
        return $this->habit('number_sign', ['' => 60, '№ ' => 22, '№' => 18]);
    }

    /** @param array<string,int> $forms */
    public function number(array $forms): string
    {
        return $this->habit('number_form', $forms);
    }

    /** @param array<string,int> $letters */
    public function numberLetters(array $letters): string
    {
        return $this->habit('number_letters', $letters);
    }

    public function pick(string $key, array $values): mixed
    {
        return $values[$this->hash($key) % count($values)];
    }

    public function between(string $key, int $min, int $max): int
    {
        return $min + $this->hash($key) % ($max - $min + 1);
    }

    // ── Фразы: у ящика свои 4 из набора, внутри письма — одна из них ────────

    /** Просьба перед списком (layout ask). */
    private const ASK = [
        'Прошу дать цену и срок', 'Пришлите, пожалуйста, цену и срок поставки', 'Подскажите цену и наличие', 'Нужна цена и срок',
        'Прошу выставить КП', 'Сколько будет стоить', 'Просьба сообщить цену и срок поставки', 'Дайте, пожалуйста, цену',
        'Пришлите КП, пожалуйста', 'Интересует цена и наличие', 'Подскажите, пожалуйста, стоимость и срок', 'Нужно КП',
        'Прошу сообщить стоимость и наличие', 'Запрос цены', 'Просьба дать КП со сроком поставки', 'Сориентируйте по цене и сроку',
        'Прошу цену с НДС и срок', 'Подскажите, есть ли в наличии и сколько стоит',
    ];

    /** То же с номером запроса внутри. */
    private const ASK_NUMBER = [
        'Прошу дать цену и срок по {dat} {n}', 'Пришлите, пожалуйста, КП по {dat} {n}', 'Нужна цена по {dat} {n}',
        'Подскажите цену и наличие, {our} {n}', 'Прошу КП, {nom} {n}', '{Nom} {n}, нужна цена и срок',
        'По {dat} {n} нужна цена и срок поставки', 'Просьба дать цену по {dat} {n}', 'Сколько будет стоить по {dat} {n}',
        '{Nom} {n}, прошу сообщить стоимость и срок',
    ];

    /** Перед списком в layout need. */
    private const NEED = ['Нужно', 'Требуется', 'Ищем', 'Необходимо', 'Нужна такая позиция', 'Нам нужно', 'Интересует', 'Подбираем'];
    private const NEED_MANY = ['Нужно', 'Требуется', 'Ищем', 'Необходимо', 'Нужны такие позиции', 'Нам нужно', 'Интересует', 'Подбираем'];

    /** Вопрос после списка (need, item_first). */
    private const QUESTION = [
        'Сколько стоит и какой срок?', 'Есть в наличии? Какая цена?', 'Подскажите цену и срок поставки.', 'Какая цена и когда сможете отгрузить?',
        'Пришлите, пожалуйста, цену.', 'Сможете поставить? По какой цене?', 'Прошу КП.', 'Сообщите, пожалуйста, цену и наличие.',
        'Есть у вас? Сколько стоит?', 'Жду цену и срок.', 'Прошу сообщить стоимость с НДС и срок.', 'Цена и срок какие?',
        'Дайте, пожалуйста, цену и срок.', 'Если есть, пришлите счёт или КП.', 'Подскажите по цене и наличию.',
    ];

    /** Позиция внутри вопроса (woven). */
    private const WOVEN = [
        ['Есть у вас {item}?', 'Сколько стоит и какой срок?'],
        ['Есть в наличии {item}?', 'Подскажите, пожалуйста, цену.'],
        ['Подскажите, есть ли у вас {item}?', 'Если да, пришлите цену и срок.'],
        ['Можно у вас купить {item}?', 'Какая цена и срок поставки?'],
        ['Нужно: {item}.', 'Сколько стоит?'],
        ['Бывает ли у вас {item}?', 'Интересует цена и срок.'],
        ['Подскажите, {item} есть в наличии?', 'Цена какая?'],
        ['Сколько стоит {item}?', 'И какой срок?'],
    ];

    /** Номер отдельной фразой. */
    private const NUMBER = [
        '{Our} {n}.', '{Nom} {n}.', 'Это по {dat} {n}.', 'В ответе укажите, пожалуйста, {n}.', 'Номер у нас {n}.', 'По нашей {dat} {n}.',
        'Если ответите новым письмом, укажите, пожалуйста, {n}.', 'У нас это {nom} {n}.', 'Номер {n}.', 'В теме ответа оставьте, пожалуйста, {n}.',
        'Наш номер {n}.', 'Для ответа: {nom} {n}.', '{Nom} у нас {n}.',
    ];

    /** Проверка цены с сайта поставщика: [перед позицией, после; {price} — цена сайта]. */
    private const VERIFY = [
        ['Нашли у вас на сайте', 'На сайте цена {price}. Она актуальна? Есть в наличии?'],
        ['С вашего сайта', 'Цена {price} ещё действует? Если да, пришлите счёт или КП.'],
        ['У вас на сайте есть', 'Указано {price}. Подтвердите, пожалуйста, цену и наличие.'],
        ['Интересует с вашего сайта', 'Там {price}, цена не изменилась? Какой срок?'],
        ['Смотрим у вас на сайте', 'Стоит {price}. Это актуально и есть ли в наличии?'],
        ['На вашем сайте увидели', 'Подскажите, цена {price} правильная? Нужно КП.'],
    ];

    /** Товар на сайте без цены. */
    private const ON_REQUEST = [
        ['Нашли у вас на сайте', 'Цены там нет. Сколько стоит и какой срок?'],
        ['С вашего сайта', 'Цена не указана. Сколько стоит и есть ли в наличии?'],
        ['У вас на сайте есть', 'Без цены. Пришлите, пожалуйста, цену и срок.'],
        ['Интересует с вашего сайта', 'Какая цена? Есть в наличии?'],
        ['На вашем сайте увидели', 'Цену не нашли, пришлите, пожалуйста, КП.'],
    ];

    /** Актуальная цена по сайту (сайту не верим): цену сайта не называем. */
    private const ACTUAL = [
        ['Нашли у вас на сайте', 'Какая сейчас цена и есть ли в наличии?'],
        ['С вашего сайта', 'Пришлите, пожалуйста, актуальную цену и срок.'],
        ['У вас на сайте есть', 'Подскажите цену на сегодня и наличие.'],
        ['Интересует с вашего сайта', 'Сколько сейчас стоит? Какой срок?'],
    ];

    /** Похожий товар на сайте поставщика (шаг 0). */
    private const MATCH = [
        ['Нужно', 'Похоже, у вас на сайте это есть:', 'Это то, что нам нужно? Если да, пришлите цену и срок.'],
        ['Ищем', 'Нашли у вас на сайте:', 'Подойдёт? Сколько стоит?'],
        ['Требуется', 'У вас на сайте есть такое:', 'Подскажите, это оно? Если нет, предложите, пожалуйста, что подойдёт.'],
        ['Нам нужно', 'Похожее есть у вас на сайте:', 'Подтвердите, пожалуйста, и пришлите КП.'],
    ];

    public function ask(string $key, bool $withNumber): string
    {
        return $withNumber ? $this->words($this->own('ask_n', self::ASK_NUMBER, 3, $key)) : $this->own('ask', self::ASK, 4, $key);
    }

    public function need(string $key, bool $many): string
    {
        return $this->own('need', $many ? self::NEED_MANY : self::NEED, 2, $key);
    }

    public function question(string $key): string
    {
        return $this->own('question', self::QUESTION, 4, $key);
    }

    /** @return array{0:string,1:string} */
    public function woven(string $key): array
    {
        return $this->own('woven', self::WOVEN, 3, $key);
    }

    public function numberPhrase(): string
    {
        return $this->words($this->own('number_phrase', self::NUMBER, 1, ''));
    }

    /** @return array<int,string> */
    public function sitePhrase(string $kind, string $key): array
    {
        return $this->own('site_' . $kind, match ($kind) {
            'verify' => self::VERIFY,
            'actual' => self::ACTUAL,
            'match' => self::MATCH,
            default => self::ON_REQUEST,
        }, 2, $key);
    }

    // ── Выбор ───────────────────────────────────────────────────────────────

    /** @param array<array-key,int> $weights */
    private function habit(string $key, array $weights): mixed
    {
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }
        $r = $this->hash($key) % array_sum($weights);
        foreach ($weights as $value => $w) {
            if ($r < $w) {
                break;
            }
            $r -= $w;
        }

        return $this->cache[$key] = $value;
    }

    /** Свои $n фраз ящика из набора; какая из них — по ключу письма. */
    private function own(string $key, array $all, int $n, string $letter): mixed
    {
        $order = range(0, count($all) - 1);
        usort($order, fn ($a, $b) => $this->hash("{$key}:{$a}") <=> $this->hash("{$key}:{$b}"));
        $mine = array_slice($order, 0, $n);

        return $all[$mine[$this->hash("{$key}:letter:{$letter}") % count($mine)]];
    }

    private function hash(string $key): int
    {
        return (int) hexdec(substr(md5("manner:{$this->seed}:{$key}"), 0, 7));
    }
}
