<?php

namespace App\Services\Monitoring;

use App\Models\Monitoring\MonitoringProgram;
use App\Models\Monitoring\MpListing;
use App\Models\Monitoring\ProgramItem;
use Illuminate\Support\Facades\DB;

/**
 * Отметки заказчика по результатам мониторинга (08.12.2026, решения владельца).
 *
 *  - wrong_product / wrong_price / analog по источнику (source_id «L…» — страница, «K…» — КП без страницы):
 *    у этого заказчика источник сразу выходит из сводки (флаг client_rejected; страница — ещё и в
 *    mp_listing_item_hidden с причиной client, чтобы её не считали покрытие, волны КП и проверки). Страницу
 *    перепроверяем строго (recheck_reason=client: ИИ обязателен, цена ИИ ≠ разметке → другой товар); подтвердилась
 *    ошибка — страница снята у всех (confirmed), нет — остаётся у других, у заказчика по-прежнему скрыта
 *    (not_confirmed). КП не перепроверяем — только скрываем и копим.
 *  - ok — источник верен: снимает прежние отметки об ошибке и автоматическое скрытие пары (деталь / ближе к другой
 *    позиции), ListingItemAffinity его больше не скрывает.
 *  - doubtful по позиции — все её страницы перепроверяются строго сейчас; итог — done со счётом.
 *
 * Бесплатно, писем поставщикам не шлём. Отметки копятся со снимком для разбора качества поиска (monitoring:feedback report).
 */
class ClientFeedback
{
    public const REJECT = ['wrong_product', 'wrong_price', 'analog'];

    public const VERDICTS = ['wrong_product', 'wrong_price', 'analog', 'ok', 'doubtful'];

    /** Перепроверка не случилась за это время — итог «не проверено». */
    private const CHECK_TIMEOUT_DAYS = 3;

    /** @return array{0:string,1:int}|null ['L'|'K', id] */
    public static function parseSourceId(?string $sourceId): ?array
    {
        if ($sourceId === null || !preg_match('/^([LK])(\d{1,18})$/', trim($sourceId), $m)) {
            return null;
        }

        return [$m[1], (int) $m[2]];
    }

    /**
     * @param array<int, array{client_ref?:mixed, source_id?:mixed, verdict?:mixed, comment?:mixed}> $entries
     * @return array<int, array<string,mixed>> по записи: feedback_id/status или error
     */
    public function submit(MonitoringProgram $program, ?int $apiClientId, array $entries): array
    {
        $refs = array_values(array_unique(array_map(fn ($e) => (string) ($e['client_ref'] ?? ''), $entries)));
        $items = ProgramItem::query()->where('program_id', $program->id)->whereIn('client_ref', $refs)->get()->keyBy('client_ref');
        $out = [];
        foreach ($entries as $idx => $e) {
            $item = $items[(string) ($e['client_ref'] ?? '')] ?? null;
            $verdict = (string) ($e['verdict'] ?? '');
            $comment = isset($e['comment']) ? mb_substr(trim((string) $e['comment']), 0, 1000) : null;
            $out[$idx] = match (true) {
                $item === null => ['index' => $idx, 'error' => 'item_not_found'],
                !in_array($verdict, self::VERDICTS, true) => ['index' => $idx, 'error' => 'invalid_verdict'],
                $item->product_id === null => ['index' => $idx, 'error' => 'item_not_matched'],
                default => ['index' => $idx] + DB::transaction(fn () => $verdict === 'doubtful'
                    ? $this->doubt($program, $item, $apiClientId, $comment)
                    : $this->onSource($program, $item, $apiClientId, $verdict, $e['source_id'] ?? null, $comment)),
            };
        }

        return $out;
    }

