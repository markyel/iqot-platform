<?php

namespace App\Services\Generate;

use Illuminate\Support\Facades\DB;

/**
 * Поставщики из нашей базы, на чьём сайте поиск нашёл позицию заявки (25.12.2026, решение владельца): пишем им по этой
 * позиции, даже если они не привязаны к её типу или области (привязки ставились по другим заявкам, чаще — лифтовым).
 * Не берём: выключенных, на паузе, с запретом адреса; отказавшихся от этого типа или области; чей сайт проверка под
 * этот тип признала неподходящим; компанию, которая по позиции уже в подборе или опрошена (тот же сайт или адрес).
 */
class SiteSuppliers
{
    private const CONN = 'reports';

    /** @var array<string,array<int,int>>|null домен сайта или почты => поставщики */
    private ?array $byHost = null;

    /** @var array<int,string> поставщик => адрес */
    private array $emails = [];

    /**
     * @param array<int,array{product_type_id:?int,domain_id:?int}> $items позиция => тип и область
     * @param array<int,array<int,string>> $hosts позиция => найденные сайты (кроме отклонённых проверкой)
     * @param array<int,array<int,int>> $have позиция => поставщики, которые уже в подборе или опрошены
     * @return array<int,array<int,string>> позиция => [поставщик => адрес]
     */
    public function forItems(array $items, array $hosts, array $have): array
    {
        $cands = [];
        foreach ($items as $iid => $_) {
            $cands[$iid] = $this->candidates($hosts[$iid] ?? [], $have[$iid] ?? []);
        }
        $ids = array_values(array_unique(array_merge([], ...array_map(fn ($g) => array_merge([], ...$g), array_values($cands)))));
        if ($ids === []) {
            return [];
        }
        $ok = array_flip((new CampaignSupplierSelector())->mailable($ids));
        [$noType, $noDomain] = $this->refused($ids);

        $out = [];
        foreach ($cands as $iid => $groups) {
            $taken = [];
            foreach ($groups as $group) {
                foreach ($group as $sid) {
                    $email = $this->emails[$sid] ?? '';
                    if (!isset($ok[$sid]) || $email === '' || isset($taken[$email])
                        || isset($noType[$sid . '|' . $items[$iid]['product_type_id']]) || isset($noDomain[$sid . '|' . $items[$iid]['domain_id']])) {
                        continue;
                    }
                    $out[$iid][$sid] = $email;
                    $taken[$email] = true;
                    break; // один сайт — одно письмо, даже если компания заведена несколькими записями
                }
            }
        }

        return $out;
    }

    /** Поставщики с этим сайтом (или его основным доменом). @return array<int,int> */
    public function byHost(string $host): array
    {
        $this->load();
        $parts = explode('.', $host);

        return $this->byHost[$host] ?? $this->byHost[implode('.', array_slice($parts, -2))] ?? [];
    }

    /**
     * Отказавшиеся от типа / области (по ответам или исключённые вручную).
     *
     * @param array<int,int> $ids
     * @return array{0:array<string,bool>,1:array<string,bool>} "поставщик|тип", "поставщик|область"
     */
    public function refused(array $ids): array
    {
        $q = fn (string $table, string $col) => DB::connection(self::CONN)->table($table)->whereIn('supplier_id', $ids)->where('is_included', 0)
            ->where(fn ($w) => $w->where('is_manual', 1)->orWhereIn('source', ['manual', 'response_negative']))
            ->get(['supplier_id', $col])->mapWithKeys(fn ($r) => [$r->supplier_id . '|' . $r->{$col} => true])->all();

        return [$q('supplier_product_types', 'product_type_id'), $q('supplier_domains', 'domain_id')];
    }

    /**
     * @param array<int,string> $hosts
     * @param array<int,int> $have
     * @return array<int,array<int,int>> по группе поставщиков на сайт
     */
    private function candidates(array $hosts, array $have): array
    {
        $this->load();
        $haveIds = array_flip($have);
        $haveEmails = array_flip(array_filter(array_map(fn ($sid) => $this->emails[$sid] ?? '', $have)));
        $out = [];
        foreach (array_unique($hosts) as $host) {
            $ids = $this->byHost($host);
            foreach ($ids as $sid) {
                if (isset($haveIds[$sid]) || isset($haveEmails[$this->emails[$sid] ?? '-'])) {
                    continue 2;
                }
            }
            if ($ids !== []) {
                $out[] = $ids;
            }
        }

        return $out;
    }

    private function load(): void
    {
        if ($this->byHost !== null) {
            return;
        }
        $this->index(DB::connection(self::CONN)->table('suppliers')->orderBy('id')->get(['id', 'website', 'email']));
    }

    /** @param iterable<object> $suppliers */
    public function index(iterable $suppliers): void
    {
        $this->byHost = [];
        foreach ($suppliers as $s) {
            $sid = (int) $s->id;
            $this->emails[$sid] = mb_strtolower(trim((string) $s->email));
            $hosts = [];
            if ($s->website) {
                $url = (string) $s->website;
                $hosts[] = (string) (parse_url(str_contains($url, '://') ? $url : 'http://' . $url, PHP_URL_HOST) ?: '');
            }
            $mail = (string) substr((string) strrchr($this->emails[$sid], '@'), 1);
            if ($mail !== '' && !SupplierTargetingService::isFreeMailHost($mail)) {
                $hosts[] = $mail;
            }
            foreach (array_unique(array_map(fn ($h) => (string) preg_replace('/^www\./', '', mb_strtolower(trim($h))), $hosts)) as $h) {
                if ($h !== '' && !SupplierTargetingService::isFreeMailHost($h)) {
                    $this->byHost[$h][] = $sid;
                }
            }
        }
    }
}
