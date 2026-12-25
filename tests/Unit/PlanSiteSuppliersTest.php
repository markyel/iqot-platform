<?php

namespace Tests\Unit;

use App\Services\Generate\DayPlanAssigner;
use App\Services\Generate\ItemSiteLog;
use App\Services\Generate\SiteSuppliers;
use PHPUnit\Framework\TestCase;

/** Решения владельца 25.12.2026: поставщики по сайту, поровну проверок на позицию, позиции анонимной заявки — в одно письмо. */
class PlanSiteSuppliersTest extends TestCase
{
    public function test_site_matches_supplier_by_own_domain_only(): void
    {
        $s = new SiteSuppliers();
        $s->index([
            (object) ['id' => 1, 'website' => 'https://www.etm.ru/', 'email' => 'zakaz@etm.ru'],
            (object) ['id' => 2, 'website' => null, 'email' => 'Info@Sensor.ru'],
            (object) ['id' => 3, 'website' => 'shop.platform.ru', 'email' => 'boss@mail.ru'],
            (object) ['id' => 4, 'website' => 'http://sensor.ru/kontakty', 'email' => 'spb@sensor.ru'],
        ]);
        $this->assertSame([1], $s->byHost('spb.etm.ru'));
        $this->assertSame([2, 4], $s->byHost('sensor.ru'));
        $this->assertSame([3], $s->byHost('shop.platform.ru'));
        $this->assertSame([], $s->byHost('other.platform.ru'), 'чужой магазин на общей площадке');
        $this->assertSame([], $s->byHost('mail.ru'));
    }

    public function test_checks_are_shared_between_positions(): void
    {
        $c = fn (int $item, int $type = 5) => ['item_id' => $item, 'product_type_id' => $type];
        $cands = ['a1' => $c(1), 'a2' => $c(1), 'a3' => $c(1), 'b1' => $c(2), 'b2' => $c(2), 'c1' => $c(3)];
        $this->assertSame(['a1', 'b1', 'c1', 'a2', 'b2', 'a3'], array_keys(ItemSiteLog::fairOrder($cands)));
        $this->assertSame(['a2', 'b1', 'c1', 'a3', 'b2', 'a1'], array_keys(ItemSiteLog::fairOrder($cands, ['a1|5' => true, 'b2|9' => true])));
    }

    /** @return array<int,array<int,int>> поставщик => позиции его письма (по одному письму) */
    private function letters(array $pool, array $recent = [], int $max = 4, int $cap = 13): array
    {
        $positions = $emails = $caps = [];
        foreach ($pool as $item => $sids) {
            $positions[$item] = ['request_id' => 1, 'urgency' => 40.0];
            foreach ($sids as $sid) {
                $emails[$sid] = "s{$sid}@x.ru";
                $caps["s{$sid}@x.ru"] = $cap;
            }
        }
        $plan = (new DayPlanAssigner())->planOneLetterEach($positions, $pool, [], [], $emails, [9 => 100], $caps, $recent, $max);
        $out = [];
        foreach ($plan as $p) {
            $this->assertSame(9, $p['sender_id']);
            $this->assertArrayNotHasKey($p['supplier_id'], $out, 'второе письмо поставщику');
            $ids = $p['item_ids'];
            sort($ids);
            $out[$p['supplier_id']] = $ids;
        }
        ksort($out);

        return $out;
    }

    public function test_anonymous_request_puts_supplier_positions_into_one_letter(): void
    {
        $this->assertSame([1 => [10, 11, 12], 2 => [11], 3 => [12]], $this->letters([10 => [1], 11 => [1, 2], 12 => [1, 3]]));
        $this->assertSame([2 => [11]], $this->letters([10 => [1], 11 => [1, 2]], ['9|s1@x.ru' => true]), 'ящик писал поставщику 1 на неделе');
        $this->assertSame([], $this->letters([10 => [1]], [], 4, 0), 'лимит адресата выбран');
    }

    public function test_positions_with_few_suppliers_go_first(): void
    {
        // Поставщик 1 нужен шести позициям, в письмо входят четыре: первыми — те, кому больше не у кого спросить.
        $rich = range(1, 9);
        $l = $this->letters([10 => $rich, 11 => $rich, 12 => [1], 13 => [1], 14 => [1, 2], 15 => [1, 3]]);
        $this->assertSame([12, 13, 14, 15], $l[1]);
        $this->assertSame([10, 11, 14], $l[2]);
    }
}
