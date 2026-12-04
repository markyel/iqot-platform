<?php

namespace Tests\Unit;

use App\Models\ExternalRequest;
use App\Services\Reports\RequestReportData as D;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class RequestReportDataTest extends TestCase
{
    private function offer(int $sid, string $name, float $price, string $cur = 'RUB', ?bool $vat = true, ?int $days = 1): object
    {
        return (object) ['supplier_id' => $sid, 'price_per_unit' => $price, 'currency' => $cur, 'price_includes_vat' => $vat, 'delivery_days' => $days,
            'payment_terms' => null, 'notes' => null,
            'supplier' => (object) ['name' => $name, 'contact_person' => null, 'phone' => '+7', 'email' => 'a@b.ru', 'website' => 'https://www.' . idn_to_ascii('пример.com', IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) . '/']];
    }

    private function request(array $items): ExternalRequest
    {
        $r = new ExternalRequest();
        $r->forceFill(['request_number' => 'REQ-1', 'status' => 'responses_received']);
        $r->setRelation('items', new Collection(array_map(fn ($i) => (object) $i, $items)));

        return $r;
    }

    public function test_fx_sorted_by_rub_and_no_rate_last(): void
    {
        $r = $this->request([[
            'position_number' => 1, 'name' => 'Ролик', 'brand' => 'Otis', 'article' => 'FAA', 'quantity' => 12, 'unit' => 'шт',
            'offers' => new Collection([
                $this->offer(1, 'Дорогой', 1300, 'RUB', true),
                $this->offer(2, 'Евро', 12.4, 'EUR', true),     // 12,4 × 99 = 1 227,6 ₽ — лучшая
                $this->offer(3, 'Юани', 50, 'CNY', false),       // курса нет — в конец, не лучшая
                $this->offer(4, 'Без НДС', 1250, 'RUB', false),
            ]),
        ]]);
        $d = D::build($r, 'Аноним', new \DateTime(), 91, ['EUR' => 99.0], null);
        $p = $d['positions'][0];

        $this->assertSame(['Евро', 'Без НДС', 'Дорогой', 'Юани'], array_column($p['offers'], 'sup'));
        $this->assertTrue($p['offers'][0]['win']);
        $this->assertNull($p['offers'][3]['rub']);
        $this->assertEqualsWithDelta(1227.6, $p['min'], 0.01);
        $this->assertEqualsWithDelta(1227.6 * 12, $d['t']['best'], 0.01);
        $this->assertSame(1, $d['t']['fxBest']);
        $this->assertTrue($d['single']);
        $this->assertSame('12,40' . D::NB . 'EUR × 99,00' . D::NB . '₽', D::fxLine($p['offers'][0]));
        $this->assertSame('пример.com', $p['offers'][0]['site']);
    }

    public function test_money_format(): void
    {
        $this->assertSame('1' . D::NB . '040' . D::NB . '₽', D::money(1040));
        $this->assertSame('651,12' . D::NB . '₽', D::money(651.12));
        $this->assertSame('—', D::money(null));
        $this->assertSame('предложения', D::plural(3, 'предложение', 'предложения', 'предложений'));
    }
}
