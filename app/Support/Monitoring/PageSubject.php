<?php

namespace App\Support\Monitoring;

use Illuminate\Support\Str;

/**
 * Предмет страницы поставщика против названия позиции (08.12.2026, решение владельца). Всё сравнивается в латинице
 * (Str::ascii): одинаково судим заголовок страницы («Вкладыш башмака B22») и её адрес («vkladysh-bashmaka-l80mm-…»).
 *
 *  - partOf: страница про ДЕТАЛЬ нашего товара («вкладыш башмака» за «Башмак») или наш товар — деталь, а на странице
 *    целое «с» ним («башмак с вкладышем» за «Вкладыш»). Только явные детали — белый список; «блок/устройство/панель/
 *    модуль/плата X» на страницах обычно сам X.
 *  - closer: страница среди нескольких позиций одного товара (KM652435G16 — вкладыш и башмак в сборе под одним OEM)
 *    достаётся ближайшей; делим только между по-настоящему разными позициями.
 */
final class PageSubject
{
    private const PART = '/^(vkladysh|vkladish|vstavk|nakladk|katushk|lyzh|rolik|rotor|stator|korpus|segment|shunt|rychag|kabel|pruzhin|vtulk|shkiv|kryshk|prokladk|schetk|schyotk|shchetk|programmator|shestern|podshipnik|amortizator|uplotnitel|fiksator|kronshteyn|kronshtein|zamok|zamk|klyuch|shayb|shaib|bolt|vint|gayk|gaik|datchik|lamp|predohranitel|predokhranitel|rezistor|kondensator|razyom|razem|razyem)/';

    private const ADJ = '/(yy|iy|oy|aya|yaya|oe|ee|ye|ie|ogo|ego|omu|emu|uyu|yuyu|yh|ih|ym|im|ykh|ikh)$/';

    private const NEUTRAL = '/^(komplekt|kompl|nabor)/';

    /** Бренды и заводы по-русски («Отис», «ЩЛЗ») — не главное слово названия. */
    private const BRAND = '/^(otis|kone|shindler|schindler|tissen|tissenkrupp|kleeman|sigma|fermator|mitsubisi|hyunday|hyundai|orona|vittur|liftmash|mogilevliftmash|schlz|shlz|mlz|kmz|karachar|evrolift|sodimas|siemens|simens)/';

    /** @return array<int,string> слова текста в латинице, в нижнем регистре */
    public static function words(string $text): array
    {
        $latin = Str::ascii(mb_strtolower($text), 'ru');

        return array_values(array_filter(preg_split('/[^a-z0-9]+/', $latin) ?: [], fn ($w) => $w !== ''));
    }

    /** @return array<int,array{0:string,1:bool}> слова в латинице + «слово было русским» */
    public static function flagged(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [] as $piece) {
            if ($piece === '') {
                continue;
            }
            $cyr = (bool) preg_match('/\p{Cyrillic}/u', $piece);
            foreach (preg_split('/[^a-z0-9]+/', Str::ascii($piece, 'ru')) ?: [] as $w) {
                if ($w !== '') {
                    $out[] = [$w, $cyr];
                }
            }
        }

