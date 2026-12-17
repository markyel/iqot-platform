<?php

namespace App\Services\Generate;

use App\Support\Senders\OrgText;
use Illuminate\Support\Facades\DB;

/**
 * Письмо «как пишет клиент» (решение владельца 17.12.2026): несколько строк простым текстом в постоянной манере
 * ящика (HumanManner), без таблиц, карточек и строки «Внутр. номер». Номер запроса — коротко в тексте и в теме:
 * часть поставщиков отвечает с новой темой, часть — без цитаты.
 *
 * ИИ не нужен: фразы собственные, название позиции не склоняется. Кто пишет так, а кто по шаблону, — senders.letter_style
 * (раскладывает emails:letter-style), ветка «ящик на батч» — поровну по id.
 */
final class HumanLetter
{
    public const STYLE = 'human';

    /** Признак в email_batches.ai_model — по нему сравниваются ответы двух стилей. */
    public const AI_MODEL = 'human';

    /** @var array<int,array{human:bool,pool:string}> */
    private static array $uses = [];

    /** @param array<string,mixed> $sender полный профиль (CampaignSenderAssigner::fullSender) */
    public static function usesFor(array $sender, bool $customerRequest = false): bool
    {
        $id = (int) ($sender['id'] ?? 0);
        if ($id <= 0 || !(bool) config('services.email_generate.human.enabled', false)) {
            return false;
        }
        $row = self::$uses[$id] ??= (function () use ($id): array {
            $r = DB::connection('reports')->table('senders')->where('id', $id)->first(['email', 'pool', 'letter_style']);

            return ['human' => $r !== null && self::decide($id, (string) $r->email, (string) $r->pool, $r->letter_style), 'pool' => (string) ($r->pool ?? '')];
        })();

        // Именная заявка с общего ящика: в тексте нужен заказчик — это умеет только прежний шаблон.
        return $row['human'] && (!$customerRequest || $row['pool'] === 'personal');
    }

    public static function decide(int $id, string $email, string $pool, ?string $style): bool
    {
        if ($style !== null && $style !== '') {
            return $style === self::STYLE;
        }
        $domain = mb_strtolower(ltrim((string) strrchr($email, '@'), '@'));
        if (in_array($domain, (array) config('services.email_generate.human.domains', []), true)) {
            return true;
        }

        return $pool === 'alias' && $id % 2 === 0;
    }

    /** Личный ящик клиента: название его организации в подписи обязательно. */
    public static function isPersonal(int $id): bool
    {
        return (self::$uses[$id]['pool'] ?? DB::connection('reports')->table('senders')->where('id', $id)->value('pool')) === 'personal';
    }

    public static function forget(): void
    {
        self::$uses = [];
    }

