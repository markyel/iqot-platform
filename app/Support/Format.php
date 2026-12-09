<?php

namespace App\Support;

/** Форматирование чисел для страниц (09.12.2026: «20.000 шт» читалось как двадцать тысяч). */
final class Format
{
    /** Количество: без лишних нулей, десятичная запятая, пробел между разрядами — 20, 2,5, 1 500. */
    public static function qty(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        if (!is_numeric($v)) {
            return (string) $v;
        }
        $s = number_format((float) $v, 3, ',', ' ');

        return rtrim(rtrim($s, '0'), ',');
    }
}
