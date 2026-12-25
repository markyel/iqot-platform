<?php

namespace App\Services\Admin;

use App\Services\AliasExp\AliasBranch;
use App\Services\Generate\CampaignItemGrouper;
use App\Services\Generate\CampaignSupplierSelector;
use App\Services\Generate\PoolBoost;
use App\Services\Generate\PositionCoverage;
use App\Services\Generate\SupplierTargetingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ход заявки по позициям (/manage/manage-requests/{id}, 25.12.2026): сколько поставщиков в подборе, что дал поиск сайтов,
 * сколько писем ушло и что ответили, почему писем нет и что будет дальше. Подбор считается теми же классами, что и план
 * дня (CampaignSupplierSelector, PositionCoverage), поэтому цифры — те, по которым пойдут письма. Только чтение.
 */
class RequestFunnel
{
    private const R = 'reports';

    private const SENT = ['sent', 'opened', 'replied', 'reply_processed', 'in_conversation', 'completed'];

    private const HELD = '2037-01-01 00:00:00';

    /** @return array<string,mixed>|null */
    public function forRequest(int $id): ?array
    {
        $db = DB::connection(self::R);
        $req = $db->table('requests')->where('id', $id)->first();
        if (!$req) {
            return null;
        }
        $items = $db->table('request_items')->where('request_id', $id)->orderBy('position_number')->orderBy('id')->get();
        $ids = $items->pluck('id')->map(fn ($v) => (int) $v)->all();
        if ($ids === []) {
            return ['items' => [], 'totals' => [], 'sender' => null];
        }

        $coverage = new PositionCoverage();
        $target = $req->offer_target !== null ? (int) $req->offer_target : (int) config('services.email_planner.offer_target_default', 4);
        $priced = $coverage->pricedSupplierCounts($ids);
        $emailed = $coverage->emailedSuppliersPerItem($ids);
        $letters = $this->letters($ids);
        $pools = $this->pools($items);
        $sites = $this->sites($items, $pools, $emailed);
        $types = $db->table('product_types')->whereIn('id', $items->pluck('product_type_id')->filter()->unique())->pluck('name', 'id');
        $domains = $db->table('application_domains')->whereIn('id', $items->pluck('domain_id')->filter()->unique())->pluck('name', 'id');

        $sender = $req->sender_id ? $db->table('senders')->where('id', $req->sender_id)->first(['id', 'email', 'is_active', 'sending_disabled']) : null;
        $senderOk = $sender && (int) $sender->is_active === 1 && (int) $sender->sending_disabled === 0;
        $recent = $req->send_mode === 'anonymous' && $senderOk ? $this->recentRecipients((int) $sender->id) : [];
        $left = [];
        foreach ($ids as $iid) {
            $left[$iid] = $coverage->remainingPool($pools[$iid], $emailed[$iid] ?? []);
        }
        $names = $db->table('suppliers')->whereIn('id', array_unique(array_merge(...array_values($left))) ?: [0])->get(['id', 'name', 'email'])->keyBy('id');

        // Анонимная заявка: один ящик на всю заявку, а он пишет поставщику раз в неделю и по одной позиции — позиции делят
        // одних и тех же поставщиков, и за один план каждому достанется только одна из них.
        $wanted = [];
        if ($req->send_mode === 'anonymous' && (int) config('services.email_planner.dayplan_max_per_email', 4) === 1) {
            foreach ($left as $iid => $sids) {
                if ($req->max_reach || (int) ($priced[$iid] ?? 0) < $target) {
                    foreach ($sids as $sid) {
                        $wanted[$sid] = ($wanted[$sid] ?? 0) + 1;
                    }
                }
            }
        }

        $alias = AliasBranch::claimedItemIds();
        $boosted = array_flip(PoolBoost::plannableItemIds());
        $freshSince = now()->subDays(max(1, (int) config('services.email_planner.fresh_days', 7)));
        $closed = in_array($req->status, ['completed', 'cancelled'], true);
        $anyLetters = array_filter($letters) !== [];
        $next = self::nextPlan(CarbonImmutable::now(), !$anyLetters);

        $rows = [];
        foreach ($items as $i) {
            $iid = (int) $i->id;
            $l = $letters[$iid] ?? [];
            $waiting = array_map(fn ($sid) => ['id' => $sid, 'name' => $names[$sid]->name ?? "#{$sid}", 'email' => $names[$sid]->email ?? '',
                'rotation' => isset($recent[mb_strtolower(trim((string) ($names[$sid]->email ?? '')))])], $left[$iid]);
            $count = fn (callable $f) => count(array_filter($l, $f));
            $row = [
                'id' => $iid, 'pos' => $i->position_number, 'name' => (string) $i->name, 'brand' => $i->brand, 'article' => $i->article,
                'qty' => $i->quantity, 'unit' => $i->unit ?: 'шт', 'category' => $i->category,
                'type' => $types[$i->product_type_id] ?? null, 'domain' => $domains[$i->domain_id] ?? null,
                'pool' => count(array_unique(array_merge($pools[$iid], $emailed[$iid] ?? []))),
                'left' => count($waiting), 'left_rotation' => count(array_filter($waiting, fn ($w) => $w['rotation'])),
                'left_shared' => count(array_filter($waiting, fn ($w) => !$w['rotation'] && ($wanted[$w['id']] ?? 0) > 1)), 'waiting' => $waiting,
                'sent' => $count(fn ($x) => $x['sent']), 'pending' => $count(fn ($x) => $x['kind'] === 'pending'),
                'failed' => $count(fn ($x) => in_array($x['kind'], ['error', 'cancelled'], true)),
                'replied' => $count(fn ($x) => $x['replied']), 'rejected' => $count(fn ($x) => $x['kind'] === 'rejection'),
                'questions' => $count(fn ($x) => $x['kind'] === 'question'),
                'priced' => (int) ($priced[$iid] ?? 0), 'target' => $target, 'letters' => $l, 'sites' => $sites[$iid],
                'closed' => $closed, 'draft' => $req->status === 'draft', 'max_reach' => (bool) $req->max_reach, 'alias' => isset($alias[$iid]),
                'plannable' => isset($boosted[$iid]) || (string) $i->created_at >= $freshSince->toDateTimeString(),
                'boost_round' => (int) (((array) Cache::get("pool-boost:item:{$iid}", []))['round'] ?? 0), 'next' => $next,
            ];
            $row['verdict'] = self::verdict($row);
            $rows[] = $row;
        }

        return [
            'items' => $rows,
            'sender' => $sender ? ['email' => $sender->email, 'ok' => $senderOk, 'mode' => $req->send_mode] : null,
            'totals' => [
                'items' => count($rows),
                'without_letters' => count(array_filter($rows, fn ($r) => $r['sent'] + $r['pending'] === 0)),
                'sent' => array_sum(array_column($rows, 'sent')), 'pending' => array_sum(array_column($rows, 'pending')),
                'replied' => array_sum(array_column($rows, 'replied')),
                'priced' => count(array_filter($rows, fn ($r) => $r['priced'] > 0)),
                'full' => count(array_filter($rows, fn ($r) => $r['priced'] >= $target)), 'target' => $target,
            ],
        ];
    }