    /**
     * @param array<string,mixed> $sender
     * @param array<int,array<string,mixed>> $items
     * @param string $number номер запроса; '' — без номера (ветка «ящик на батч»)
     * @param string $key ключ письма: какие из своих фраз ящик возьмёт на этот раз
     * @return array{subject:string, html:string, text:string}
     */
    public static function compose(array $sender, array $items, string $number, string $key, bool $personal = false, bool $showPhone = false): array
    {
        $m = new HumanManner((int) ($sender['id'] ?? 0));
        $items = array_values(array_map(static fn ($it) => self::item((array) $it), $items));
        $many = count($items) > 1;
        $site = $many ? null : $items[0]['site'];

        $numberUsed = $number === '';
        $number = $number === '' ? '' : $m->numberSign() . $number;
        $intro = [];   // строки до позиций
        $tail = [];    // строки после
        $list = self::itemLines($m, $items);
        $spaced = $m->blankAroundItems();

        if ($site !== null) {
            $p = $m->sitePhrase($site['kind'], $key);
            $intro = [$p[0] . ':'];
            if ($site['kind'] === 'match') {
                $tail = [$p[1], $site['url'], $p[2]];
            } else {
                $list[] = $site['url'];
                $tail = [str_replace('{price}', (string) $site['price'], $p[1])];
            }
        } else {
            switch ($many && $m->layout() === 'woven' ? 'need' : $m->layout()) {
                case 'ask':
                    $inLead = !$numberUsed && $m->numberPlace() === 'lead';
                    $intro = [str_replace('{n}', $number, $m->ask($key, $inLead)) . ':'];
                    $numberUsed = $numberUsed || $inLead;
                    break;
                case 'woven':
                    $w = $m->woven($key);
                    $list = [];
                    $intro = [str_replace('{item}', self::lower(self::line($m, $items[0], true)), $w[0]) . ' ' . $w[1]];
                    $intro[0] = self::oneQuestion($intro[0]);
                    break;
                case 'item_first':
                    $tail = [$m->question($key)];
                    break;
                default:
                    $intro = [$m->need($key, $many) . ':'];
                    $tail = [$m->question($key)];
            }
        }

        $lines = [];
        [$greet, $mark] = $m->greeting();
        $first = $greet . $mark;
        if (!$numberUsed && $m->numberPlace() === 'head') {
            $head = $m->words('{Nom} ') . $number . '.';
            $first = $greet === '' ? $head : $greet . ($mark === '' || $mark === ',' ? ($mark === ',' ? $m->words(', {nom} ') . $number . '.' : '. ' . $head) : $mark . ' ' . $head);
            $numberUsed = true;
        }
        if ($first !== '') {
            if ($intro !== [] && $greet !== '' && $m->greetingInline()) {
                $glue = str_ends_with($first, ',') ? ' ' . self::lower($intro[0]) : (preg_match('/[.!]$/u', $first) ? ' ' : '. ') . $intro[0];
                $intro[0] = $first . $glue;
            } else {
                $lines[] = $first;
                if ($m->blankAfterGreeting() || $intro === []) {
                    $lines[] = '';
                }
            }
        }
        array_push($lines, ...$intro);
        if ($spaced && $intro !== [] && $list !== []) {
            $lines[] = '';
        }
        array_push($lines, ...$list);
        foreach ($items as $it) {
            if ($it['note'] !== '' && !$many) {
                $lines[] = $it['note'];
            }
        }
        if ($spaced && $list !== [] && ($tail !== [] || !$numberUsed)) {
            $lines[] = '';
        }
        if (!$numberUsed) {
            $phrase = str_replace('{n}', $number, $m->numberPhrase());
            if ($tail !== [] && $site === null) {
                $tail[array_key_last($tail)] .= ' ' . $phrase;
            } else {
                $tail[] = $phrase;
            }
        }
        if ($tail !== [] && !$m->finalDot()) {
            $tail[array_key_last($tail)] = (string) preg_replace('/(?<!\.)\.$/u', '', $tail[array_key_last($tail)]);
        }
        array_push($lines, ...$tail);

        $lines = [...$lines, ...self::signature($m, $sender, $personal, $showPhone)];

        return [
            'subject' => self::subject($m, $items[0], $number),
            'html' => self::html($m, $lines),
            'text' => implode("\n", $lines),
        ];
    }

    /** Ответ поставщику на его вопрос — в той же манере. Возвращает строки без цитаты. */
    public static function reply(array $sender, string $answer, string $number, bool $personal = false, bool $showPhone = false): array
    {
        $m = new HumanManner((int) ($sender['id'] ?? 0));
        [$greet, $mark] = $m->greeting();
        $lines = [];
        $lines[] = ($greet ?: 'Здравствуйте') . ($greet === '' ? '.' : $mark);
        if ($m->blankAfterGreeting()) {
            $lines[] = '';
        }
        foreach (preg_split('/\R/u', trim($answer)) ?: [] as $l) {
            $lines[] = rtrim($l);
        }
        if ($number !== '') {
            $lines[] = $m->words('{Our} ') . $m->numberSign() . $number . '.';
        }
        $lines = [...$lines, ...self::signature($m, $sender, $personal, $showPhone)];

        return ['html' => self::fragment($m, $lines), 'text' => implode("\n", $lines)];
    }

