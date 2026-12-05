<?php

namespace App\Services\Admin;

use App\Services\Senders\DomainHealth;
use App\Services\Senders\PersonalSenders;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Админка «Ящики» (05.12.2026): все почтовые ящики рассылки с состоянием и статистикой, резерв личных ящиков,
 * карточка ящика. Запросы к email_queue / unidentified_emails — по индексам (sent_at, sender_id, created_at).
 */
class MailboxDashboard
{
    private const CONN = 'reports';

    public const STATES = [
        'ready' => 'Готов',
        'limit' => 'Лимит дня выбран',
        'paused' => 'На паузе',
        'disabled' => 'Отправка отключена',
        'inactive' => 'Выключен',
    ];

    public const POOLS = ['main' => 'Основной', 'personal' => 'Личный', 'alias' => 'Ящик на батч'];

    /** @return array<string,mixed> */
    public function list(array $f): array
    {
        $db = DB::connection(self::CONN);
        $now = now();
        $todayMsk = Carbon::now('Europe/Moscow')->startOfDay()->utc();
        $since30 = $now->copy()->subDays(30);
        $since7 = $now->copy()->subDays(7);

        $q = $db->table('email_queue')->where('sent_at', '>=', $since30)
            ->selectRaw('sender_id, COUNT(*) s30, SUM(sent_at >= ?) s7, SUM(sent_at >= ?) today,
                SUM(status IN ("replied","reply_processed","in_conversation")) r30,
                SUM(sent_at >= ? AND status IN ("replied","reply_processed","in_conversation")) r7, MAX(sent_at) last_sent',
                [$since7, $todayMsk, $since7])
            ->groupBy('sender_id')->get()->keyBy('sender_id');
        $err = $db->table('email_queue')->where('status', 'error')->where('updated_at', '>=', $since7)
            ->selectRaw('sender_id, COUNT(*) n')->groupBy('sender_id')->pluck('n', 'sender_id');
        $pending = $db->table('email_queue')->whereIn('status', ['pending', 'sending'])
            ->selectRaw('sender_id, COUNT(*) n')->groupBy('sender_id')->pluck('n', 'sender_id');
        $bounces = $db->table('unidentified_emails')->where('reason', 'bounce')->where('created_at', '>=', $since30)
            ->selectRaw('sender_id, SUM(bounce_reason = "spam") spam30, SUM(bounce_reason = "spam" AND created_at >= ?) spam7,
                SUM(bounce_reason = "permanent") dead30', [$since7])
            ->groupBy('sender_id')->get()->keyBy('sender_id');
        $templates = $db->table('email_templates')->pluck('name', 'id');
        $owners = DB::table('users')->whereNotNull('sender_id')->get(['id', 'name', 'email', 'sender_id'])->keyBy('sender_id');
        $mailru = array_flip(array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])));
        $health = DomainHealth::byDomain(7);

        $rows = [];
        foreach ($db->table('senders')->orderBy('id')->get() as $s) {
            $st = $q[$s->id] ?? null;
            $b = $bounces[$s->id] ?? null;
            $domain = mb_strtolower((string) substr(strrchr((string) $s->email, '@'), 1));
            $sentToday = (int) ($st->today ?? 0);
            $state = match (true) {
                (int) $s->is_active !== 1 => 'inactive',
                (int) $s->sending_disabled === 1 => 'disabled',
                $s->blocked_until && Carbon::parse($s->blocked_until)->isFuture() => 'paused',
                $sentToday >= (int) $s->daily_limit && (int) $s->daily_limit > 0 => 'limit',
                default => 'ready',
            };
            $s7 = (int) ($st->s7 ?? 0);
            $rows[] = [
                'id' => (int) $s->id, 'email' => (string) $s->email, 'name' => trim((string) $s->sender_full_name ?: (string) $s->sender_name),
                'pool' => (string) ($s->pool ?: 'main'), 'domain' => $domain, 'provider' => self::provider((string) $s->smtp_server),
                'state' => $state, 'reason' => (string) $s->block_reason, 'blocked_until' => $s->blocked_until,
                'limit' => (int) $s->daily_limit, 'today' => $sentToday, 'pending' => (int) ($pending[$s->id] ?? 0),
                's7' => $s7, 's30' => (int) ($st->s30 ?? 0), 'r7' => (int) ($st->r7 ?? 0), 'r30' => (int) ($st->r30 ?? 0),
                'reply7' => $s7 > 0 ? round(100 * (int) ($st->r7 ?? 0) / $s7, 1) : null,
                'spam7' => (int) ($b->spam7 ?? 0), 'spam30' => (int) ($b->spam30 ?? 0), 'dead30' => (int) ($b->dead30 ?? 0),
                'spam7pct' => $s7 > 0 ? round(100 * (int) ($b->spam7 ?? 0) / $s7, 1) : null,
                'errors7' => (int) ($err[$s->id] ?? 0), 'last_sent' => $st->last_sent ?? null,
                'created' => $s->created_at, 'template' => $templates[$s->preferred_template_id] ?? null,
                'owner' => $owners[$s->id] ?? null, 'user_id' => $s->user_id, 'mailru' => isset($mailru[$domain]),
                'domain_spam' => $health[$domain]['spam_pct'] ?? null, 'block_count' => (int) $s->block_count,
            ];
        }

        $summary = ['total' => count($rows), 'by_state' => array_count_values(array_column($rows, 'state')),
            'by_pool' => array_count_values(array_column($rows, 'pool'))];

        // Фильтры и сортировка.
        $rows = array_values(array_filter($rows, function ($r) use ($f) {
            if (($f['pool'] ?? '') !== '' && $r['pool'] !== $f['pool']) {
                return false;
            }
            if (($f['state'] ?? '') !== '' && $r['state'] !== $f['state']) {
                return false;
            }
            if (($f['domain'] ?? '') !== '' && $r['domain'] !== mb_strtolower($f['domain'])) {
                return false;
            }
            if (($f['provider'] ?? '') !== '' && $r['provider'] !== $f['provider']) {
                return false;
            }
            $qs = mb_strtolower(trim((string) ($f['q'] ?? '')));

            return $qs === '' || str_contains(mb_strtolower($r['email'] . ' ' . $r['name'] . ' ' . $r['reason']), $qs);
        }));
        $sort = (string) ($f['sort'] ?? 'id');
        $key = ['sent7' => 's7', 'sent30' => 's30', 'reply' => 'reply7', 'spam' => 'spam7pct', 'errors' => 'errors7', 'last' => 'last_sent', 'today' => 'today'][$sort] ?? null;
        if ($key !== null) {
            usort($rows, fn ($a, $b) => ($b[$key] ?? -1) <=> ($a[$key] ?? -1));
        }

        return [
            'rows' => $rows,
            'summary' => $summary,
            'domains' => array_values(array_unique(array_column($rows, 'domain'))),
            'reserve' => $this->reserve(),
        ];
    }

    /** @return array<int,array<string,mixed>> свободные ящики резерва личных ящиков */
    public function reserve(): array
    {
        $mailru = array_flip(array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])));
        $out = [];
        foreach (app(PersonalSenders::class)->reserveQuery()->orderBy('id')->get(['id', 'email', 'smtp_server', 'notes', 'created_at']) as $r) {
            $d = mb_strtolower((string) substr(strrchr((string) $r->email, '@'), 1));
            $out[] = ['id' => (int) $r->id, 'email' => (string) $r->email, 'domain' => $d, 'provider' => self::provider((string) $r->smtp_server),
                'created' => $r->created_at, 'notes' => (string) $r->notes, 'mailru' => isset($mailru[$d]),
                'new' => str_starts_with((string) $r->notes, 'резерв личных ящиков'), 'dkim' => PersonalSenders::hasDkim($d)];
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    public function show(int $id): ?array
    {
        $db = DB::connection(self::CONN);
        $s = $db->table('senders')->where('id', $id)->first();
        if (!$s) {
            return null;
        }
        $since = now()->subDays(30);
        $daily = [];
        foreach ($db->table('email_queue')->where('sender_id', $id)->where('sent_at', '>=', $since)
            ->selectRaw('DATE(CONVERT_TZ(sent_at, "+00:00", "+03:00")) d, COUNT(*) sent, SUM(status IN ("replied","reply_processed","in_conversation")) replied')
            ->groupBy('d')->get() as $r) {
            $daily[$r->d] = ['sent' => (int) $r->sent, 'replied' => (int) $r->replied, 'spam' => 0, 'dead' => 0, 'errors' => 0];
        }
        foreach ($db->table('unidentified_emails')->where('sender_id', $id)->where('reason', 'bounce')->where('created_at', '>=', $since)
            ->selectRaw('DATE(CONVERT_TZ(created_at, "+00:00", "+03:00")) d, SUM(bounce_reason = "spam") spam, SUM(bounce_reason = "permanent") dead')
            ->groupBy('d')->get() as $r) {
            $daily[$r->d] = ($daily[$r->d] ?? ['sent' => 0, 'replied' => 0, 'errors' => 0]) + ['spam' => 0, 'dead' => 0];
            $daily[$r->d]['spam'] = (int) $r->spam;
            $daily[$r->d]['dead'] = (int) $r->dead;
        }
        foreach ($db->table('email_queue')->where('sender_id', $id)->where('status', 'error')->where('updated_at', '>=', $since)
            ->selectRaw('DATE(CONVERT_TZ(updated_at, "+00:00", "+03:00")) d, COUNT(*) n')->groupBy('d')->get() as $r) {
            $daily[$r->d] = ($daily[$r->d] ?? ['sent' => 0, 'replied' => 0, 'spam' => 0, 'dead' => 0]) + ['errors' => 0];
            $daily[$r->d]['errors'] = (int) $r->n;
        }
        krsort($daily);

        $org = $s->client_organization_id ? $db->table('client_organizations')->where('id', $s->client_organization_id)->first(['id', 'name', 'inn']) : null;
        $owner = DB::table('users')->where('sender_id', $id)->first(['id', 'name', 'email', 'send_mode']);
        $openRequests = $db->table('requests')->where('sender_id', $id)->whereNotIn('status', ['completed', 'cancelled'])
            ->orderByDesc('id')->limit(20)->get(['id', 'request_number', 'status', 'send_mode', 'created_at']);

        return [
            's' => $s,
            'domain' => mb_strtolower((string) substr(strrchr((string) $s->email, '@'), 1)),
            'provider' => self::provider((string) $s->smtp_server),
            'template' => $s->preferred_template_id ? $db->table('email_templates')->where('id', $s->preferred_template_id)->value('name') : null,
            'org' => $org,
            'owner' => $owner,
            'open_requests' => $openRequests,
            'daily' => $daily,
            'recent' => $db->table('email_queue')->where('sender_id', $id)->orderByDesc('id')->limit(30)
                ->get(['id', 'to_email', 'subject', 'status', 'sent_at', 'created_at', 'error_message', 'retry_count']),
            'bounces' => $db->table('unidentified_emails')->where('sender_id', $id)->where('reason', 'bounce')->orderByDesc('id')->limit(15)
                ->get(['id', 'from_email', 'failed_recipient', 'subject', 'bounce_reason', 'body_text', 'created_at']),
            'pauses' => $db->table('supplier_sender_pauses')->where(fn ($q) => $q->where('sender_id', $id)->orWhere('sender_domain', mb_strtolower((string) substr(strrchr((string) $s->email, '@'), 1))))
                ->where('paused_until', '>', now())->orderByDesc('paused_until')->limit(30)->get(),
            'domain_health' => DomainHealth::byDomain(7)[mb_strtolower((string) substr(strrchr((string) $s->email, '@'), 1))] ?? null,
        ];
    }

    public static function provider(string $smtp): string
    {
        $h = mb_strtolower($smtp);

        return match (true) {
            str_contains($h, 'beget') => 'Beget',
            str_contains($h, 'reg.ru') => 'REG.RU',
            str_contains($h, 'timeweb') => 'Timeweb',
            str_starts_with($h, 'mail.') => 'Sprinthost',
            str_contains($h, 'yandex') => 'Яндекс',
            str_contains($h, 'mail.ru') => 'Mail.ru',
            $h === '' => '—',
            default => $h,
        };
    }
}
