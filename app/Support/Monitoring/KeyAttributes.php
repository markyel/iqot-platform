<?php

namespace App\Support\Monitoring;

/**
 * Ключевые признаки товара из его наименования: сторона, исполнение, типоразмер, номер этажа, модель/серия,
 * бренд… — то, при расхождении чего на странице поставщика это уже другой вариант детали.
 * Признаки выделяет ИИ один раз на товар (KeyAttributeExtractor), здесь — нормализация и проверка без ИИ.
 *
 * Формат признака: {key, value, kind, match: [написания того же значения], conflict: [написания
 * взаимоисключающих значений]}. conflict заполняется только для перечислимых признаков (правая/левая,
 * механическая/электрическая, вверх/вниз); числа и бренды проверяет модель при чтении страницы.
 */
final class KeyAttributes
{
    public const KINDS = ['side', 'variant', 'size', 'number', 'model', 'brand', 'electrical', 'other'];

    /**
     * @param mixed $raw ответ ИИ (attrs)
     * @return array<int,array{key:string,value:string,kind:string,match:array<int,string>,conflict:array<int,string>}>
     */
    public static function normalize(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $a) {
            if (!is_array($a)) {
                continue;
            }
            $key = trim((string) ($a['key'] ?? ''));
            $value = trim((string) ($a['value'] ?? ''));
            if ($key === '' || $value === '') {
                continue;
            }
            $kind = in_array($a['kind'] ?? null, self::KINDS, true) ? $a['kind'] : 'other';
            $match = self::terms(array_merge([$value], (array) ($a['match'] ?? [])));
            $conflict = array_values(array_diff(self::terms((array) ($a['conflict'] ?? [])), $match));
            $out[] = ['key' => mb_substr($key, 0, 60), 'value' => mb_substr($value, 0, 120), 'kind' => $kind,
                'match' => $match, 'conflict' => $conflict];
            if (count($out) >= 8) {
                break;
            }
        }