    /**
     * Что с позицией и что дальше — одной-двумя фразами.
     *
     * @param array<string,mixed> $r строка forRequest()
     * @return array{tone:string,text:string}
     */
    public static function verdict(array $r): array
    {
        $out = fn (string $tone, string $text) => ['tone' => $tone, 'text' => $text];
        if ($r['closed']) {
            return $out('muted', 'Заявка закрыта, новых писем не будет.');
        }
        if (!$r['max_reach'] && $r['priced'] >= $r['target']) {
            return $out('ok', "Цель набрана: цен {$r['priced']} из {$r['target']}, новых писем не будет.");
        }
        $none = $r['sent'] + $r['pending'] === 0;
        $tone = $none ? 'bad' : 'wait';
        $lead = match (true) {
            !$none => $r['pending'] > 0 ? "В очереди {$r['pending']}. " : '',
            $r['pool'] === 0 => 'Писем нет: в подборе ни одного поставщика. ',
            default => 'Писем нет. ',
        };
        if ($r['alias']) {
            return $out($tone, $lead . 'Позицию ведёт ветка «ящик на батч».');
        }
        if ($r['type'] === null) {
            return $out('bad', $lead . 'Тип товара не определён — подбор и поиск поставщиков не работают, укажите тип.');
        }
        $free = $r['left'] - $r['left_rotation'];
        if ($r['left'] > 0 && $r['plannable']) {
            if ($free === 0) {
                return $out($tone, $lead . "Осталось спросить {$r['left']}, но ящик заявки уже писал им за последние 7 дней — письма ждут.");
            }
            $rot = $r['left_rotation'] > 0 ? ", ещё {$r['left_rotation']} ждут 7 дней после прошлого письма с этого ящика" : '';

            $shared = $r['left_shared'] > 0 ? ' ' . ($r['left_shared'] === $free ? 'Их' : "Из них {$r['left_shared']}")
                . ' делят несколько позиций заявки: ящик заявки пишет поставщику раз в 7 дней и об одной позиции, поэтому письмо может уйти позже.' : '';

            return $out($tone, $lead . "Осталось спросить {$free} — в плане {$r['next']}{$rot}.{$shared}");
        }
        if ($r['boost_round'] >= 2) {
            return $out($tone, $lead . 'Поиск новых поставщиков сделан дважды, больше автоматических попыток нет.');
        }

        return $out($tone, $lead . ($r['left'] > 0 ? 'Окно плана (7 дней) закончилось. ' : 'Все подходящие поставщики опрошены. ')
            . 'Дальше — поиск новых поставщиков («дожим», будни 16:00).');
    }

