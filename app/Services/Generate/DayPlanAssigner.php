<?php

namespace App\Services\Generate;

/**
 * Фаза 2 (v2): назначатель дневного плана рассылки. ЧИСТАЯ логика (без БД/сети) —
 * тестируется синтетикой.
 *
 * Задача РАСПРЕДЕЛЕНИЯ между двумя наборами: позиции (остаточный пул, релевантные
 * из Яндекса, совместимость, срочность) × поставщики (дневной лимит писем-«конвертов»
 * на получателя, по умолчанию 10). Раскладываем позиции по конвертам поставщиков
 * максимально эффективно, не заспамив.
 *
 * Этап 1 — раскладка РАУНДАМИ (равномерное покрытие, а не «первая срочная позиция
 * съела всё»):
 *   - в каждом раунде каждая активная позиция (в порядке срочности) получает ПО ОДНОМУ
 *     новому поставщику из своего пула (релевантные вперёд);
 *   - внутри поставщика: сначала подсадка в уже ОТКРЫТЫЙ конверт с совместимыми
 *     позициями и свободным местом (письмо плотнее, ёмкость не расходуется);
 *     иначе — НОВЫЙ конверт, пока лимит получателя и суммарная ёмкость ящиков позволяют;
 *   - несовместимые позиции могут уйти одному поставщику в один день разными письмами;
 *   - позиция НЕ ограничивается искусственно: выходит из раундов только при исчерпании
 *     СВОЕГО пула. Не хватило ёмкости на поставщика → он просто уйдёт завтра.
 *
 * Этап 2 — назначение ящиков ПОСЛЕ раскладки, ГРУППАМИ одинаковых наборов позиций:
 * конверты одного набора получают ОДИН «липкий» ящик (пока его лимит позволяет) →
 * рендер собирает их в один батч (1 ящик, 1 тело AI, N поставщиков) — на порядок
 * меньше AI-вызовов, чем ящик-на-конверт round-robin. Ограничения: дневной лимит
 * ящика; НЕ ящик, писавший этому получателю за окно ротации (senderRecent); разные
 * ящики конвертам одного получателя (иначе персистер молча срежет). Внутри группы
 * получатели уникальны by design (позиция не идёт дважды одному поставщику).
 *
 * Итог — упорядоченный план: конверты с релевантными позициями в начало дня.
 */
