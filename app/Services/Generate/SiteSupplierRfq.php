<?php

namespace App\Services\Generate;

use App\Models\Monitoring\MpListing;
use App\Services\Api\OpenAIClassifierClient;
use App\Services\Dispatch\RecipientChannels;
use App\Services\Monitoring\Hybrid\VerificationCollector;
use App\Services\Monitoring\Hybrid\VerificationMailer;
use App\Services\Senders\PersonalSenders;
use App\Support\Monitoring\ArticleNormalizer;
use App\Support\Monitoring\ItemScope;
use App\Support\Senders\SenderPool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Шаг 0 по заявке клиента (07.12.2026, решение владельца). Позицию заявки нашли в мониторинге (связка по артикулу,
 * mp_request_item_links) — сначала пишем поставщикам, на чьих сайтах этот товар есть (mp_listings → mp_sites.supplier_id).
 * Части писем (link_share, стабильно по паре позиция×поставщик) прикладываем ссылку на его же страницу: «ищем такое,
 * нашли у вас это — то ли? пришлите КП» (purpose site_match); остальным — обычный запрос КП. Поставщики, которых уже
 * спросили по позиции, пропускаются (и план дня их больше не берёт — request_item_responses).
 *
 * Ящик — как у плана дня: личный режим — личный ящик клиента, анонимный — закреплённый за заявкой, иначе ящик общего
 * пула с наибольшей долей остатка, не писавший этому адресу 7 дней. Лимит адресата — канал «заявки».
 */
class SiteSupplierRfq
{
    private const CONN = 'reports';

    /** @var array<int,int> sender_id => дневной лимит (для выбора по доле остатка) */
    private array $limits = [];