    /** Ближайший план дня: будни 07:30 МСК, для заявки без единого письма — ещё и 13:00. */
    public static function nextPlan(CarbonImmutable $now, bool $noLetters): string
    {
        $msk = $now->setTimezone('Europe/Moscow');
        for ($d = 0; $d < 7; $d++) {
            $day = $msk->addDays($d);
            if ($day->isWeekend()) {
                continue;
            }
            foreach ($noLetters ? ['07:30', '13:00'] : ['07:30'] as $t) {
                $at = $day->setTimeFromTimeString($t);
                if ($at->greaterThan($msk)) {
                    return $at->format('d.m H:i') . ' МСК';
                }
            }
        }

        return 'в ближайший рабочий день';
    }

    /** Итог по письму: price | rejection | question | auto | reply | sent | pending | error | cancelled. */
    public static function letterKind(?string $queueStatus, bool $priced, array $emailTypes): string
    {
        return match (true) {
            $priced => 'price',
            array_intersect(['question', 'mixed'], $emailTypes) !== [] => 'question',
            in_array('rejection', $emailTypes, true) => 'rejection',
            in_array('other', $emailTypes, true), in_array('offer', $emailTypes, true) => 'reply',
            in_array('auto_reply', $emailTypes, true) => 'auto',
            in_array($queueStatus, ['pending', 'sending'], true) => 'pending',
            in_array($queueStatus, ['error', 'failed'], true) => 'error',
            $queueStatus === 'cancelled' => 'cancelled',
            in_array($queueStatus, ['replied', 'reply_processed', 'in_conversation', 'completed'], true) => 'reply',
            default => 'sent',
        };
    }

