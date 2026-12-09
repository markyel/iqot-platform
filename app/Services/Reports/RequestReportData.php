<?php

namespace App\Services\Reports;

use App\Models\ExternalRequest;

/**
 * Данные PDF-отчёта по заявке (макет 12.2026, одобрен владельцем: дизайн-артефакт «Отчёт по запросу цен»).
 * Все расчёты — здесь, шаблон только выводит. Цены в валюте пересчитываются в рубли по курсу ЦБ РФ
 * (reports.currency_rates, `currency:update-rates`); нет курса — цена в исходной валюте, «курс не задан»,
 * в лучшую цену и суммы не идёт. Лучшая цена и порядок предложений — по рублёвой цене.
 */
class RequestReportData
{
    public const NB = "\u{00A0}";

    private const STATUS_TEXT = [
        'draft' => 'черновик', 'new' => 'новая', 'active' => 'в работе', 'collecting' => 'сбор предложений',
        'queued_for_sending' => 'запросы готовятся', 'emails_sent' => 'запросы отправлены',
        'responses_received' => 'получены ответы поставщиков', 'completed' => 'завершена', 'cancelled' => 'отменена',
    ];

    /**
     * @param array<string,float> $rates код валюты => рублей за 1 единицу
     * @return array<string,mixed>
     */
    public static function build(ExternalRequest $r, string $customerName, \DateTimeInterface $generatedAt, int $askedSuppliers,
        array $rates, ?\DateTimeInterface $ratesDate): array
    {
        $positions = [];
        $tBest = 0.0; $tAvg = 0.0; $offersCnt = 0; $bestVat = 0; $fxBest = 0; $fxUsed = false; $covered = 0;
        $sups = [];
        foreach ($r->items->sortBy('position_number')->values() as $idx => $item) {
            $qty = (float) $item->quantity > 0 ? (float) $item->quantity : 1.0;
            $unit = trim((string) $item->unit) !== '' ? trim((string) $item->unit) : 'шт';
            $offers = [];
            foreach ($item->offers as $o) {
                $cur = strtoupper(trim((string) ($o->currency ?: 'RUB')));
                $cur = $cur === 'RUR' ? 'RUB' : $cur;
                $orig = (float) $o->price_per_unit;
                $rate = $cur === 'RUB' ? 1.0 : ($rates[$cur] ?? null);
                $s = $o->supplier;
                $offers[] = [
                    'supplier_id' => (int) $o->supplier_id,
                    'sup' => (string) ($s->name ?? 'Поставщик'),
                    'contact' => trim((string) ($s->contact_person ?? '')),
                    'phone' => trim((string) ($s->phone ?? '')),
                    'email' => trim((string) ($s->email ?? '')),
                    'site' => self::site((string) ($s->website ?? '')),
                    'cur' => $cur, 'orig' => $orig, 'rate' => $rate,
                    'rub' => $rate !== null ? round($orig * $rate, 2) : null,
                    'fx' => $cur !== 'RUB',
                    'vat' => $o->price_includes_vat === null ? null : (bool) $o->price_includes_vat,
                    'days' => $o->delivery_days ? (int) $o->delivery_days : null,
                    'terms' => trim((string) ($o->payment_terms ?? '')),
                    'note' => trim((string) ($o->notes ?? '')),
                ];
                // Сумма к оплате: закупка, покрывающая количество (упаковка / мин. партия), иначе цена × количество.
                $payable = \App\Support\OfferOrder::payable($orig, (float) ($o->total_price ?? 0), $qty) ?? 0.0;
                $offers[array_key_last($offers)]['sum'] = $rate !== null ? round($payable * $rate, 2) : $payable;
            }
            // Победитель — по сумме к оплате в рублях (решение владельца 09.12.2026); без курса — в конце.
            usort($offers, fn ($a, $b) => [$a['rub'] === null, $a['sum']] <=> [$b['rub'] === null, $b['sum']]);
            $priced = array_values(array_filter($offers, fn ($o) => $o['rub'] !== null));
            $best = $priced[0] ?? null;
            $prices = array_column($priced, 'rub');
            $min = $prices ? min($prices) : null;
            $max = $prices ? max($prices) : null;
            $avg = $prices ? array_sum($prices) / count($prices) : null;
            foreach ($offers as $k => &$o) {
                $o['win'] = $best !== null && $k === 0 && $o['rub'] !== null;
                // Разница — с суммой к оплате победителя.
                $bestSum = $best !== null ? (float) $offers[0]['sum'] : 0.0;
                $o['diff'] = $o['rub'] !== null && $bestSum > 0 ? ($o['win'] ? null : (int) round(100 * ($o['sum'] - $bestSum) / $bestSum)) : null;
                $fxUsed = $fxUsed || ($o['fx'] && $o['rate'] !== null);
                $sup = &$sups[$o['supplier_id']];
                $sup ??= ['name' => $o['sup'], 'contact' => $o['contact'], 'phone' => $o['phone'], 'email' => $o['email'], 'site' => $o['site'],
                    'cnt' => 0, 'won' => [], 'sum' => 0.0, 'fx' => false];
                $sup['cnt']++;
                if ($o['win']) {
                    $sup['won'][] = $idx + 1;
                    $sup['sum'] += $o['sum'];
                    $sup['fx'] = $sup['fx'] || $o['fx'];
                }
                unset($sup);
            }
            unset($o);
            // Лучшее и «лучшее с НДС» — из уже рассчитанных предложений (с суммой и отметками).
            $best = $best !== null ? $offers[0] : null;
            $alt = null;
            if ($best && $best['vat'] !== true) {
                foreach ($offers as $o) {
                    if ($o['rub'] !== null && $o['vat'] === true) { $alt = $o; break; }
                }
            }

            $offersCnt += count($offers);
            if ($best) {
                $covered++;
                $tBest += $offers[0]['sum']; // сумма к оплате победителя (упаковка / мин. партия)
                $tAvg += $avg * $qty;
                $bestVat += $best['vat'] === true ? 1 : 0;
                $fxBest += $best['fx'] ? 1 : 0;
            }
            $positions[] = [
                'n' => $idx + 1, 'name' => (string) $item->name, 'brand' => trim((string) $item->brand), 'article' => trim((string) $item->article),
                'qty' => $qty, 'unit' => $unit, 'offers' => $offers, 'best' => $best, 'alt' => $alt,
                'min' => $min, 'max' => $max, 'avg' => $avg, 'pricedCount' => count($priced),
            ];
        }

        $suppliers = array_values($sups);
        usort($suppliers, fn ($a, $b) => [count($b['won']), $b['cnt'], mb_strtolower($a['name'])] <=> [count($a['won']), $a['cnt'], mb_strtolower($b['name'])]);
        $itemsCnt = count($positions);

        return [
            'number' => (string) $r->request_number,
            'customer' => $customerName,
            'status' => self::STATUS_TEXT[$r->status] ?? (string) $r->status,
            'createdAt' => $r->created_at?->copy()->timezone('Europe/Moscow'),
            'generatedAt' => $generatedAt,
            'asked' => $askedSuppliers,
            'single' => $itemsCnt === 1,
            'positions' => $positions,
            'suppliers' => $suppliers,
            'winners' => array_values(array_filter($suppliers, fn ($s) => $s['won'] !== [])),
            'rest' => array_values(array_filter($suppliers, fn ($s) => $s['won'] === [])),
            'fxUsed' => $fxUsed,
            'ratesDate' => $ratesDate,
            't' => [
                'items' => $itemsCnt, 'covered' => $covered, 'offers' => $offersCnt, 'sups' => count($suppliers),
                'best' => $tBest, 'avg' => $tAvg, 'save' => max(0.0, $tAvg - $tBest),
                'savePct' => $tAvg > 0 ? (int) round(100 * ($tAvg - $tBest) / $tAvg) : 0,
                'bestVat' => $bestVat, 'fxBest' => $fxBest,
            ],
        ];
    }