        return $out;
    }

    /** Предмет страницы: заголовок, без него — последний осмысленный кусок адреса (слаг). */
    public static function subjectOf(?string $title, string $url): string
    {
        $title = trim((string) $title);
        if ($title !== '') {
            return $title;
        }
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $parts = array_values(array_filter(explode('/', $path), fn ($p) => $p !== ''));
        $slug = (string) end($parts);
        $slug = (string) preg_replace('/\.(html?|php|aspx?)$/i', '', $slug);

        // Слаг без слов («RR3080», «36035») — предмет неизвестен.
        return preg_match('/\p{L}{4,}/u', $slug) ? str_replace(['-', '_'], ' ', $slug) : '';
    }

    /** null — не деталь (или не судим); иначе — короткое пояснение. */
    public static function partOf(string $ourName, string $text): ?string
    {
        $oursF = self::flagged($ourName);
        $ours = array_column($oursF, 0);
        $page = array_slice(self::words($text), 0, 12);
        if ($ours === [] || $page === [] || preg_match(self::NEUTRAL, $ours[0])) {
            return null;
        }
        $oi = self::head($oursF);
        if ($oi === null) {
            return null;
        }
        $ourHead = $ours[$oi];
        $ourHeadStem = self::stem($ourHead);
        $oursSet = array_flip($ours);

        // Страница про деталь: явная деталь, а за ней (через «для», числа, прилагательные) — наше главное слово в другой форме.
        foreach (array_slice($page, 0, 6) as $k => $w) {
            if (!preg_match(self::PART, $w) || isset($oursSet[$w]) || str_starts_with($w, $ourHeadStem) || str_starts_with($ourHead, self::stem($w))) {
                continue;
            }
            foreach (array_slice($page, $k + 1, 3) as $t) {
                if (preg_match('/\d/', $t) || strlen($t) < 3 || in_array($t, ['dlya', 'dlia'], true) || preg_match(self::ADJ, $t)) {
                    continue;
                }
                if ($t !== $ourHead && str_starts_with($t, $ourHeadStem)) {
                    return "{$w} {$t}";
                }
                break;
            }
        }
        // Наш товар — деталь, а на странице целое «с» ним: «bashmak s vkladyshem» при нашем «vkladysh bashmaka».
        if (preg_match(self::PART, $ourHead)) {
            foreach ($page as $k => $w) {
                if (!in_array($w, ['s', 'so'], true) || !isset($page[$k + 1]) || !str_starts_with($page[$k + 1], $ourHeadStem)) {
                    continue;
                }
                foreach (array_slice($ours, $oi + 1, 3) as $o) {
                    if (strlen($o) < 4 || preg_match(self::ADJ, $o) || preg_match('/\d/', $o)) {
                        continue;
                    }
                    foreach (array_slice($page, 0, $k) as $p) {
                        if ($p !== $o && str_starts_with($p, self::stem($o))) {
                            return "{$p} s {$page[$k + 1]}";
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Позиции группы (один товар — несколько позиций клиентов), от которых страницу надо скрыть, потому что она ближе к
     * другой. Делим страницу только между по-настоящему разными позициями: разное главное слово («вкладыш» / «башмак»),
     * разная сторона (левая / правая) или у каждой свой размер (L=100 / L=150). Одинаковые по сути позиции разных
     * клиентов («Башмак … комплект 4 шт» и «Башмак … противовеса T=16мм») видят одни и те же страницы.
     *
     * @param array<int|string,string> $names id позиции => название
     * @param array<int|string,int> $programs id позиции => программа: «заметно ближе» (разрыв 2 балла) делит только
     *        позиции одной программы — у разных клиентов это обычно одно изделие под разными названиями
     * @return array<int|string,int|string> id скрытой позиции => id позиции, которой страница отдана
     */
    public static function closer(array $names, string $subject, array $programs = []): array
    {
        if (count($names) < 2) {
            return [];
        }
        $page = self::words($subject);
        $f = [];
        foreach ($names as $id => $name) {
            $wf = self::flagged($name);
            $ws = array_column($wf, 0);
            $hi = self::head($wf);
            $f[$id] = ['head' => $hi !== null ? substr($ws[$hi], 0, 5) : null, 'side' => self::side($ws), 'nums' => self::numbers($ws),
                'stems' => self::stems($ws)];
        }
        // По-настоящему разные: одна — деталь другой (вкладыш / башмак в сборе), разные стороны, у каждой свой размер.
        // Разные главные слова сами по себе — нет: «LOP2 (ПКВ) … панель» и «LOP 2 кнопки … панель» — одно изделие.
        $differ = function ($a, $b) use ($f, $names): bool {
            [$x, $y] = [$f[$a], $f[$b]];
            if (self::partOf((string) $names[$a], (string) $names[$b]) !== null || self::partOf((string) $names[$b], (string) $names[$a]) !== null) {
                return true;
            }
            if ($x['side'] !== null && $y['side'] !== null && $x['side'] !== $y['side']) {
                return true;
            }

            return array_diff($x['nums'], $y['nums']) !== [] && array_diff($y['nums'], $x['nums']) !== [];
        };
        $pageSide = self::side($page);
        $pageNums = self::numbers($page);
        $pageStems = array_flip(self::stems($page));
        // Чьё главное слово в предмете страницы стоит раньше: +3, у прочих найденное — +1.
        $headPos = [];
        foreach ($f as $id => $x) {
            foreach (array_slice($page, 0, 8) as $k => $w) {
                if ($x['head'] !== null && str_starts_with($w, $x['head'])) {
                    $headPos[$id] = $k;
                    break;
                }
            }
        }
        $firstHead = $headPos !== [] ? min($headPos) : null;
        $score = [];
        foreach ($f as $id => $x) {
            $s = isset($headPos[$id]) ? ($headPos[$id] === $firstHead ? 3 : 1) : 0;
            // Отличительные слова позиции (нет у остальных), найденные на странице: «войлочный», «в сборе».
            $others = [];
            foreach ($f as $oid => $y) {
                if ($oid !== $id) {
                    $others += array_flip($y['stems']);
                }
            }
            foreach ($x['stems'] as $st) {
                if (!isset($others[$st]) && isset($pageStems[$st])) {
                    $s++;
                }
            }
            if ($x['side'] !== null && $pageSide !== null) {
                $s += $x['side'] === $pageSide ? 5 : -5;
            }
            $s += count(array_intersect($x['nums'], $pageNums));
            $score[$id] = $s;
        }
        arsort($score);
        $best = array_key_first($score);
        $hide = [];
        foreach ($score as $id => $s) {
            // Разные позиции — ближайшей; похожие — только если страница заметно ближе к одной (на 2 балла).
            $sameProgram = !isset($programs[$id], $programs[$best]) || $programs[$id] === $programs[$best];
            if ($id !== $best && $s < $score[$best] && ($differ($best, $id) || ($sameProgram && $score[$best] - $s >= 2))) {
                $hide[$id] = $best;
            }
        }

        return $hide;
    }

    private static function side(array $ws): ?string
    {
        foreach ($ws as $w) {
            if (preg_match('/^(prav|right)/', $w)) {
                return 'r';
            }
            if (preg_match('/^(lev|left)/', $w)) {
                return 'l';
            }
        }

        return null;
    }

    /** @return array<int,string> числа названия (размеры, длины): «L=80», «80мм» → 80 */
    private static function numbers(array $ws): array
    {
        $out = [];
        foreach ($ws as $w) {
            // «50x14x13mm», «50kh14kh13mm» — несколько размеров в одном слове.
            foreach (preg_split('/(?<=\d)(?:x|kh)(?=\d)/', $w) ?: [] as $piece) {
                if (preg_match('/^[a-z]{0,2}(\d{2,4})(mm|sm|m)?$/', $piece, $m)) {
                    $out[$m[1]] = true;
                }
            }
        }

        return array_map('strval', array_keys($out));
    }
    /** @param array<int,array{0:string,1:bool}> $wf слова с пометкой «русское» — главное слово только русское */
    private static function head(array $wf): ?int
    {
        foreach (array_slice($wf, 0, 6, true) as $i => [$w, $cyr]) {
            // После предлога — не главное слово («в сборе», «с вкладышем», «для привода»).
            if ($i > 0 && in_array($wf[$i - 1][0], ['v', 'vo', 's', 'so', 'na', 'dlya', 'bez', 'iz', 'po', 'pod', 'k', 'ot'], true)) {
                continue;
            }
            if ($cyr && preg_match('/^[a-z]{4,}$/', $w) && !preg_match(self::ADJ, $w) && !preg_match(self::NEUTRAL, $w) && !preg_match(self::BRAND, $w)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Состав, заявленный в названии позиции: «Отводка ПД Varidor 30 … в комплекте c замком и ответной частью» →
     * [«замком», «ответной частью»] (M003712, 08.12.2026, решение владельца). Только явные маркеры комплектации
     * («в комплекте с», «в сборе с», «комплект с», «с … в комплекте»): «с подсветкой» — свойство, а не состав.
     *
     * @return array<int,string>
     */
    public static function kitParts(string $ourName): array
    {
        $n = mb_strtolower($ourName);
        $tails = [];
        if (preg_match_all('/(?:в\s+(?:комплекте|сборе)(?:\s+поставки)?|комплектом?)\s+[сc][оo]?\s+([^()\[\];]+)/u', $n, $m)) {
            $tails = $m[1];
        }
        if (preg_match_all('/(?:^|\s)[сc][оo]?\s+([^()\[\];,]+?)\s+в\s+комплекте/u', $n, $m)) {
            $tails = array_merge($tails, $m[1]);
        }
        $out = [];
        foreach ($tails as $tail) {
            $tail = preg_split('/\s(?:для|на|под|к|от|по)\s|\s[-–—]\s/u', $tail)[0];
            foreach (preg_split('/,|\s(?:и|или)\s|\+|\//u', $tail) ?: [] as $part) {
                $part = trim($part, " \t.");
                if (self::kitWords($part) !== []) {
                    $out[] = $part;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Сопоставление без артикула: всё, что название позиции перечисляет в комплекте, должно быть на странице. Отводка
     * Varidor 30 без замка и ответной части — другой товар, хоть название и похоже.
     *
     * @return string|null первая часть комплекта, которой на странице нет
     */
    public static function kitMissing(string $ourName, string $pageText): ?string
    {
        $parts = self::kitParts($ourName);
        if ($parts === []) {
            return null;
        }
        $page = [];
        foreach (self::words($pageText) as $w) {
            if (strlen($w) >= 4) {
                $page[self::skeleton($w)] = true;
            }
        }
        foreach ($parts as $part) {
            foreach (self::kitWords($part) as $w) {
                if (!isset($page[self::skeleton($w)])) {
                    return $part;
                }
            }
        }

        return null;
    }

    /** @return array<int,string> значимые русские слова части комплекта (в латинице) */
    private static function kitWords(string $part): array
    {
        $out = [];
        foreach (self::flagged($part) as [$w, $cyr]) {
            if ($cyr && strlen($w) >= 4 && !preg_match(self::NEUTRAL, $w) && !preg_match('/^(sbor|postav|sht)/', $w)) {
                $out[] = $w;
            }
        }

        return $out;
    }

    /** Первая буква и две следующие согласные: «замком» и «замок», «частью» и «часть» сходятся. */
    private static function skeleton(string $w): string
    {
        return substr($w[0] . preg_replace('/[aeiouy]/', '', substr($w, 1)), 0, 3);
    }

    /** @return array<int,string> основы слов (5 букв) для сравнения названий */
    private static function stems(array $ws): array
    {
        $out = [];
        foreach ($ws as $w) {
            if (preg_match('/^[a-z]{3,}$/', $w) && !preg_match(self::NEUTRAL, $w) && !in_array($w, ['dlya', 'dlia', 'tip', 'type', 'otis', 'kone', 'schindler'], true)) {
                $out[substr($w, 0, 5)] = true;
            }
        }

        return array_keys($out);
    }

    private static function stem(string $w): string
    {
        return substr($w, 0, max(4, strlen($w) - 2));
    }
}