class DayPlanAssigner
{
    /**
     * @param array<int,array{request_id:int,urgency:float}> $positions itemId => мета
     * @param array<int,array<int,int>> $pool        itemId => [supplierId,...] (остаток: ещё не слали эту позицию)
     * @param array<int,array<int,int>> $relevant    itemId => [supplierId,...] (Яндекс-релевантные ⊆ пула)
     * @param array<int,array<int,int>> $compatible  itemId => [compatible itemId,...] (аффинность, симметрично)
     * @param array<int,string> $supplierEmail       supplierId => email
     * @param array<int,int> $senderCaps             senderId => остаток писем (декрементим)
     * @param array<string,int> $recipientCaps       email => остаток конвертов сегодня (декрементим)
     * @param array<string,bool> $senderRecent       "senderId|email" => true (ящик писал получателю за окно ротации)
     * @param int $maxPerEmail                       максимум позиций в одном конверте (потолок)
     * @param int|null $droppedNoSender              out: конверты, не получившие ящик (дропнуты)
     * @param bool $adaptivePerEmail                 размер конверта ПО ПОСТАВЩИКУ: K = clamp(ceil(спрос/кап), 1, max)
     * @param bool $sameSenderPerSupplier            личный ящик клиента (05.12.2026): один ящик может отправить поставщику
     *                                               несколько писем за день — клиент пишет своим поставщикам как обычный закупщик
     * @return array<int,array{supplier_id:int,sender_id:int,item_ids:array<int,int>,order:int,phase:string}>
     */
    public function plan(
        array $positions,
        array $pool,
        array $relevant,
        array $compatible,
        array $supplierEmail,
        array $senderCaps,
        array $recipientCaps,
        array $senderRecent = [],
        int $maxPerEmail = 4,
        ?int &$droppedNoSender = null,
        ?array &$stats = null,
        bool $densify = false,
        bool $adaptivePerEmail = false,
        array $homogeneous = [],
        int $maxHomogeneous = 0,
        bool $sameSenderPerSupplier = false,
    ): array {
        $maxPerEmail = max(1, $maxPerEmail);
        $droppedNoSender = 0;

        // ── Адаптивный размер конверта по поставщику. Отклик на письмо падает и с числом
        // позиций в нём, и с числом писем получателю за день (1 письмо/день → 16.8% ответов,
        // 13+ → 7.5%). Поэтому дробим ровно настолько, насколько позволяет дневной кап
        // получателя: спрос = сколько позиций дня имеют поставщика в пуле (в раундах позиция
        // хочет ВЕСЬ свой пул, так что без капа он получил бы их все); K = ceil(спрос/кап).
        // Малый спрос → по одной позиции в письме; «универсал» с 60 позициями → потолок. ──
        $kOf = [];   // supplierId => K
        if ($adaptivePerEmail) {
            $demand = [];
            foreach ($positions as $id => $m) {
                foreach (array_unique(array_map('intval', $pool[$id] ?? [])) as $sid) {
                    $demand[$sid] = ($demand[$sid] ?? 0) + 1;
                }
            }
            foreach ($demand as $sid => $d) {
                $email = mb_strtolower(trim((string) ($supplierEmail[$sid] ?? '')));
                $cap = (int) ($recipientCaps[$email] ?? 0);
                $kOf[$sid] = $cap > 0
                    ? max(1, min($maxPerEmail, (int) ceil($d / $cap)))
                    : $maxPerEmail; // кап уже исчерпан — новых конвертов не будет, размер не важен
            }
        }
        $limitFor = static fn (int $sid): int => $kOf[$sid] ?? $maxPerEmail;
        // Диагностика недобора: почему кандидаты не сели сегодня.
        $skips = ['empty_email' => 0, 'recipient_cap' => 0, 'capacity' => 0];
        $rounds = 0;
        $densifyAdded = 0;   // раунд 2: остаток, доложенный в пустующие конверты (densify)
        $leftover = [];      // [itemId, supplierId] — не сел в раунде 1 из-за капа получателя

        // Кандидаты позиции: релевантные вперёд, затем остальной пул (порядок пула).
        $cand = [];      // itemId => [supplierId,...]
        $ptr = [];       // itemId => позиция курсора в cand (пройденное = «завтра»/назначено)
        $relFlip = [];   // itemId => set(supplierId) релевантных
        foreach ($positions as $id => $m) {
            $rel = array_values(array_unique(array_map('intval', $relevant[$id] ?? [])));
            $all = array_values(array_unique(array_map('intval', $pool[$id] ?? [])));
            $relSet = array_flip($rel);
            $rest = array_values(array_filter($all, static fn ($s) => !isset($relSet[$s])));
            $cand[$id] = array_merge(array_values(array_intersect($all, $rel)), $rest);
            $ptr[$id] = 0;
            $relFlip[$id] = $relSet;
        }

        // Суммарная ёмкость ящиков = бюджет конвертов дня (конкретный ящик — на этапе 2).
        $capacityLeft = 0;
        foreach ($senderCaps as $c) {
            $capacityLeft += max(0, (int) $c);
        }
        $capacityTotal = $capacityLeft;

        // Конверты: idx => {supplier_id, email, item_ids, relevant, urgency}.
        $envelopes = [];
        $bySupplier = [];   // supplierId => [envelope idx,...]

        // ── Этап 1: раунды. Позиция за раунд получает одного поставщика. ──────────
        $active = array_keys($positions);
        usort($active, fn ($a, $b) => ($positions[$b]['urgency'] ?? 0) <=> ($positions[$a]['urgency'] ?? 0));

        while ($active !== []) {
            $rounds++;
            $next = [];
            foreach ($active as $item) {
                $assigned = false;
                while ($ptr[$item] < count($cand[$item])) {
                    $sid = $cand[$item][$ptr[$item]];
                    $ptr[$item]++; // пройден навсегда: назначен ЛИБО «не хватило места — завтра»
                    $email = mb_strtolower(trim((string) ($supplierEmail[$sid] ?? '')));
                    if ($email === '') {
                        $skips['empty_email']++;
                        continue;
                    }
                    $isRel = isset($relFlip[$item][$sid]);
                    $urg = (float) ($positions[$item]['urgency'] ?? 0);

                    // 1) Подсадка в открытый конверт (бесплатно по ёмкости) — ТОЛЬКО
                    // совместимые (качество письма). Несовместимый остаток добьёт раунд 2.
                    foreach ($bySupplier[$sid] ?? [] as $ei) {
                        // Однотипные позиции (кнопки 1–6 этажей: тип + бренд + название без цифр)
                        // объединяются до $maxHomogeneous, остальные — до лимита письма.
                        $sameGroup = $maxHomogeneous > $limitFor($sid)
                            && $this->sameHomogeneousGroup($item, $envelopes[$ei]['item_ids'], $homogeneous);
                        if (count($envelopes[$ei]['item_ids']) >= ($sameGroup ? $maxHomogeneous : $limitFor($sid))) {
                            continue;
                        }
                        if (!$sameGroup && !$this->compatibleWithAll($item, $envelopes[$ei]['item_ids'], $compatible)) {
                            continue;
                        }
                        $envelopes[$ei]['item_ids'][] = $item;
                        $envelopes[$ei]['relevant'] = $envelopes[$ei]['relevant'] || $isRel;
                        $envelopes[$ei]['urgency'] = max($envelopes[$ei]['urgency'], $urg);
                        $assigned = true;
                        break;
                    }
                    if ($assigned) {
                        break;
                    }

                    // 2) Новый конверт: лимит получателя + суммарная ёмкость ящиков.
                    if (($recipientCaps[$email] ?? 0) <= 0) {
                        $skips['recipient_cap']++;
                        // Остаток: новый конверт не открыть (кап полон), но у поставщика
                        // может быть недозаполненный конверт — раунд 2 доложит туда.
                        if ($densify) {
                            $leftover[] = [$item, $sid];
                        }
                        continue; // иначе — получателю достанется завтра
                    }
                    if ($capacityLeft <= 0) {
                        $skips['capacity']++;
                        continue; // ёмкость дня исчерпана — подсадки ещё возможны, новые конверты нет
                    }
                    $capacityLeft--;
                    $recipientCaps[$email]--;
                    $envelopes[] = [
                        'supplier_id' => $sid,
                        'email' => $email,
                        'item_ids' => [$item],
                        'relevant' => $isRel,
                        'urgency' => $urg,
                    ];
                    $bySupplier[$sid][] = array_key_last($envelopes);
                    $assigned = true;
                    break;
                }
                if ($assigned) {
                    $next[] = $item; // позиция хочет ВЕСЬ пул — остаётся на следующий раунд
                }
            }
            $active = $next;
        }
        $stage1Envelopes = count($envelopes);

        // ── Раунд 2 (densify): ОСТАТОК, не севший в раунде 1 из-за капа получателя,
        // докладываем в САМЫЙ ПУСТУЮЩИЙ недозаполненный конверт ЭТОГО ЖЕ поставщика,
        // ИГНОРИРУЯ совместимость (он в пуле позиции = торгует типом). Раунд 1 остаётся
        // «чистым» (совместимые письма); мешаем только вынужденный хвост, и только туда,
        // где уже есть открытый конверт получателя — новый не плодим, кап не тратим. ──
        if ($densify) {
            foreach ($leftover as [$item, $sid]) {
                $best = null;
                // Хвост капа докладываем до ПОТОЛКА (не адаптивного K): кап получателя
                // полон, альтернатива — отложить позицию на завтра.
                $bestFill = $maxPerEmail;
                foreach ($bySupplier[$sid] ?? [] as $ei) {
                    $fill = count($envelopes[$ei]['item_ids']);
                    if ($fill >= $maxPerEmail || in_array($item, $envelopes[$ei]['item_ids'], true)) {
                        continue;
                    }
                    if ($fill < $bestFill) { // самый пустой
                        $bestFill = $fill;
                        $best = $ei;
                    }
                }
                if ($best !== null) {
                    $envelopes[$best]['item_ids'][] = $item;
                    $densifyAdded++;
                }
            }
        }

        // ── Этап 2: ящики группами одинаковых наборов («липкий» ящик на группу). ──
        $groups = [];
        foreach ($envelopes as $i => $env) {
            $ids = $env['item_ids'];
            sort($ids);
            $groups[implode(',', $ids)][] = $i;
        }

        $senderIds = array_keys(array_filter($senderCaps, static fn ($c) => $c > 0));
        $n = count($senderIds);
        $sPtr = 0;
        $sendersOfSupplier = []; // supplierId => set(senderId) — разные ящики конвертам получателя
        $senderOf = [];          // envelope idx => senderId

        $okFor = function (int $s, array $env) use (&$senderCaps, $senderRecent, &$sendersOfSupplier, $sameSenderPerSupplier): bool {
            if (($senderCaps[$s] ?? 0) <= 0) {
                return false;
            }
            if (isset($senderRecent[$s . '|' . $env['email']])) {
                return false;
            }
            return $sameSenderPerSupplier || !isset($sendersOfSupplier[$env['supplier_id']][$s]);
        };

        // Ящик группе — тот, кто может взять БОЛЬШЕ всего её конвертов (ротация/«один ящик — одно письмо адресату
        // в день»/лимит), остаток — следующему такому же, а не каждому отказнику по кругу новый ящик: 20.10.2026
        // по кругу 26% писем уходили отказниками и давали ~700 батчей по одному письму. Крупные группы — первыми.
        uasort($groups, static fn ($a, $b) => count($b) <=> count($a));
        foreach ($groups as $idxs) {
            $left = $idxs;
            while ($left !== []) {
                $best = null;
                $bestTake = [];
                for ($k = 0; $k < $n; $k++) {
                    $s = (int) $senderIds[($sPtr + $k) % $n];
                    $cap = (int) ($senderCaps[$s] ?? 0);
                    if ($cap <= 0) {
                        continue;
                    }
                    $take = [];
                    foreach ($left as $i) {
                        if ($okFor($s, $envelopes[$i])) {
                            $take[] = $i;
                            if (count($take) >= $cap) {
                                break;
                            }
                        }
                    }
                    if (count($take) > count($bestTake)) {
                        $best = $s;
                        $bestTake = $take;
                        if (count($take) === count($left)) {
                            break; // берёт всю группу — лучше не будет
                        }
                    }
                }
                if ($best === null) {
                    $droppedNoSender += count($left); // ни одного допустимого ящика (ротация/лимиты) — дроп
                    break;
                }
                $sPtr = (array_search($best, $senderIds, true) + 1) % max(1, $n); // равномерность между группами
                foreach ($bestTake as $i) {
                    $senderOf[$i] = $best;
                    $senderCaps[$best]--;
                    $sendersOfSupplier[$envelopes[$i]['supplier_id']][$best] = true;
                }
                $left = array_values(array_diff($left, $bestTake));
            }
        }

        // ── Порядок дня: релевантные вперёд, затем по срочности. ──────────────────
        $keep = [];
        foreach ($envelopes as $i => $env) {
            if (isset($senderOf[$i])) {
                $env['sender_id'] = $senderOf[$i];
                $keep[] = $env;
            }
        }
        usort($keep, static function ($a, $b) {
            if ($a['relevant'] !== $b['relevant']) {
                return $b['relevant'] <=> $a['relevant'];
            }
            return $b['urgency'] <=> $a['urgency'];
        });

        $plan = [];
        foreach ($keep as $i => $env) {
            $plan[] = [
                'supplier_id' => (int) $env['supplier_id'],
                'sender_id' => (int) $env['sender_id'],
                'item_ids' => array_values($env['item_ids']),
                'order' => $i,
                'phase' => $env['relevant'] ? 'relevant' : 'fill',
            ];
        }

        if ($stats !== null) {
            // Отложено «на завтра»: кандидаты, до которых курсор не дошёл (позиция вышла из
            // раундов, НЕ исчерпав свой пул). positions_partial — сколько позиций недобрали.
            $deferredSlots = 0;
            $positionsPartial = 0;
            foreach ($cand as $id => $list) {
                $rem = count($list) - $ptr[$id];
                if ($rem > 0) {
                    $deferredSlots += $rem;
                    $positionsPartial++;
                }
            }
            // Размер конвертов плана: сколько писем с 1/2/3/… позициями (и по K поставщиков).
            $sizeDist = [];
            foreach ($keep as $env) {
                $sz = count($env['item_ids']);
                $sizeDist[$sz] = ($sizeDist[$sz] ?? 0) + 1;
            }
            ksort($sizeDist);
            $kDist = [];
            foreach ($kOf as $k) {
                $kDist[$k] = ($kDist[$k] ?? 0) + 1;
            }
            ksort($kDist);
            $stats = [
                'rounds' => $rounds,
                'adaptive_per_email' => $adaptivePerEmail,
                'envelope_size_dist' => $sizeDist,
                'supplier_k_dist' => $kDist,
                'stage1_envelopes' => $stage1Envelopes,
                'densify_added' => $densifyAdded,
                'kept' => count($keep),
                'dropped_no_sender' => $droppedNoSender,
                'capacity_total' => $capacityTotal,
                'capacity_left' => $capacityLeft,
                'skips' => $skips,
                'deferred_slots' => $deferredSlots,
                'positions_partial' => $positionsPartial,
                'positions_total' => count($positions),
            ];
        }

        return $plan;
    }