    // ── Позиция ─────────────────────────────────────────────────────────────

    /** @return array{name:string,brand:string,article:string,q:string,u:string,w:string,note:string,site:?array{kind:string,url:string,price:string}} */
    private static function item(array $it): array
    {
        $clean = static fn (mixed $v): string => in_array(mb_strtolower(trim((string) $v)), ['', 'null', '—', '-', 'н/д'], true) ? '' : trim((string) preg_replace('/\s+/u', ' ', (string) $v));
        $name = $clean($it['name'] ?? null);
        $price = '';
        if (preg_match('/\s+—\s+на вашем сайте\s+(.+)$/u', $name, $mm)) {
            $price = str_replace(' ₽', ' руб', $mm[1]);
            $name = trim((string) preg_replace('/\s+—\s+на вашем сайте\s+.+$/u', '', $name));
        }
        // Пометка каталога, а не слова покупателя.
        $name = trim((string) preg_replace('/\(?\s*снят\S*\s+с\s+производства\s*\)?/iu', '', $name));
        $brand = self::brand($clean($it['brand'] ?? null));
        $article = $clean($it['article'] ?? null);
        if (preg_match('/^M\d{5}$/', $article)) {
            $article = ''; // внутренний код mzCorp (M24973): поставщику он ничего не говорит
        }
        if ($brand !== '' && self::named($name, $brand)) {
            $brand = '';
        }
        if ($article !== '' && CampaignEmailBuilder::mentions($name, $article)) {
            $article = '';
        }
        $desc = $clean($it['description'] ?? null);
        $site = null;
        if (preg_match('~(Цена на сайте: .*?Страница|Товар на вашем сайте \(цена не указана\)|Товар на вашем сайте|Похожую позицию нашли у вас на сайте):\s*(https?://\S+)~u', $desc, $mm)) {
            $kind = match (true) {
                str_starts_with($mm[1], 'Цена') => 'verify',
                str_contains($mm[1], 'не указана') => 'on_request',
                str_starts_with($mm[1], 'Товар') => 'actual',
                default => 'match',
            };
            $site = ['kind' => $kind === 'verify' && $price === '' ? 'actual' : $kind, 'url' => rtrim($mm[2], '.'), 'price' => $price];
            $desc = trim(str_replace($mm[0], '', $desc));
            $desc = trim((string) preg_replace('/^\.?\s*Просим актуальную цену и наличие\.?/u', '', $desc), ' .');
        }
        $q = (float) str_replace([' ', ','], ['', '.'], (string) ($it['quantity'] ?? 1)) ?: 1.0;
        $qs = floor($q) === $q ? (string) (int) $q : str_replace('.', ',', rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.'));
        $u = rtrim($clean($it['unit'] ?? null) ?: 'шт', '.');

        return [
            'name' => $name !== '' ? $name : trim($brand . ' ' . $article), 'brand' => $name !== '' ? $brand : '', 'article' => $name !== '' ? $article : '',
            'q' => $qs, 'u' => $u, 'w' => $u === 'шт' ? self::pieces($q) : $u,
            'note' => mb_strlen($desc) >= 4 && mb_strlen($desc) <= 300 && !str_contains($desc, 'http') && !CampaignEmailBuilder::mentions($name, $desc) ? $desc : '',
            'site' => $site,
        ];
    }

    /** «%D0%BB%D0%B8…» в тексте ссылки — нечитаемая стена: показываем кириллицей, сам адрес не меняем. */
    private static function readableUrl(string $url): string
    {
        $u = rawurldecode($url);

        return mb_check_encoding($u, 'UTF-8') && !preg_match('/[\s<>"\x00-\x1f]/u', $u) ? $u : $url;
    }

    private const BRANDS_RU = ['otis' => 'отис', 'schindler' => 'шиндлер', 'kone' => 'коне', 'thyssen' => 'тиссен', 'thyssenkrupp' => 'тиссен', 'mitsubishi' => 'митсубиси',
        'siemens' => 'сименс', 'schneider electric' => 'шнайдер', 'sigma' => 'сигма', 'щербинка' => 'щлз'];

    private static function named(string $name, string $brand): bool
    {
        if (CampaignEmailBuilder::mentions($name, $brand)) {
            return true;
        }
        $ru = self::BRANDS_RU[mb_strtolower($brand)] ?? null;

        return $ru !== null && preg_match('/(?<!\p{L})' . $ru . '/iu', $name) === 1;
    }

    private static function brand(string $b): string
    {
        $b = trim((string) preg_replace(['/\([^)]*\)/u', '/(?<!\p{L})(ОАО|ООО|ЗАО|АО|SRL|GMBH|LTD)(?!\p{L})\.?/iu', '/["«»]/u'], '', $b), ' ,.');

        if (preg_match('/запчаст|оборудован|комплектующ/iu', $b)) {
            return ''; // раздел каталога вместо марки
        }

        // «SCHINDLER» в карточке товара — человек пишет «Schindler».
        return (string) preg_replace_callback('/(?<!\p{L})[A-Z]{5,}(?!\p{L})/u', static fn ($m) => ucfirst(strtolower($m[0])), (string) preg_replace('/\s+/u', ' ', $b));
    }

    private static function pieces(float $q): string
    {
        $n = (int) $q;
        if ((float) $n !== $q) {
            return 'штуки';
        }

        return match (true) {
            $n % 10 === 1 && $n % 100 !== 11 => 'штука',
            $n % 10 >= 2 && $n % 10 <= 4 && !($n % 100 >= 12 && $n % 100 <= 14) => 'штуки',
            default => 'штук',
        };
    }

    /** @return array<int,string> */
    private static function itemLines(HumanManner $m, array $items): array
    {
        $many = count($items) > 1;
        $bullet = $many ? $m->bullet() : '';
        $out = [];
        foreach ($items as $i => $it) {
            $out[] = str_replace('1', (string) ($i + 1), $bullet) . self::line($m, $it, false);
        }

        return $out;
    }

    private static function line(HumanManner $m, array $it, bool $inside): string
    {
        $s = strtr($m->itemForm(), ['{name}' => $it['name'], '{brand}' => $it['brand'], '{article}' => $it['article']]);
        $s = (string) preg_replace(['/,?\s*(арт\.|артикул)\s*$/u', '/\(\s*\)/u', '/\s{2,}/u', '/\s+,/u', '/(,\s*)+$/u', '/,\s*,/u', '/^[\s,]+/u'], ['', '', ' ', ',', '', ',', ''], trim($s));
        $qty = $inside ? ', {q} {u}' : $m->quantityForm();
        if ($qty === ' {q} {u}' && preg_match('/\d$/u', trim($s))) {
            $qty = ' - {q} {u}'; // «арт. 602.012 2 шт» читается как один код
        }

        return trim($s) . strtr($qty, ['{q}' => $it['q'], '{u}' => $it['u'], '{w}' => $it['w']]);
    }

    /** Первая буква — строчная, если это обычное слово («Замок», но не «ВКШ» и не «FR655»). */
    private static function lower(string $s): string
    {
        return preg_match('/^[А-ЯЁ](?=[а-яё])/u', $s) ? mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1) : $s;
    }