    /** «1 040 ₽», копейки — только если не нули; неразрывные пробелы. */
    public static function money(?float $v, string $sign = '₽'): string
    {
        if ($v === null) {
            return '—';
        }

        return self::plain($v) . self::NB . $sign;
    }

    public static function plain(float $v): string
    {
        $v = round($v, 2);
        $s = number_format($v, 2, ',', self::NB);

        return str_ends_with($s, ',00') ? substr($s, 0, -3) : $s;
    }

    /** Исходная цена в валюте: «13,50 USD × 90,20 ₽». */
    public static function fxLine(array $o): string
    {
        $orig = number_format($o['orig'], 2, ',', self::NB) . self::NB . $o['cur'];

        return $o['rate'] !== null ? $orig . ' × ' . number_format($o['rate'], 2, ',', self::NB) . self::NB . '₽' : $orig . ' · курс не задан';
    }

    public static function qty(float $q, string $unit): string
    {
        return self::plain($q) . self::NB . $unit;
    }

    public static function days(?int $d): string
    {
        return $d ? $d . self::NB . 'дн.' : '—';
    }

    /** [класс чипа, текст]. */
    public static function vat(?bool $v): array
    {
        return $v === null ? ['vn', 'НДС ?'] : ($v ? ['v1', 'с НДС'] : ['v0', 'без НДС']);
    }

    public static function plural(int $n, string $one, string $few, string $many): string
    {
        $m10 = $n % 10; $m100 = $n % 100;

        return $m10 === 1 && $m100 !== 11 ? $one : ($m10 >= 2 && $m10 <= 4 && ($m100 < 10 || $m100 >= 20) ? $few : $many);
    }

    /** Сайт без схемы и завершающего слэша; punycode — в кириллицу. */
    public static function site(string $url): string
    {
        $u = trim($url);
        if ($u === '') {
            return '';
        }
        $host = parse_url(preg_match('~^https?://~i', $u) ? $u : 'http://' . $u, PHP_URL_HOST) ?: $u;
        $host = preg_replace('/^www\./i', '', (string) $host);
        if (str_contains($host, 'xn--') && function_exists('idn_to_utf8')) {
            $host = idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }

        return $host;
    }
}