    /**
     * Один ящик на всех и одно письмо поставщику: все его позиции — в этом письме, до $maxPerEmail (анонимная заявка,
     * 25.12.2026). Позиции одной заявки совместимы всегда; если поставщику нужно больше, чем входит, вперёд идут позиции
     * с меньшим подбором — им больше не у кого спросить.
     *
     * @return array<int,array{supplier_id:int,sender_id:int,item_ids:array<int,int>,order:int,phase:string}>
     */
    public function planOneLetterEach(array $positions, array $pool, array $relevant, array $compatible, array $supplierEmail, array $senderCaps,
        array $recipientCaps, array $senderRecent, int $maxPerEmail): array
    {
        $senderId = (int) array_key_first($senderCaps);
        $byRequest = [];
        foreach ($positions as $id => $m) {
            $byRequest[(int) $m['request_id']][] = (int) $id;
        }
        foreach ($positions as $id => &$m) {
            // Кому ящик писал за неделю, письма не получат — в счёт подбора не идут.
            $pool[$id] = array_values(array_filter($pool[$id] ?? [], fn ($s) => !isset($senderRecent[$senderId . '|' . mb_strtolower(trim((string) ($supplierEmail[$s] ?? '')))])));
            $m['urgency'] = (float) ($m['urgency'] ?? 0) + 0.9 / (1 + count($pool[$id]));
            $compatible[$id] = array_values(array_unique(array_merge($compatible[$id] ?? [], array_diff($byRequest[(int) $m['request_id']], [(int) $id]))));
        }
        unset($m);
        $dropped = 0;
        $stats = null;

        return $this->plan($positions, $pool, $relevant, $compatible, $supplierEmail, $senderCaps,
            array_map(fn ($c) => min(1, max(0, (int) $c)), $recipientCaps), [], $maxPerEmail, $dropped, $stats);
    }

    /** Совместима ли позиция со ВСЕМИ позициями конверта (аффинность симметрична). */
    /** Позиция и все позиции письма — одна однотипная группа (HomogeneousKey). */
    private function sameHomogeneousGroup(int $item, array $envelopeItems, array $homogeneous): bool
    {
        $key = $homogeneous[$item] ?? null;
        if ($key === null || $envelopeItems === []) {
            return false;
        }
        foreach ($envelopeItems as $other) {
            if (($homogeneous[$other] ?? null) !== $key) {
                return false;
            }
        }

        return true;
    }

    private function compatibleWithAll(int $item, array $envelopeItems, array $compatible): bool
    {
        foreach ($envelopeItems as $other) {
            if ($item === $other) {
                return false; // дубль в конверте недопустим
            }
            if (!in_array($other, $compatible[$item] ?? [], true)
                && !in_array($item, $compatible[$other] ?? [], true)) {
                return false;
            }
        }
        return true;
    }
}