    private static function oneQuestion(string $s): string
    {
        return (string) preg_replace('/\.\?/u', '?', $s);
    }

    // ── Подпись, тема, вёрстка ──────────────────────────────────────────────

    /** @return array<int,string> */
    private static function signature(HumanManner $m, array $sender, bool $personal, bool $showPhone): array
    {
        $sig = $m->signature();
        $full = trim((string) (($sender['sender_full_name'] ?? '') ?: ($sender['sender_name'] ?? '')));
        if (preg_match('/^(—|-{1,2}|n\/?a|не\s*указан\S*|нет\s*данных|null)$/iu', $full)) {
            $full = '';
        }
        $p = preg_split('/\s+/u', $full, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // «Отдел снабжения Тератек» — не фамилия, имя и отчество.
        $person = count($p) === 3 && preg_match('/(ич|на|оглы|кызы)$/iu', $p[2]) && !preg_match('/^(отдел|служба|снабжение|закупки)/iu', $full);
        $name = !$person ? $full : match ($sig['name']) {
            'last_first' => $p[0] . ' ' . $p[1],
            'first_last' => $p[1] . ' ' . $p[0],
            'first' => $p[1],
            'initials' => $p[0] . ' ' . mb_substr($p[1], 0, 1) . '.' . mb_substr($p[2], 0, 1) . '.',
            default => $full,
        };
        $lines = array_filter([$sig['close'], $name, $sig['role']], static fn ($l) => $l !== '');
        $org = isset($sender['organization_name']) ? trim((string) OrgText::name($sender['organization_name'])) : '';
        if ($org !== '' && ($sig['org'] || $personal)) {
            $lines[] = $org;
        }
        $phone = trim((string) ($sender['phone'] ?? ''));
        if ($showPhone && $phone !== '' && $m->showsPhone()) {
            $lines[] = $phone;
        }

        return $lines === [] ? [] : ['', ...array_values($lines)];
    }

    private static function subject(HumanManner $m, array $item, string $number): string
    {
        $name = $item['name'];
        if ($m->subjectWithArticle() && $item['article'] !== '' && mb_strlen($name . ' ' . $item['article']) <= 45) {
            $name .= ' ' . $item['article'];
        }
        $form = $number === '' ? $m->subjectFormPlain() : $m->subjectForm();
        $s = strtr($form, ['{n}' => $number, '{item}' => self::short($name)]);

        return trim((string) preg_replace('/\s{2,}/u', ' ', $s));
    }

    /** Название для темы: до 45 знаков по границе слова, без оборванных скобок, предлогов и знаков на конце. */
    private static function short(string $name, int $max = 45): string
    {
        if (mb_strlen($name) > $max) {
            $cut = mb_substr($name, 0, $max + 1);
            $sp = mb_strrpos($cut, ' ');
            $name = mb_substr($cut, 0, $sp !== false && $sp > 15 ? $sp : $max);
        }
        while (mb_substr_count($name, '(') > mb_substr_count($name, ')') && ($p = mb_strrpos($name, '(')) !== false && $p > 0) {
            $name = mb_substr($name, 0, $p);
        }
        do {
            $before = $name;
            $name = (string) preg_replace('/(?:[\s,;:\/+\\\\\-–—(\[«]+|\s(?:для|с|со|из|и|к|на|под|от|в|без|до|по))$/u', '', $name);
        } while ($name !== $before);

        return $name;
    }

    /** @param array<int,string> $lines */
    private static function html(HumanManner $m, array $lines): string
    {
        return '<html><head><meta charset="UTF-8"></head><body>' . self::fragment($m, $lines) . '</body></html>';
    }

    /** @param array<int,string> $lines */
    private static function fragment(HumanManner $m, array $lines): string
    {
        $esc = static function (string $l): string {
            $l = htmlspecialchars($l, ENT_QUOTES, 'UTF-8');

            return (string) preg_replace_callback('~https?://[^\s<]+~u', static fn ($m) => '<a href="' . $m[0] . '">' . self::readableUrl($m[0]) . '</a>', $l);
        };
        $lines = array_map($esc, $lines);
        $tag = $m->lineTag();
        $body = match ($tag) {
            'br' => implode("<br>\n", $lines),
            'p' => implode("\n", array_map(static fn ($l) => '<p style="margin:0">' . ($l === '' ? '&nbsp;' : $l) . '</p>', $lines)),
            default => implode("\n", array_map(static fn ($l) => '<div>' . ($l === '' ? '<br>' : $l) . '</div>', $lines)),
        };
        $font = $m->font();

        return '<div' . ($font !== '' ? ' style="' . htmlspecialchars($font, ENT_COMPAT, 'UTF-8') . '"' : '') . '>' . $body . '</div>';
    }
}
