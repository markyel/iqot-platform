<?php

namespace App\Support;

/**
 * Порядок предложений по позиции — по СУММЕ К ОПЛАТЕ (решение владельца 09.12.2026): стоимость закупки, покрывающей
 * запрошенное количество (целые упаковки / минимальная партия — total_price больше цены × количество), иначе
 * цена × количество. Болт 20 шт: «упаковка 100 шт за 1 430 ₽» (14,30 ₽/шт) уступает 15 ₽/шт × 20 = 300 ₽.
 */
final class OfferOrder
{
    /** Сумма к оплате одного предложения (в валюте предложения). */
    public static function payable(?float $pricePerUnit, ?float $totalPrice, ?float $qty): ?float
    {
        if (!$pricePerUnit || $pricePerUnit <= 0) {
            return $totalPrice && $totalPrice > 0 ? $totalPrice : null;
        }
        $q = $qty && $qty > 0 ? $qty : 1.0;
        $sum = $pricePerUnit * $q;

        return $totalPrice && $totalPrice > $sum * 1.01 ? $totalPrice : $sum;
    }

    /** ORDER BY для запросов к request_item_responses (не рубли — в конце, как раньше). */
    public static function sql(string $table = 'request_item_responses'): string
    {
        $qty = "COALESCE((SELECT NULLIF(q.quantity, 0) FROM request_items q WHERE q.id = {$table}.request_item_id), 1)";

        return "CASE WHEN {$table}.currency = 'RUB' OR {$table}.currency IS NULL THEN 1 ELSE 100 END * "
            . "CASE WHEN {$table}.total_price > {$table}.price_per_unit * {$qty} * 1.01 THEN {$table}.total_price "
            . "ELSE {$table}.price_per_unit * {$qty} END";
    }
}
