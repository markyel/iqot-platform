<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Курсы ЦБ РФ → reports.currency_rates (04.12.2026; до сбоя курсы обновлял n8n, последнее обновление 27.01.2026).
 * Курс за 1 единицу валюты (Value / Nominal — у тенге, юаня и др. ЦБ даёт курс за 10/100 единиц); updated_at — дата,
 * на которую установлен курс (её показывает PDF-отчёт: «пересчитаны по курсу ЦБ РФ на …»).
 */
class UpdateCurrencyRates extends Command
{
    protected $signature = 'currency:update-rates {--dry-run}';

    protected $description = 'Курсы валют ЦБ РФ → currency_rates (для пересчёта цен поставщиков в рубли)';

    private const URL = 'https://www.cbr.ru/scripts/XML_daily.asp';

    public function handle(): int
    {
        $res = Http::timeout(30)->retry(2, 2000, throw: false)->get(self::URL);
        if (!$res->successful() || $res->body() === '') {
            $this->error('ЦБ РФ не ответил: HTTP ' . $res->status());

            return self::FAILURE;
        }
        $xml = @simplexml_load_string($res->body());
        if ($xml === false || !isset($xml->Valute)) {
            $this->error('Не разобран ответ ЦБ РФ');

            return self::FAILURE;
        }
        $date = \DateTime::createFromFormat('d.m.Y', (string) $xml['Date']);
        $stamp = $date ? $date->format('Y-m-d') . ' 00:00:00' : now()->format('Y-m-d H:i:s');
        $n = 0;
        foreach ($xml->Valute as $v) {
            $code = strtoupper(trim((string) $v->CharCode));
            $nominal = (float) str_replace(',', '.', (string) $v->Nominal);
            $value = (float) str_replace(',', '.', (string) $v->Value);
            if ($code === '' || $nominal <= 0 || $value <= 0) {
                continue;
            }
            $rate = round($value / $nominal, 4);
            $n++;
            if ($this->option('dry-run')) {
                $this->line("{$code} {$rate}");
                continue;
            }
            DB::connection('reports')->table('currency_rates')->updateOrInsert(
                ['currency_code' => $code],
                ['rate_to_rub' => $rate, 'updated_at' => $stamp, 'updated_by' => 'cbr', 'is_active' => 1],
            );
        }
        if (!$this->option('dry-run')) {
            DB::connection('reports')->table('currency_rates')->updateOrInsert(['currency_code' => 'RUB'],
                ['rate_to_rub' => 1, 'updated_at' => $stamp, 'updated_by' => 'cbr', 'is_active' => 1]);
        }
        $this->info("Курсы ЦБ РФ на {$xml['Date']}: {$n} валют" . ($this->option('dry-run') ? ' (dry-run)' : ''));

        return self::SUCCESS;
    }
}