    /**
     * @return array{items:int, suppliers:int, letters:int, with_link:int, skipped:array<string,int>, plan:array<int,string>}
     */
    public function run(bool $dryRun = false, ?int $onlyRequest = null, int $maxLetters = 150): array
    {
        $out = ['items' => 0, 'suppliers' => 0, 'letters' => 0, 'with_link' => 0, 'skipped' => [], 'plan' => []];
        $skip = function (string $why) use (&$out) {
            $out['skipped'][$why] = ($out['skipped'][$why] ?? 0) + 1;
        };
        // Свежие позиции заявок сначала связываем с товарами мониторинга (иначе ждали бы шага sync, 30 мин).
        if (!$dryRun) {
            (new VerificationCollector())->linkRequestItems();
        }

        $cfg = (array) config('services.site_rfq', []);
        $maxAge = (int) ($cfg['request_max_age_days'] ?? 30);
        $perItem = (int) ($cfg['max_per_item'] ?? 40);
        $linkShare = (float) ($cfg['link_share'] ?? 0.5);

        $db = DB::connection(self::CONN);
        $links = DB::table('mp_request_item_links')->where('status', 'linked')->whereNotNull('product_id')
            ->where('linked_at', '>=', now()->subDays($maxAge))->pluck('product_id', 'request_item_id');
        if ($links->isEmpty()) {
            return $out;
        }
        $items = $db->table('request_items as ri')->join('requests as r', 'r.id', '=', 'ri.request_id')
            ->whereIn('ri.id', $links->keys()->all())
            ->where(fn ($q) => $q->whereNull('r.source')->orWhere('r.source', '!=', 'monitoring'))
            ->whereNotIn('r.status', ['completed', 'cancelled', 'draft'])
            ->where('r.created_at', '>=', now()->subDays($maxAge))
            ->where(fn ($q) => $q->whereNull('r.collection_deadline')->orWhere('r.collection_deadline', '>', now()))
            ->when($onlyRequest, fn ($q) => $q->where('r.id', $onlyRequest))
            ->get(['ri.id', 'ri.request_id', 'ri.position_number', 'ri.name', 'ri.brand', 'ri.article', 'ri.quantity', 'ri.unit',
                'ri.category', 'ri.description', 'ri.product_type_id', 'ri.domain_id', 'r.is_customer_request', 'r.client_organization_id',
                'r.request_number', 'r.customer_company', 'r.customer_contact_person', 'r.customer_email', 'r.customer_phone',
                'r.offer_target', 'r.max_reach', 'r.send_mode', 'r.sender_id']);
        if ($items->isEmpty()) {
            return $out;
        }

        $coverage = new PositionCoverage();
        $priced = $coverage->pricedSupplierCounts($items->pluck('id')->map(fn ($v) => (int) $v)->all());
        $emailed = $coverage->emailedSuppliersPerItem($items->pluck('id')->map(fn ($v) => (int) $v)->all());
        $productCodes = ItemScope::productCodes($links->values()->map(fn ($v) => (int) $v)->all());

        $senders = $this->mainSenders();
        $pairs = $this->recentPairs();
        $personal = app(PersonalSenders::class);
        $tools = null;

        foreach ($items as $it) {
            if ($out['letters'] >= $maxLetters) {
                break;
            }
            $iid = (int) $it->id;
            $target = $it->offer_target !== null ? (int) $it->offer_target : $coverage->defaultTarget();
            if (!(int) $it->max_reach && (int) ($priced[$iid] ?? 0) >= $target) {
                continue; // цель уже набрана
            }
            $productId = (int) $links[$iid];
            $sites = $this->siteSuppliers($productId, (string) $it->article, $productCodes[$productId] ?? [], (string) $it->name);
            $asked = array_flip(array_map('intval', $emailed[$iid] ?? []));
            $sites = array_filter($sites, fn ($s) => !isset($asked[$s['supplier_id']]));
            if ($sites === []) {
                continue;
            }
            $out['items']++;
            $supRows = $this->eligibleSuppliers(array_keys($sites));
            $sites = array_slice(array_intersect_key($sites, $supRows), 0, $perItem, true);
            $out['suppliers'] += count($sites);
            $caps = (new RecipientChannels())->remaining(array_map(fn ($s) => mb_strtolower(trim((string) $s->email)), $supRows), RecipientChannels::MAIN);

            // Ящик заявки: личный — только он; анонимный — закреплённый; иначе по письму из общего пула.
            $fixed = null;
            if ($it->send_mode === 'personal') {
                $fixed = $personal->senderForPersonalRequest((int) $it->request_id, $it->sender_id ? (int) $it->sender_id : null);
                if ($fixed === null) {
                    $skip('нет личного ящика');
                    continue;
                }
            } elseif ($it->send_mode === 'anonymous') {
                $fixed = $it->sender_id && PersonalSenders::healthy($db->table('senders')->where('id', $it->sender_id)->first()) ? (int) $it->sender_id : null;
                if ($fixed === null) {
                    $skip('анонимной заявке ещё не выбран ящик');
                    continue;
                }
            }

            $row = (array) $it;
            foreach ($sites as $sid => $site) {
                if ($out['letters'] >= $maxLetters) {
                    break;
                }
                $sup = $supRows[$sid];
                $email = mb_strtolower(trim((string) $sup->email));
                if ((int) ($caps[$email] ?? 0) <= 0) {
                    $skip('лимит адресата на сегодня');
                    continue;
                }
                $senderId = $fixed ?? VerificationMailer::pickByShare($senders, $this->limits, $pairs, $email);
                if ($senderId === null) {
                    $skip('нет ящика с остатком');
                    continue;
                }
                $withLink = $site['url'] !== '' && (crc32("sitelink:{$iid}:{$sid}") % 1000) < (int) round($linkShare * 1000);
                $out['plan'][] = sprintf('%s поз.%d → %s (%s)%s', $it->request_number, $iid, $email, $site['url'], $withLink ? ' [со ссылкой]' : '');
                if ($dryRun) {
                    $out['letters']++;
                    $out['with_link'] += $withLink ? 1 : 0;
                    continue;
                }
                $tools ??= $this->tools();
                try {
                    $res = $this->sendLetter($row, (array) $sup, $senderId, $withLink ? $site['url'] : null, $tools);
                } catch (\Throwable $e) {
                    Log::error('SiteSupplierRfq: письмо не собрано', ['item' => $iid, 'supplier' => $sid, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                    $skip('ошибка сборки');
                    continue;
                }
                if ($res === null) {
                    $skip('дедуп/ротация');
                    continue;
                }
                DB::table('site_rfq_sends')->insertOrIgnore([
                    'request_id' => (int) $it->request_id, 'request_item_id' => $iid, 'supplier_id' => $sid, 'product_id' => $productId,
                    'listing_id' => $site['listing_id'], 'with_link' => $withLink, 'sender_id' => $senderId,
                    'batch_id' => $res['batch_id'], 'email_queue_id' => $res['queue_id'], 'created_at' => now(),
                ]);
                $caps[$email] = (int) ($caps[$email] ?? 0) - 1;
                if ($fixed === null) {
                    $senders[$senderId] = ($senders[$senderId] ?? 0) - 1;
                    $pairs[$senderId . '|' . $email] = true;
                }
                $out['letters']++;
                $out['with_link'] += $withLink ? 1 : 0;
            }
        }

        return $out;
    }

    /**
     * Поставщики с сайтов, где мониторинг нашёл товар: страница не «чужой товар» и не удалена, видна позиции по её
     * артикулу (ItemScope — у общего товара бывают кросс-номера других вариантов). Лучшая страница — с ценой.
     *
     * @param array<int,string> $productCodes
     * @return array<int, array{supplier_id:int, listing_id:int, url:string}> supplier_id => страница
     */
    public function siteSuppliers(int $productId, string $article, array $productCodes, string $itemName = ''): array
    {
        $norm = ArticleNormalizer::normalize($article);
        $itemCodes = $norm !== '' ? [$norm] : [];
        $rows = MpListing::query()->join('mp_sites as s', 's.id', '=', 'mp_listings.site_id')
            ->where('mp_listings.product_id', $productId)->where('mp_listings.bench', false)
            ->whereNotIn('mp_listings.status', [MpListing::STATUS_MISMATCH, MpListing::STATUS_GONE])
            ->whereNotNull('s.supplier_id')
            ->orderByRaw('mp_listings.price IS NULL, mp_listings.status = ? DESC', [MpListing::STATUS_ACTIVE])
            ->get(['mp_listings.id', 'mp_listings.url', 'mp_listings.matched_codes', 'mp_listings.match_method', 'mp_listings.match_evidence', 'mp_listings.page_title', 's.supplier_id']);
        $out = [];
        foreach ($rows as $l) {
            $sid = (int) $l->supplier_id;
            if (isset($out[$sid])) {
                continue;
            }
            $listingCodes = ItemScope::listingCodes($l->matched_codes, $l->match_method, $l->match_evidence);
            if (!ItemScope::allows($itemCodes, $productCodes, $listingCodes)) {
                continue;
            }
            // Страница про деталь позиции заявки или наоборот («вкладыш башмака» при заявке на башмак, 08.12.2026).
            if ($itemName !== '' && \App\Support\Monitoring\PageSubject::partOf($itemName,
                \App\Support\Monitoring\PageSubject::subjectOf($l->page_title, (string) $l->url)) !== null) {
                continue;
            }
            $out[$sid] = ['supplier_id' => $sid, 'listing_id' => (int) $l->id, 'url' => (string) $l->url];
        }

        return $out;
    }

    /** @return array{batch_id:int, queue_id:int}|null null — письмо отсеяли дедуп/ротация */
    private function sendLetter(array $item, array $sup, int $senderId, ?string $url, array $tools): ?array
    {
        if ($url !== null) {
            $desc = trim((string) ($item['description'] ?? ''));
            $item['description'] = ($desc !== '' ? $desc . '. ' : '') . 'Похожую позицию нашли у вас на сайте: ' . $url;
        }
        $batch = new Batch();
        $batch->purpose = $url !== null ? 'site_match' : null;
        $batch->items = [$item];
        $batch->itemsCount = 1;
        $batch->useNewRouting = true;
        $batch->requestIds = [(int) $item['request_id']];
        $batch->requestNumbers = [(string) $item['request_number']];
        $batch->productTypeIds = array_values(array_filter([(int) ($item['product_type_id'] ?? 0)]));
        $batch->domainIds = array_values(array_filter([(int) ($item['domain_id'] ?? 0)]));
        $batch->category = trim((string) ($item['category'] ?? '')) ?: 'Другое';
        $batch->targetCategories = ['NEW_ROUTING'];
        if (!empty($item['is_customer_request'])) {
            $batch->isCustomerRequest = true;
            $batch->clientOrganizationId = !empty($item['client_organization_id']) ? (int) $item['client_organization_id'] : null;
            $batch->customerCompany = $item['customer_company'] ?? null;
            $batch->customerContactPerson = $item['customer_contact_person'] ?? null;
            $batch->customerEmail = $item['customer_email'] ?? null;
            $batch->customerPhone = $item['customer_phone'] ?? null;
        }
        $batch->sender = $tools['assigner']->fullSender($senderId);
        if (empty($batch->sender['email'])) {
            return null;
        }
        $supRow = ['id' => (int) $sup['id'], 'name' => $sup['name'], 'email' => $sup['email'], 'contact_person' => $sup['contact_person'], 'categories' => $sup['categories']];
        if ($tools['persister']->writableSuppliers([$supRow], [(int) $item['id']], $senderId) === []) {
            return null;
        }
        $batch->suppliers = [$supRow];
        $batch->supplierIds = [(int) $sup['id']];
        $tools['token']->generate($batch);
        $tools['body']->generate($batch);
        $email = $tools['builder']->build($batch, $supRow);
        $email['wave'] = 1;
        $res = $tools['persister']->persist($batch, [$email]);
        if ($res['queue_ids'] === []) {
            return null;
        }

        return ['batch_id' => (int) $res['batch_id'], 'queue_id' => (int) $res['queue_ids'][0]];
    }

    /** @return array<int,object> supplier_id => строка (годные к рассылке, как у мониторинга) */
    private function eligibleSuppliers(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::connection(self::CONN)->table('suppliers as s')->whereIn('s.id', $ids)
            ->where('s.is_active', 1)->where('s.notify_email', 1)->whereNotNull('s.email')->where('s.email', '!=', '')
            ->where(fn ($q) => $q->whereNull('s.unsubscribe_until')->orWhere('s.unsubscribe_until', '<', now()))
            ->whereRaw("NOT EXISTS (SELECT 1 FROM blocked_domains bd WHERE bd.domain = SUBSTRING_INDEX(LOWER(s.email), '@', -1))")
            ->whereRaw('NOT EXISTS (SELECT 1 FROM recipient_mailboxes rm WHERE rm.is_blocked = 1 AND rm.email = LOWER(TRIM(s.email)))')
            ->get(['s.id', 's.name', 's.email', 's.contact_person', 's.categories'])->keyBy('id')->all();
    }

    /** @return array<int,int> sender_id => остаток на сегодня (общий пул, рабочие) */
    private function mainSenders(): array
    {
        $this->limits = SenderPool::onlyMain(DB::connection(self::CONN)->table('senders'))->where('is_active', 1)
            ->where(fn ($q) => $q->whereNull('sending_disabled')->orWhere('sending_disabled', 0))
            ->where(fn ($q) => $q->whereNull('blocked_until')->orWhere('blocked_until', '<=', now()))
            ->where('daily_limit', '>', 0)
            ->pluck('daily_limit', 'id')->map(fn ($v) => (int) $v)->all();

        return array_filter((new SenderDailyCapacity())->remainingMap(array_keys($this->limits)), fn ($left) => $left > 0);
    }

    /** @return array<string,true> "sender_id|email" за 7 дней (ротация ящик × получатель) */
    private function recentPairs(): array
    {
        $days = (int) config('services.email_generate.sender_recipient_days', 7);
        $out = [];
        foreach (DB::connection(self::CONN)->table('email_queue')->where('created_at', '>=', now()->subDays($days))
            ->whereIn('status', ['pending', 'sending', 'sent', 'opened', 'replied', 'reply_processed', 'in_conversation', 'completed'])
            ->selectRaw('DISTINCT sender_id, LOWER(to_email) e')->get() as $r) {
            $out[(int) $r->sender_id . '|' . $r->e] = true;
        }

        return $out;
    }

    private function tools(): array
    {
        $cfg = config('services.email_generate');
        $client = OpenAIClassifierClient::fromConfig();

        return [
            'assigner' => new CampaignSenderAssigner(),
            'token' => new CampaignTokenGenerator($client, (string) ($cfg['token_model'] ?? 'gpt-4o-mini'), (bool) ($cfg['token_use_ai'] ?? true)),
            'body' => new CampaignBodyGenerator($client, (string) ($cfg['body_model'] ?? 'gpt-4o'), (float) ($cfg['body_temperature'] ?? 0.7), (int) ($cfg['max_tokens'] ?? 1500)),
            'builder' => new CampaignEmailBuilder(),
            'persister' => new CampaignPersister(),
        ];
    }
}