    /** @param array<int,int> $ids @return array<int,array<int,array<string,mixed>>> */
    private function letters(array $ids): array
    {
        $db = DB::connection(self::R);
        $rows = $db->table('request_item_responses as x')->join('email_queue as q', 'q.id', '=', 'x.email_queue_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'x.supplier_id')
            ->whereIn('x.request_item_id', $ids)->orderByRaw('COALESCE(q.sent_at, q.scheduled_at)')
            ->get(['x.request_item_id', 'x.supplier_id', 'x.price_per_unit', 'x.total_price', 'x.currency', 'x.delivery_days', 'q.batch_id',
                'q.status', 'q.sent_at', 'q.scheduled_at', 'q.to_email', 'q.from_email', 'q.error_message', 's.name']);
        $replies = [];
        foreach ($db->table('email_conversations as c')->join('email_messages as m', 'm.conversation_id', '=', 'c.id')
            ->whereIn('c.batch_id', $rows->pluck('batch_id')->filter()->unique()->values()->all() ?: [0])->where('m.direction', 'incoming')
            ->orderBy('m.received_at')->get(['c.batch_id', 'c.supplier_id', 'm.ai_classification', 'm.received_at']) as $m) {
            $c = json_decode((string) $m->ai_classification, true) ?: [];
            $k = $m->batch_id . '|' . $m->supplier_id;
            $replies[$k]['types'][] = (string) ($c['email_type'] ?? '');
            $replies[$k]['at'] = $m->received_at;
            // Итог осмысленного письма важнее автоответа, пришедшего позже.
            if (trim((string) ($c['summary'] ?? '')) !== '' && (($c['email_type'] ?? '') !== 'auto_reply' || !isset($replies[$k]['text']))) {
                $replies[$k]['text'] = trim((string) preg_replace('/\s*\(item_id\s*\d+\)/u', '', (string) $c['summary']));
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $re = $replies[$r->batch_id . '|' . $r->supplier_id] ?? [];
            $isPriced = $r->price_per_unit !== null || $r->total_price !== null;
            $kind = self::letterKind($r->status, $isPriced, $re['types'] ?? []);
            $out[(int) $r->request_item_id][] = [
                'supplier_id' => (int) $r->supplier_id, 'supplier' => $r->name ?: $r->to_email, 'email' => $r->to_email, 'from' => $r->from_email,
                'kind' => $kind, 'sent' => in_array($r->status, self::SENT, true), 'at' => $r->sent_at ?: ($r->scheduled_at < self::HELD ? $r->scheduled_at : null),
                'replied' => $re !== [] || $isPriced || in_array($kind, ['reply', 'price'], true), 'reply_at' => $re['at'] ?? null, 'reply_text' => $re['text'] ?? null,
                'price' => $r->price_per_unit !== null ? (float) $r->price_per_unit : null, 'currency' => $r->currency ?: 'RUB', 'days' => $r->delivery_days,
                'error' => $r->error_message,
            ];
        }

        return $out;
    }

    /** Подбор сейчас: поставщики по типу и области позиции, которым можно писать. @return array<int,array<int,int>> */
    private function pools($items): array
    {
        $db = DB::connection(self::R);
        $new = (bool) $db->table('migration_flags')->where('flag_name', 'use_new_routing')->value('is_enabled');
        $grouper = new CampaignItemGrouper($db->table('categories')->where('is_active', 1)
            ->get(['id', 'name', 'description', 'routing'])->map(fn ($c) => (array) $c)->all(), $new, 5);
        $selector = new CampaignSupplierSelector();
        $cache = [];
        $out = [];
        foreach ($items as $i) {
            $key = $new ? $i->product_type_id . '|' . $i->domain_id : (string) $i->category;
            if (!isset($cache[$key])) {
                $ids = [];
                foreach ($grouper->group([(array) $i]) as $batch) {
                    foreach ($selector->select($batch) as $s) {
                        $ids[] = (int) ($s['id'] ?? 0);
                    }
                }
                $cache[$key] = array_values(array_unique(array_filter($ids)));
            }
            $out[(int) $i->id] = $cache[$key];
        }

        return $out;
    }

    /**
     * Сайты, найденные поиском под позицию: чьи они сейчас (спрошен, в подборе, поставщик вне подбора и почему) и что дала
     * проверка новых.
     *
     * @return array<int,array{total:int,groups:array<string,array<int,array{host:string,url:string,name:?string,note:?string}>>}>
     */
    private function sites($items, array $pools, array $emailed): array
    {
        $out = [];
        foreach ($items as $i) {
            $out[(int) $i->id] = ['total' => 0, 'groups' => ['asked' => [], 'pool' => [], 'outside' => [], 'checking' => [], 'unchecked' => [], 'rejected' => []]];
        }
        $rows = DB::table('request_item_sites')->whereIn('request_item_id', array_keys($out))->orderBy('host')->get();
        if ($rows->isEmpty()) {
            return $out;
        }
        $db = DB::connection(self::R);
        $svc = SupplierTargetingService::make();
        $hostMap = $svc->poolHostMap($db->table('suppliers')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $sidOf = [];
        foreach ($rows as $r) {
            $sidOf[$r->id] = $r->supplier_id ? (int) $r->supplier_id : ($hostMap[$r->host] ?? $hostMap[$svc->baseDomain($r->host)] ?? null);
        }
        $sids = array_values(array_unique(array_filter($sidOf))) ?: [0];
        $sup = $db->table('suppliers')->whereIn('id', $sids)->get(['id', 'name', 'email', 'is_active', 'notify_email', 'scope_product_types', 'scope_domains'])->keyBy('id');
        $links = fn (string $table, string $col) => $db->table($table)->whereIn('supplier_id', $sids)->get(['supplier_id', $col, 'is_included'])
            ->mapWithKeys(fn ($x) => [$x->supplier_id . '|' . $x->{$col} => (int) $x->is_included])->all();
        $typeLinks = $links('supplier_product_types', 'product_type_id');
        $domainLinks = $links('supplier_domains', 'domain_id');
        $byItem = collect($items)->keyBy('id');
        $trusted = $db->table('supplier_product_types')->whereIn('supplier_id', $sids)->where('is_included', 1)
            ->where(fn ($q) => $q->whereIn('source', ['manual', 'response_positive'])->orWhere('positive_signals', '>', 0))
            ->get(['supplier_id', 'product_type_id'])->mapWithKeys(fn ($x) => [$x->supplier_id . '|' . $x->product_type_id => true])->all();
        $gated = [];
        foreach ($byItem->pluck('product_type_id')->filter()->unique() as $type) {
            // По одному, как в подборе: порог «проверенных» считается на тип.
            $gated[(int) $type] = (new CampaignSupplierSelector())->gatedTypes([(int) $type]) !== [];
        }

        foreach ($rows as $r) {
            $iid = (int) $r->request_item_id;
            $sid = $sidOf[$r->id];
            $s = $sid ? $sup->get($sid) : null;
            $note = null;
            if ($s && in_array($sid, $emailed[$iid] ?? [], true)) {
                $group = 'asked';
            } elseif ($s && in_array($sid, $pools[$iid], true)) {
                $group = 'pool';
            } elseif ($s) {
                $group = 'outside';
                $it = $byItem[$iid];
                $note = self::outsideReason($s, $typeLinks[$sid . '|' . $it->product_type_id] ?? null, $domainLinks[$sid . '|' . $it->domain_id] ?? null,
                    ($gated[(int) $it->product_type_id] ?? false) && !isset($trusted[$sid . '|' . $it->product_type_id]));
            } else {
                [$group, $note] = self::checkGroup($r->check_status, $r->check_reason, (string) $r->updated_at);
            }
            $out[$iid]['total']++;
            $out[$iid]['groups'][$group][] = ['host' => $r->host, 'url' => $r->url, 'name' => $s->name ?? null, 'note' => $note];
        }

        return $out;
    }

    /** Почему известный поставщик, у которого нашёлся товар, не попал в подбор. */
    public static function outsideReason(object $s, ?int $typeLink, ?int $domainLink, bool $gated = false): string
    {
        if ((int) $s->is_active !== 1 || (int) $s->notify_email !== 1) {
            return 'выключен';
        }
        if (trim((string) $s->email) === '') {
            return 'нет почты';
        }
        $type = $typeLink === 1 || ($typeLink === null && $s->scope_product_types === 'all');
        $domain = $domainLink === 1 || ($domainLink === null && $s->scope_domains === 'all');

        return match (true) {
            !$type && !$domain => 'не привязан к типу товара и области',
            !$type => $typeLink === 0 ? 'тип товара исключён по отказам или вручную' : 'не привязан к типу товара',
            !$domain => $domainLink === 0 ? 'область не подтверждена' : 'не привязан к области',
            $gated && $typeLink === 1 => 'новый: цен ещё не давал, а по этому типу пишем только проверенным',
            default => 'пауза, отписка или запрет адреса',
        };
    }

    /** @return array{0:string,1:?string} группа сайта, который пока не поставщик, и пояснение */
    public static function checkGroup(?string $status, ?string $reason, string $updatedAt): array
    {
        return match ($status) {
            'queued' => $updatedAt >= now()->subDay()->toDateTimeString() ? ['checking', null] : ['rejected', 'проверка не завершилась'],
            'limit' => ['unchecked', 'не поместился в лимит проверок за утро'],
            'skip' => ['rejected', $reason === 'no_page' ? 'страница не открылась' : 'проверить не удалось'],
            'failed' => ['rejected', 'проверить не удалось'],
            'rejected' => ['rejected', $reason === 'no_contacts' ? 'нет контактов' : ($reason ?: 'не поставщик')],
            default => ['unchecked', 'проверка не назначалась'],
        };
    }

    /** Кому ящик заявки писал за окно ротации (им он пока не напишет). @return array<string,bool> */
    private function recentRecipients(int $senderId): array
    {
        $days = max(0, (int) config('services.email_generate.sender_recipient_days', 7));

        return $days === 0 ? [] : DB::connection(self::R)->table('email_queue')->where('sender_id', $senderId)
            ->where('created_at', '>=', now()->subDays($days))
            ->whereIn('status', array_merge(['pending', 'sending'], self::SENT))
            ->pluck('to_email')->mapWithKeys(fn ($e) => [mb_strtolower(trim((string) $e)) => true])->all();
    }
}