    private function onSource(MonitoringProgram $program, ProgramItem $item, ?int $apiClientId, string $verdict, mixed $sourceId, ?string $comment): array
    {
        $src = self::parseSourceId(is_string($sourceId) ? $sourceId : null);
        if ($src === null) {
            return ['error' => 'invalid_source_id'];
        }
        [$kind, $id] = $src;
        $listing = $kind === 'L' ? MpListing::query()->with('site')->where('id', $id)->where('product_id', $item->product_id)->first() : null;
        $offer = $kind === 'K' ? DB::table('mp_kp_offers')->where('id', $id)->where('product_id', $item->product_id)->first() : null;
        if ($listing === null && $offer === null) {
            return ['error' => 'source_not_found'];
        }
        $sid = $kind . $id;
        // Та же отметка ещё в работе — не дублируем.
        $same = DB::table('mp_client_feedback')->where('program_item_id', $item->id)->where('source_id', $sid)
            ->where('verdict', $verdict)->whereIn('status', ['checking', 'recorded'])->orderByDesc('id')->first();
        if ($same) {
            return ['feedback_id' => 'fb_' . $same->id, 'status' => $same->status, 'duplicate' => true];
        }

        $status = 'recorded';
        if (in_array($verdict, self::REJECT, true)) {
            if ($listing) {
                DB::table('mp_listing_item_hidden')->insertOrIgnore(['listing_id' => $listing->id, 'program_item_id' => $item->id,
                    'reason' => 'client', 'detail' => $verdict, 'created_at' => now()]);
                // Сайт на паузе не обходится — без перепроверки, только скрытие (recorded).
                if (in_array($listing->status, [MpListing::STATUS_ACTIVE, MpListing::STATUS_SUSPICIOUS], true) && !$listing->site?->isBlocked()) {
                    self::queueStrictRecheck([$listing->id]);
                    $status = 'checking';
                }
            }
        } else {
            // «Верно»: прежние отметки об ошибке по этой паре — отменены, автоматическое скрытие снято.
            DB::table('mp_client_feedback')->where('program_item_id', $item->id)->where('source_id', $sid)
                ->whereIn('verdict', self::REJECT)->whereIn('status', ['checking', 'recorded', 'not_confirmed'])
                ->update(['status' => 'withdrawn', 'resolved_at' => now(), 'updated_at' => now()]);
            if ($listing) {
                DB::table('mp_listing_item_hidden')->where('listing_id', $listing->id)->where('program_item_id', $item->id)->delete();
            }
        }
        $fid = DB::table('mp_client_feedback')->insertGetId([
            'program_id' => $program->id, 'program_item_id' => $item->id, 'api_client_id' => $apiClientId,
            'source_id' => $sid, 'listing_id' => $listing?->id, 'kp_offer_id' => $offer?->id,
            'verdict' => $verdict, 'comment' => $comment, 'status' => $status,
            'snapshot' => json_encode($this->snapshot($item, $listing, $offer), JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('program_items')->where('id', $item->id)->update(['prices_changed_at' => now()]);

        return ['feedback_id' => 'fb_' . $fid, 'status' => $status];
    }

    private function doubt(MonitoringProgram $program, ProgramItem $item, ?int $apiClientId, ?string $comment): array
    {
        $same = DB::table('mp_client_feedback')->where('program_item_id', $item->id)->where('verdict', 'doubtful')
            ->where('status', 'checking')->orderByDesc('id')->first();
        if ($same) {
            return ['feedback_id' => 'fb_' . $same->id, 'status' => 'checking', 'duplicate' => true];
        }
        $hidden = \App\Support\Monitoring\ItemScope::hiddenPairs(
            DB::table('mp_listings')->where('product_id', $item->product_id)->pluck('id')->all());
        $listings = MpListing::query()->with('site')->where('product_id', $item->product_id)->where('bench', false)
            ->whereIn('status', [MpListing::STATUS_ACTIVE, MpListing::STATUS_SUSPICIOUS])->get()
            ->reject(fn ($l) => isset($hidden[$l->id . ':' . $item->id]))->values();
        // Сайт на паузе (антибот, расхождения с КП) планировщик не обходит — его страницы не ждём.
        [$paused, $listings] = $listings->partition(fn ($l) => (bool) $l->site?->isBlocked());
        self::queueStrictRecheck($listings->pluck('id')->all());
        $status = $listings->isEmpty() ? 'done' : 'checking';
        $fid = DB::table('mp_client_feedback')->insertGetId([
            'program_id' => $program->id, 'program_item_id' => $item->id, 'api_client_id' => $apiClientId,
            'verdict' => 'doubtful', 'comment' => $comment, 'status' => $status,
            'snapshot' => json_encode(['item' => $this->itemSnapshot($item),
                'listings' => $listings->map(fn ($l) => $this->listingSnapshot($l))->values()->all(),
                'paused_site_listings' => $paused->pluck('id')->values()->all()], JSON_UNESCAPED_UNICODE),
            'result' => $status === 'done' ? json_encode(['checked' => 0, 'removed' => 0, 'price_changed' => 0,
                'skipped_paused_site' => $paused->count()]) : null,
            'resolved_at' => $status === 'done' ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['feedback_id' => 'fb_' . $fid, 'status' => $status, 'sources_rechecking' => $listings->count()];
    }

    /** Строгая перепроверка сейчас, без кеша (ListingChecker: recheck_reason ≠ null). */
    public static function queueStrictRecheck(array $listingIds): void
    {
        foreach (array_chunk(array_values(array_unique($listingIds)), 1000) as $ids) {
            DB::table('mp_listings')->whereIn('id', $ids)->whereNull('recheck_reason')->update(['recheck_reason' => 'client']);
            DB::table('mp_listings')->whereIn('id', $ids)->update(['etag' => null, 'last_modified' => null, 'content_hash' => null,
                'next_check_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Итоги перепроверок (monitoring:feedback resolve, каждые 10 мин).
     *
     * @return array<string,int>
     */
    public function resolve(): array
    {
        $out = ['confirmed' => 0, 'not_confirmed' => 0, 'not_checked' => 0, 'done' => 0];
        foreach (DB::table('mp_client_feedback')->where('status', 'checking')->orderBy('id')->limit(2000)->get() as $f) {
            $created = \Carbon\Carbon::parse($f->created_at);
            $timeout = $created->lt(now()->subDays(self::CHECK_TIMEOUT_DAYS));
            if ($f->verdict === 'doubtful') {
                $snap = json_decode((string) $f->snapshot, true) ?: [];
                $ids = array_column((array) ($snap['listings'] ?? []), 'listing_id');
                $now = MpListing::query()->with('site')->whereIn('id', $ids)->get()->keyBy('id');
                $pending = $now->filter(fn ($l) => self::pending($l, $created))->count();
                if ($pending > 0 && !$timeout) {
                    continue;
                }
                $before = collect($snap['listings'] ?? [])->keyBy('listing_id');
                $removed = $now->filter(fn ($l) => !in_array($l->status, [MpListing::STATUS_ACTIVE, MpListing::STATUS_SUSPICIOUS], true))->count();
                $changed = $now->filter(fn ($l) => in_array($l->status, [MpListing::STATUS_ACTIVE, MpListing::STATUS_SUSPICIOUS], true)
                    && (float) ($before[$l->id]['price'] ?? 0) !== (float) ($l->price ?? 0))->count();
                $this->close($f->id, 'done', ['checked' => count($ids) - $pending, 'not_checked' => $pending,
                    'removed' => $removed, 'price_changed' => $changed,
                    'skipped_paused_site' => count((array) ($snap['paused_site_listings'] ?? []))]);
                $out['done']++;
                continue;
            }
            $l = $f->listing_id ? MpListing::query()->with('site')->find($f->listing_id) : null;
            if ($l === null || in_array($l->status, [MpListing::STATUS_MISMATCH, MpListing::STATUS_GONE], true)) {
                $this->close($f->id, 'confirmed', ['listing_status' => $l?->status, 'note' => $this->lastNote($f->listing_id)]);
                $out['confirmed']++;
            } elseif (!self::pending($l, $created)) {
                $this->close($f->id, 'not_confirmed', ['listing_status' => $l->status, 'price' => $l->price,
                    'match_method' => $l->match_method, 'note' => $this->lastNote($l->id)]);
                $out['not_confirmed']++;
            } elseif ($timeout) {
                $this->close($f->id, 'not_checked', ['listing_status' => $l->status]);
                $out['not_checked']++;
            }
        }

        return $out;
    }

    /** Страница ещё не перепроверена строго после отметки. */
    private static function pending(MpListing $l, \Carbon\Carbon $since): bool
    {
        if (!in_array($l->status, [MpListing::STATUS_ACTIVE, MpListing::STATUS_SUSPICIOUS], true)) {
            return false;
        }
        // Сайт встал на паузу после отметки — перепроверки не будет, не ждём.
        if ($l->site?->isBlocked()) {
            return false;
        }

        return $l->recheck_reason !== null || $l->checked_at === null || $l->checked_at->lt($since);
    }

    private function close(int $id, string $status, array $result): void
    {
        DB::table('mp_client_feedback')->where('id', $id)->update(['status' => $status,
            'result' => json_encode($result, JSON_UNESCAPED_UNICODE), 'resolved_at' => now(), 'updated_at' => now()]);
    }

    private function lastNote(?int $listingId): ?string
    {
        return $listingId ? DB::table('mp_price_observations')->where('listing_id', $listingId)->orderByDesc('id')->value('note') : null;
    }

    /**
     * КП без страницы, отмеченные заказчиком как ошибка: "program_item_id:kp_offer_id".
     *
     * @param array<int,int> $itemIds
     * @return array<string,true>
     */
    public static function rejectedOffers(array $itemIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($itemIds)), 1000) as $chunk) {
            foreach (DB::table('mp_client_feedback')->whereIn('program_item_id', $chunk)->whereNotNull('kp_offer_id')
                ->whereIn('verdict', self::REJECT)->whereNotIn('status', ['withdrawn'])->get(['program_item_id', 'kp_offer_id']) as $r) {
                $out[$r->program_item_id . ':' . $r->kp_offer_id] = true;
            }
        }

        return $out;
    }

    /**
     * Пары, которые заказчик отметил «верно», — автоматика их не скрывает: "listing_id:program_item_id".
     *
     * @param array<int,int> $listingIds
     * @return array<string,true>
     */
    public static function confirmedPairs(array $listingIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($listingIds)), 2000) as $chunk) {
            foreach (DB::table('mp_client_feedback')->whereIn('listing_id', $chunk)->where('verdict', 'ok')
                ->where('status', 'recorded')->get(['listing_id', 'program_item_id']) as $r) {
                $out[$r->listing_id . ':' . $r->program_item_id] = true;
            }
        }

        return $out;
    }

    /** API-представление отметки. */
    public static function toArray(object $f, string $clientRef): array
    {
        return [
            'feedback_id' => 'fb_' . $f->id,
            'client_ref' => $clientRef,
            'source_id' => $f->source_id,
            'verdict' => $f->verdict,
            'comment' => $f->comment,
            'status' => $f->status,
            'result' => $f->result ? json_decode((string) $f->result, true) : null,
            'created_at' => \Carbon\Carbon::parse($f->created_at)->toIso8601String(),
            'resolved_at' => $f->resolved_at ? \Carbon\Carbon::parse($f->resolved_at)->toIso8601String() : null,
        ];
    }

    private function snapshot(ProgramItem $item, ?MpListing $listing, ?object $offer): array
    {
        return ['item' => $this->itemSnapshot($item)]
            + ($listing ? ['listing' => $this->listingSnapshot($listing)] : [])
            + ($offer ? ['kp' => ['kp_offer_id' => $offer->id, 'supplier_id' => $offer->supplier_id, 'source' => $offer->source,
                'price' => $offer->price, 'currency' => $offer->currency, 'received_at' => $offer->received_at, 'notes' => $offer->notes]] : []);
    }

    private function itemSnapshot(ProgramItem $item): array
    {
        $p = DB::table('mp_products')->where('id', $item->product_id)->first(['name', 'brand', 'key_attrs']);

        return ['program_item_id' => $item->id, 'client_ref' => $item->client_ref, 'name' => $item->raw_name,
            'brand' => $item->raw_brand, 'article' => $item->raw_article, 'product_id' => $item->product_id,
            'product_name' => $p?->name, 'product_brand' => $p?->brand, 'key_attrs' => $p?->key_attrs ? json_decode((string) $p->key_attrs, true) : null];
    }

    private function listingSnapshot(MpListing $l): array
    {
        return ['listing_id' => $l->id, 'url' => $l->url, 'domain' => $l->site?->domain, 'page_title' => $l->page_title,
            'status' => $l->status, 'price' => $l->price, 'currency' => $l->currency, 'price_kind' => $l->price_kind,
            'match_method' => $l->match_method, 'match_confidence' => $l->match_confidence, 'match_evidence' => $l->match_evidence,
            'matched_codes' => $l->matched_codes, 'found_via' => $l->found_via, 'price_evidence' => $l->price_evidence,
            'checked_at' => $l->checked_at?->toIso8601String(), 'last_note' => $this->lastNote($l->id)];
    }
}