        return $out;
    }

    /**
     * Признак, явно противоречащий тексту: есть написание взаимоисключающего значения и нет ни одного
     * написания нашего. Текст — адрес и заголовок карточки, цитаты модели (не всё окно страницы: там
     * бывают соседние товары «Отводка левая» рядом с нашей правой).
     *
     * @param array<int,array<string,mixed>> $attrs
     * @return string|null «сторона: левая» — что расходится
     */
    public static function conflictIn(array $attrs, string $text): ?string
    {
        if ($attrs === [] || trim($text) === '') {
            return null;
        }
        $words = self::stems($text);
        if ($words === []) {
            return null;
        }
        $hay = ' ' . implode(' ', $words) . ' ';
        foreach ($attrs as $a) {
            $conflict = (array) ($a['conflict'] ?? []);
            if ($conflict === []) {
                continue;
            }
            $hit = null;
            foreach ($conflict as $t) {
                if (self::contains($hay, (string) $t)) {
                    $hit = (string) $t;
                    break;
                }
            }
            if ($hit === null) {
                continue;
            }
            foreach ((array) ($a['match'] ?? []) as $t) {
                if (self::contains($hay, (string) $t)) {
                    continue 2; // на странице названы оба варианта («левая/правая») — не противоречие
                }
            }

            return ($a['key'] ?? '?') . ': ' . $hit;
        }

        return null;
    }

    /**
     * Модель/обозначение из наименования (kind model|number), которых НЕТ в тексте: «модель: KD-10».
     * Для страниц без нашего артикула: опознанный моделью товар обязан называть нашу модель (M01525, 23.10.2026:
     * «Плата тормоза эскалатора KLEEMANN» и «Плата LISA 10-X» за «Плату KD-10 6A»). Кириллица-двойники латиницы
     * («КД-10») сравниваются как латиница.
     *
     * @param array<int,array<string,mixed>> $attrs
     */
    public static function missingModel(array $attrs, string $text): ?string
    {
        $latin = fn (string $t) => mb_strtolower(ArticleNormalizer::homoglyphsToLatin(mb_strtoupper($t)));
        $hay = ' ' . implode(' ', self::stems($latin($text))) . ' ';
        // «QKS 9» и «QKS9», «KD-10» и «KD10» — одна модель: сравниваем и без пробелов.
        $compact = str_replace(' ', '', $hay);
        foreach ($attrs as $a) {
            if (($a['kind'] ?? null) !== 'model') {
                continue;
            }
            $terms = self::modelTerms($a);
            if ($terms === []) {
                continue;
            }
            foreach ($terms as $t) {
                $st = self::stems($latin($t));
                if (self::contains($hay, $latin($t)) || ($st !== [] && mb_strlen($c = implode('', $st)) >= 3 && str_contains($compact, $c))) {
                    continue 2;
                }
            }

            return ($a['key'] ?? '?') . ': ' . ($a['value'] ?? '');
        }

        return null;
    }

    /**
     * Написания модели и её значимые части: составные «506NCE/606NCT», «Pegnen T82/T812», «Отис 2000 и GEN2»
     * считаются названными по любой части с цифрой или латиницей от 3 букв (бренд из частей не берём —
     * он есть почти на любой странице поставщика).
     *
     * @param array<string,mixed> $attr
     * @return array<int,string>
     */
    private static function modelTerms(array $attr): array
    {
        $out = [];
        foreach (array_merge([(string) ($attr['value'] ?? '')], (array) ($attr['match'] ?? [])) as $t) {
            $t = trim(mb_strtolower((string) $t));
            if ($t === '') {
                continue;
            }
            $out[$t] = true;
            foreach (preg_split('~\s*(?:/|,|;|\+|\s+и\s+|\s+or\s+|\s+)\s*~u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (preg_match('/\d/u', $part) || preg_match('/^[a-z][a-z\-]{2,}$/u', $part)) {
                    $out[$part] = true;
                }
                // «FMB130-LS-4A» → «FMB130»: часть через дефис с буквами и цифрами (не «10» из «KD-10»).
                foreach (explode('-', $part) as $sub) {
                    if (mb_strlen($sub) >= 4 && preg_match('/\d/u', $sub) && preg_match('/\p{L}/u', $sub)) {
                        $out[$sub] = true;
                    }
                }
            }
        }
        foreach (self::BRANDISH as $b) {
            unset($out[$b]);
        }
        // Модель, которая на деле марка («модель: Sigma»), — не требование.
        if (in_array(mb_strtolower(trim((string) ($attr['value'] ?? ''))), self::BRANDISH, true)) {
            return [];
        }

        return array_keys($out);
    }

    /** Марки, которые модель «называет» в составном значении («Отис 2000») — сами по себе не модель. */
    private const BRANDISH = ['otis', 'kone', 'schindler', 'thyssen', 'thyssenkrupp', 'tke', 'mitsubishi', 'hyundai', 'sigma',
        'kleemann', 'orona', 'fermator', 'sematic', 'wittur', 'fuji', 'hitachi', 'toshiba', 'lg', 'sjec', 'blt', 'canny', 'xizi',
        'отис', 'коне', 'шиндлер', 'тиссен', 'тиссенкрупп', 'сигма', 'клееманн', 'климанн', 'мицубиси', 'хендай', 'хюндай', 'орона',
        'фермато', 'фуджи', 'хитачи', 'тошиба'];

    /**
     * Значение со страницы — это наше значение признака: есть написание из match и нет из conflict.
     *
     * @param array<int,array<string,mixed>> $attrs
     */
    /**
     * Только признаки, названные в наименовании клиента (значение или его вариант есть в тексте). Модель извлечения
     * дописывает «знания» (23.11.2026, Qwen: «Блок контроля фаз (БКФ)» → бренд «Электро-Импульс», модель «БКФ6000»;
     * плата BUS DRIVER для LISA → бренд «Schneider»), и страницы с верным ЩЛЗ/KLEEMANN снимались как чужой товар.
     *
     * @param array<int,array<string,mixed>> $attrs
     * @return array<int,array<string,mixed>>
     */
    public static function grounded(array $attrs, string $text): array
    {
        $words = self::stems($text);
        if ($attrs === [] || $words === []) {
            return [];
        }
        $hay = ' ' . implode(' ', $words) . ' ';

        return array_values(array_filter($attrs, function ($a) use ($hay) {
            foreach (array_merge([(string) ($a['value'] ?? '')], (array) ($a['match'] ?? [])) as $t) {
                if (trim((string) $t) !== '' && self::contains($hay, (string) $t)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Число признака и число со страницы различаются не больше чем на $tolerance (округление: 39,5 мм ↔ D=40,
     * 220 В ↔ 230 В, 79 ↔ 80 мм) — не противоречие.
     *
     * @param array<int,array<string,mixed>> $attrs
     */
    public static function numericClose(array $attrs, string $key, string $pageValue, float $tolerance = 0.05): bool
    {
        $num = function (string $s): ?float {
            return preg_match('/(\d+(?:[.,]\d+)?)/u', $s, $m) ? (float) str_replace(',', '.', $m[1]) : null;
        };
        $k = mb_strtolower(trim($key));
        $theirs = $num($pageValue);
        if ($theirs === null || $theirs <= 0) {
            return false;
        }
        foreach ($attrs as $a) {
            if (mb_strtolower((string) ($a['key'] ?? '')) !== $k) {
                continue;
            }
            $ours = $num((string) ($a['value'] ?? ''));
            if ($ours !== null && $ours > 0 && abs($ours - $theirs) / max($ours, $theirs) <= $tolerance) {
                return true;
            }
        }

        return false;
    }

    /** Марки лифтов (латиницей, Str::ascii). */
    private const LIFT_BRANDS = '/\b(otis|kone|schindler|shindler|thyssen\w*|tissen\w*|kleemann?|mitsubishi|mitsubisi|hyundai|hyunday|orona|sigma|lg|blt|xizi|sjec|canny|fujitec|toshiba|hitachi|schlz|shchlz|shlz|mlz|mogilev\w*|kmz|karachar\w*)\b/';

    /** Производители узлов (двери, приводы, замки, посты), чьи детали стоят на лифтах разных марок. */
    private const PART_MAKERS = '/\b(fermator|henri|peignen|wittur|vittur|selcom|selkom|sematic|sematik|schaefer|shefer|dictator|macpuarsa|aybey|arkel|genemek|eshine|monarch|kollmorgen|heidenhain|ziehl|dmc|prisma|tecnolama|wecan)\b/';

    /**
     * Наш бренд — производитель узла, на странице — марка лифта: не противоречие. Fermator ставится на Schindler, и
     * сайты пишут то производителя двери, то марку лифта (M003712, 08.12.2026, решение владельца). Обратное (нам нужна
     * деталь Otis, на странице Fermator/BLT — M02384), две марки лифтов или два производителя — расхождение.
     */
    public static function compatibleBrands(array $attrs, string $key, string $pageValue, string $evidence): bool
    {
        // Только когда товар опознан моделью («Varidor 30» на странице): «Индикатор направления движения [Macpuarsa]»
        // без модели совпал бы с индикатором любой марки.
        $hasModel = array_filter($attrs, fn ($a) => ($a['kind'] ?? null) === 'model' && self::modelTerms($a) !== []) !== [];
        if (!$hasModel || self::missingModel($attrs, $evidence) !== null) {
            return false;
        }
        $k = mb_strtolower(trim($key));
        $lat = fn (string $s): string => \Illuminate\Support\Str::ascii(mb_strtolower($s), 'ru');
        $page = $lat($pageValue);
        foreach ($attrs as $a) {
            if (mb_strtolower((string) ($a['key'] ?? '')) !== $k || ($a['kind'] ?? '') !== 'brand') {
                continue;
            }
            $ours = $lat((string) ($a['value'] ?? '') . ' ' . implode(' ', (array) ($a['match'] ?? [])));
            $ourMaker = (bool) preg_match(self::PART_MAKERS, $ours);
            $ourLift = (bool) preg_match(self::LIFT_BRANDS, $ours);
            $pageMaker = (bool) preg_match(self::PART_MAKERS, $page);
            $pageLift = (bool) preg_match(self::LIFT_BRANDS, $page);
            if ($ourMaker && !$ourLift && $pageLift && !$pageMaker) {
                return true;
            }
        }

        return false;
    }

    public static function sameValue(array $attrs, string $key, string $pageValue): bool
    {
        $k = mb_strtolower(trim($key));
        foreach ($attrs as $a) {
            if (mb_strtolower((string) ($a['key'] ?? '')) !== $k) {
                continue;
            }
            $hay = ' ' . implode(' ', self::stems($pageValue)) . ' ';
            foreach ((array) ($a['conflict'] ?? []) as $t) {
                if (self::contains($hay, (string) $t)) {
                    return false;
                }
            }
            foreach ((array) ($a['match'] ?? []) as $t) {
                if (self::contains($hay, (string) $t)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Строки признаков для промпта извлечения цены. @param array<int,array<string,mixed>> $attrs */
    public static function promptLines(array $attrs): string
    {
        return implode("\n", array_map(fn ($a) => '- ' . ($a['key'] ?? '') . ': ' . ($a['value'] ?? ''), $attrs));
    }

    /** @param array<int,mixed> $list @return array<int,string> */
    private static function terms(array $list): array
    {
        $out = [];
        foreach ($list as $t) {
            $t = trim(mb_strtolower(str_replace('ё', 'е', (string) $t)));
            // Однобуквенные «R»/«L»/«П» ловят что угодно (размер L, «R» в артикуле) — не берём.
            if (mb_strlen(preg_replace('/[^\p{L}\p{N}]+/u', '', $t) ?? '') < 2) {
                continue;
            }
            $out[$t] = true;
        }

        return array_slice(array_keys($out), 0, 16);
    }

    private static function contains(string $hay, string $term): bool
    {
        $stems = self::stems($term);

        return $stems !== [] && str_contains($hay, ' ' . implode(' ', $stems) . ' ');
    }

    /**
     * Слова текста в нижнем регистре с отброшенными окончаниями (правая/правый/правой → «прав»),
     * латиница и числа — как есть.
     *
     * @return array<int,string>
     */
    private static function stems(string $text): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($text));
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(function (string $w) {
            if (!preg_match('/^\p{Cyrillic}+$/u', $w) || mb_strlen($w) < 5) {
                return $w;
            }
            $s = preg_replace('/(ого|его|ому|ему|ая|яя|ый|ий|ой|ое|ее|ые|ие|ую|юю|ым|им|ом|ем|ых|их|а|я|ы|и|о|е|у|ю)$/u', '', $w) ?? $w;

            return mb_strlen($s) >= 3 ? $s : $w;
        }, $parts);
    }
}
