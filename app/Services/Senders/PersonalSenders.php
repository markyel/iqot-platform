<?php

namespace App\Services\Senders;

use App\Models\User;
use App\Support\Senders\SenderPool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Личные ящики клиентов (решение владельца 05.12.2026).
 *
 *  - Режим пользователя `users.send_mode`: personal (по умолчанию) — все его заявки уходят с выделенного ему ящика
 *    с подписью его организации; anonymous (включает админ) — на заявку берётся один живой ящик общего пула.
 *  - Ящик выдаётся автоматически при первой заявке из резерва reports.reserved_emails (ящики без истории) —
 *    сначала на живых доменах, не из списка гварда Mail.ru; профиль (подпись, шаблон, стиль номера) — из прежнего
 *    ящика пользователя, иначе из его данных и случайный шаблон из сильных.
 *  - Ящик отключён нашими гвардами (is_active=0 или sending_disabled=1) — пользователь получает новый из резерва;
 *    открытые заявки и неотправленные письма переходят на новый ящик, старый продолжает принимать почту, пока жив.
 *  - Личный ящик — в пуле `personal`: общий план дня и мониторинг его не берут.
 */
class PersonalSenders
{
    private const CONN = 'reports';

    public const MODE_PERSONAL = 'personal';

    public const MODE_ANONYMOUS = 'anonymous';

    public static function mode(?User $user): string
    {
        return $user && $user->send_mode === self::MODE_ANONYMOUS ? self::MODE_ANONYMOUS : self::MODE_PERSONAL;
    }

    public static function healthy(?object $s): bool
    {
        return $s !== null && (int) $s->is_active === 1 && (int) ($s->sending_disabled ?? 0) === 0;
    }

    /** Текущий исправный личный ящик пользователя или null. */
    public function current(User $user): ?object
    {
        if (!$user->sender_id) {
            return null;
        }
        $s = DB::connection(self::CONN)->table('senders')->where('id', $user->sender_id)->first();

        return self::healthy($s) ? $s : null;
    }

    /**
     * Гарантирует пользователю исправный личный ящик.
     *
     * @return array{status: string, sender_id?: int, replaced?: int, message?: string}
     *         status: ok | anonymous | no_org | no_reserve | error
     */
    public function ensure(User $user, bool $openPersonal = false): array
    {
        // $openPersonal — у пользователя, переведённого в анонимный режим, остались открытые ЛИЧНЫЕ заявки: их ящик
        // держим исправным (заявка дорабатывает с личного ящика, новые — анонимные).
        if (!$openPersonal && self::mode($user) === self::MODE_ANONYMOUS) {
            return ['status' => 'anonymous'];
        }
        if (!$user->client_organization_id
            || !DB::connection(self::CONN)->table('client_organizations')->where('id', $user->client_organization_id)->exists()) {
            return ['status' => 'no_org', 'message' => 'Не заполнены данные организации'];
        }
        if ($s = $this->current($user)) {
            // Ящик на домене из стоп-листа гварда Mail.ru (08.12.2026, решение владельца): письма поставщикам на Mail.ru с него
            // не уходят — при чистом ящике в резерве меняем (работа переезжает, приём на старом остаётся).
            if (self::onMailruGuard((string) $s->email) && ($newId = $this->assignFromReserve($user, $s, true)) !== null) {
                DB::connection(self::CONN)->table('senders')->where('id', $s->id)->update(['sending_disabled' => 1,
                    'block_reason' => 'заменён: домен в стоп-листе Mail.ru ' . now()->format('d.m.Y'), 'updated_at' => now()]);

                return ['status' => 'ok', 'sender_id' => $newId, 'replaced' => (int) $s->id];
            }

            return ['status' => 'ok', 'sender_id' => (int) $s->id];
        }
        $old = $user->sender_id ? DB::connection(self::CONN)->table('senders')->where('id', $user->sender_id)->first() : null;
        try {
            $newId = $this->assignFromReserve($user, $old);
        } catch (\Throwable $e) {
            Log::error('PersonalSenders: ящик не выдан', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return ['status' => 'error', 'message' => $e->getMessage()];
        }
        if ($newId === null) {
            Log::warning('PersonalSenders: резерв ящиков пуст', ['user_id' => $user->id]);
            app(\App\Services\Ops\OpsAlerter::class)->alert('personal:no_reserve',
                "Резерв ящиков пуст: пользователю #{$user->id} ({$user->email}) не выдан личный ящик. Пополнение — emails:replenish-reserve.");

            return ['status' => 'no_reserve', 'message' => 'Нет свободных ящиков в резерве'];
        }

        return ['status' => 'ok', 'sender_id' => $newId] + ($old ? ['replaced' => (int) $old->id] : []);
    }

    /**
     * Владелец заявки в iqot: у заявок кабинета reports.requests.user_id — системный пользователь, владелец — по
     * iqot.requests.main_db_request_id; у API — по api_submissions.internal_request_id → api_clients.user_id.
     */
    public static function ownerUserId(int $reportsRequestId): ?int
    {
        $web = DB::table('requests')->where('main_db_request_id', $reportsRequestId)->value('user_id');
        if ($web) {
            return (int) $web;
        }
        $api = DB::table('api_submissions as s')->join('api_clients as c', 'c.id', '=', 's.api_client_id')
            ->where('s.internal_request_id', $reportsRequestId)->value('c.user_id');

        return $api ? (int) $api : null;
    }

    /**
     * Ящик личной заявки для плана: текущий исправный ящик владельца (заявка перепривязывается к нему, если ящик
     * сменился); нет — null (заявка ждёт, ящик выдаст senders:personal-check).
     */
    public function senderForPersonalRequest(int $requestId, ?int $currentSenderId): ?int
    {
        $owner = self::ownerUserId($requestId);
        $user = $owner ? User::find($owner) : null;
        $s = $user ? $this->current($user) : null;
        if ($s === null) {
            return null;
        }
        if ((int) $s->id !== (int) $currentSenderId) {
            DB::connection(self::CONN)->table('requests')->where('id', $requestId)->update(['sender_id' => (int) $s->id]);
        }

        return (int) $s->id;
    }

    /** Владельцы открытых личных заявок (любой ящик) — их ящик проверяет senders:personal-check даже в анонимном режиме. */
    public static function ownersWithOpenPersonal(): array
    {
        $ids = DB::connection(self::CONN)->table('requests')->where('send_mode', self::MODE_PERSONAL)
            ->whereNotIn('status', ['completed', 'cancelled'])->pluck('id');

        return array_values(array_unique(array_filter(array_map(fn ($id) => self::ownerUserId((int) $id), $ids->all()))));
    }

    /** Владельцы открытых личных заявок без исправного ящика — им ящик выдаёт senders:personal-check. */
    public static function ownersWaiting(): array
    {
        $ids = DB::connection(self::CONN)->table('requests as r')
            ->leftJoin('senders as s', 's.id', '=', 'r.sender_id')
            ->where('r.send_mode', self::MODE_PERSONAL)->whereNotIn('r.status', ['completed', 'cancelled'])
            ->where(fn ($q) => $q->whereNull('s.id')->orWhere('s.is_active', 0)->orWhere('s.sending_disabled', 1))
            ->pluck('r.id');

        return array_values(array_unique(array_filter(array_map(fn ($id) => self::ownerUserId((int) $id), $ids->all()))));
    }

    /**
     * Организация пользователя в reports.client_organizations из его настроек в кабинете (название, ИНН, КПП, адрес,
     * контактное лицо, телефон): нет — создаём и привязываем, есть — обновляем (подпись личного ящика берёт её данные).
     * Без названия и ИНН — null: от имени организации писать нечем.
     */
    public function syncOrganization(User $user): ?int
    {
        $name = trim((string) ($user->organization ?: $user->company));
        $inn = preg_replace('/\D+/', '', (string) $user->inn);
        if ($name === '' || !in_array(strlen($inn), [10, 12], true)) {
            return $user->client_organization_id ? (int) $user->client_organization_id : null;
        }
        $kpp = preg_replace('/\D+/', '', (string) $user->kpp);
        $attrs = [
            'name' => mb_substr($name, 0, 500),
            'inn' => $inn,
            'kpp' => strlen($kpp) === 9 ? $kpp : null,
            'legal_address' => $user->legal_address ?: null,
            'actual_address' => $user->legal_address ?: null,
            'contact_person' => mb_substr((string) ($user->contact_person ?: $user->full_name ?: $user->name), 0, 255) ?: null,
            'phone' => mb_substr((string) ($user->company_phone ?: $user->phone), 0, 50) ?: null,
            'email' => mb_substr((string) $user->email, 0, 255),
            'updated_at' => now(),
        ];
        $db = DB::connection(self::CONN);
        if ($user->client_organization_id && $db->table('client_organizations')->where('id', $user->client_organization_id)->exists()) {
            $db->table('client_organizations')->where('id', $user->client_organization_id)->update($attrs);

            return (int) $user->client_organization_id;
        }
        $id = (int) $db->table('client_organizations')->insertGetId($attrs + ['is_active' => 1, 'created_at' => now()]);
        $user->forceFill(['client_organization_id' => $id])->save();

        return $id;
    }

    /** Свободные ящики резерва: живые домены и не из списка гварда Mail.ru — первыми. */
    public function reserveQuery()
    {
        return DB::connection(self::CONN)->table('reserved_emails')->where('is_active', 1)->where('is_assigned', 0);
    }

    /** @return array<int,string> свободные ящики резерва вне доменов гварда Mail.ru (норма резерва) */
    public function goodReserve(): array
    {
        $mailru = array_flip(array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])));

        return array_values(array_filter($this->reserveQuery()->pluck('email')->all(),
            fn ($e) => !isset($mailru[mb_strtolower((string) substr(strrchr((string) $e, '@'), 1))])));
    }

    public static function onMailruGuard(string $email): bool
    {
        $d = mb_strtolower((string) substr(strrchr($email, '@'), 1));

        return $d !== '' && in_array($d, array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])), true);
    }

    /** $cleanOnly — только ящики вне доменов гварда Mail.ru (замена ящика на таком домене). */
    private function assignFromReserve(User $user, ?object $old, bool $cleanOnly = false): ?int
    {
        $db = DB::connection(self::CONN);
        $cfg = (array) config('services.mailbox_replenish', []);
        $health = DomainHealth::byDomain(max(1, (int) ($cfg['health_days'] ?? 7)));
        $mailru = array_flip(array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])));
        $rank = function (object $m) use ($health, $mailru, $cfg): array {
            $d = mb_strtolower((string) substr(strrchr((string) $m->email, '@'), 1));
            $h = $health[$d] ?? null;
            $live = $h !== null && DomainHealth::isLive($h, (float) ($cfg['max_spam_pct'] ?? 3), max(1, (int) ($cfg['min_sent'] ?? 50)));

            return [isset($mailru[$d]) ? 1 : 0, $live ? 0 : 1, (int) $m->id];
        };

        // Кандидат проверяется входом по SMTP через релей (как при отправке); не вошли — снимаем с резерва, берём следующий.
        // Ящик, заведённый пополнением резерва (домены поставщиков с API), — только при опубликованной DKIM: без подписи письма
        // с нового домена уходят в спам. Старые ящики резерва (январь, Beget) — без этой проверки.
        $pickedId = null;
        foreach ($this->reserveQuery()->get()->sort(fn ($a, $b) => $rank($a) <=> $rank($b)) as $cand) {
            $cd = mb_strtolower((string) substr(strrchr((string) $cand->email, '@'), 1));
            if ($cleanOnly && isset($mailru[$cd])) {
                continue;
            }
            // Живой домен (спам ≤ порога при достаточном числе отправок) уже доказал доставляемость — DKIM не требуем
            // (11.12.2026, решение владельца: Beget наши домены не подписывает, stroy-lift.ru со спамом 0% иначе не выдавался).
            $h = $health[$cd] ?? null;
            $live = $h !== null && DomainHealth::isLive($h, (float) ($cfg['max_spam_pct'] ?? 3), max(1, (int) ($cfg['min_sent'] ?? 50)));
            if (str_starts_with((string) $cand->notes, 'резерв личных ящиков') && !$live && !self::hasDkim($cd)) {
                continue;
            }
            $check = app(RelayHttpMailer::class)->testSmtp([
                'smtp_server' => (string) $cand->smtp_server, 'smtp_port' => (int) ($cand->smtp_port ?: 465),
                'smtp_user' => (string) ($cand->username ?: $cand->email), 'smtp_password' => (string) $cand->password,
                'smtp_encryption' => in_array($cand->encryption, ['ssl', 'tls'], true) ? $cand->encryption : 'ssl', 'timeout' => 15,
            ]);
            if ($check === null || $check['ok']) { // релей недоступен — без проверки (её заменит гвард ящиков)
                $pickedId = (int) $cand->id;
                break;
            }
            $db->table('reserved_emails')->where('id', $cand->id)->update(['is_active' => 0, 'updated_at' => now(),
                'notes' => mb_substr(trim(($cand->notes ? $cand->notes . '; ' : '') . 'не прошёл проверку SMTP ' . now()->format('d.m.Y') . ': ' . ($check['error'] ?? '')), 0, 1000)]);
            Log::warning('PersonalSenders: ящик резерва не прошёл проверку', ['email' => $cand->email, 'error' => $check['error'] ?? null]);
            sleep(2);
        }
        if ($pickedId === null) {
            return null;
        }

        return $db->transaction(function () use ($db, $user, $old, $pickedId) {
            $mailbox = $this->reserveQuery()->where('id', $pickedId)->lockForUpdate()->first();
            if ($mailbox === null) {
                return null; // занят параллельно — выдаст следующий прогон
            }
            $now = now();
            $enc = in_array($mailbox->encryption, ['ssl', 'tls'], true) ? $mailbox->encryption : 'ssl';
            $exclude = array_map('intval', (array) config('services.sender_import.template_exclude_ids', []));
            $templates = $db->table('email_templates')->where('is_active', 1)->when($exclude !== [], fn ($q) => $q->whereNotIn('id', $exclude))->pluck('id')->all();
            $tokens = $db->table('token_templates')->where('is_active', 1)->pluck('id')->all();
            $name = trim((string) ($user->full_name ?: $user->contact_person ?: $user->name));
            $phone = $old->phone ?? ($user->company_phone ?: $user->phone);
            $senderId = (int) $db->table('senders')->insertGetId([
                'sender_name' => $old->sender_name ?? $name,
                'sender_full_name' => $old->sender_full_name ?? $name,
                'phone' => $phone,
                'phone_normalized' => self::normalizePhone($phone),
                'email' => $mailbox->email,
                'smtp_server' => $mailbox->smtp_server,
                'smtp_port' => $mailbox->smtp_port,
                'smtp_user' => $mailbox->username ?: $mailbox->email,
                'smtp_password' => $mailbox->password,
                'smtp_encryption' => $enc,
                'imap_server' => $mailbox->imap_server,
                'imap_port' => $mailbox->imap_port,
                'imap_user' => $mailbox->username ?: $mailbox->email,
                'imap_password' => $mailbox->password,
                'imap_encryption' => $enc,
                'client_organization_id' => (int) $user->client_organization_id,
                'token_template_id' => $old->token_template_id ?? ($tokens !== [] ? (int) $tokens[array_rand($tokens)] : 1),
                'preferred_template_id' => $old->preferred_template_id ?? ($templates !== [] ? (int) $templates[array_rand($templates)] : null),
                'daily_limit' => max(1, (int) config('services.personal_senders.daily_limit', 150)),
                'is_active' => 1,
                'is_verified' => 0,
                'is_personal' => 1,
                'pool' => SenderPool::PERSONAL,
                'user_id' => $user->id,
                'email_style' => $old->email_style ?? 'formal',
                'email_greeting' => $old->email_greeting ?? 'Здравствуйте',
                'token_style' => $old->token_style ?? 'technical',
                'send_delay_seconds' => 20,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->table('reserved_emails')->where('id', $mailbox->id)
                ->update(['is_assigned' => 1, 'assigned_to_sender_id' => $senderId, 'assigned_at' => $now, 'updated_at' => $now]);

            if ($old) {
                $this->moveWork((int) $old->id, $senderId, (string) $old->email, (string) $mailbox->email);
            }
            $user->forceFill(['sender_id' => $senderId])->save();
            // Привязка для API (user_senders → внешний ящик): у пользователя один личный ящик на организацию.
            DB::table('user_senders')->updateOrInsert(
                ['user_id' => $user->id, 'client_organization_id' => (int) $user->client_organization_id],
                ['external_sender_id' => $senderId, 'is_active' => 1, 'is_default' => 1, 'updated_at' => $now, 'created_at' => $now],
            );
            Log::info('PersonalSenders: выдан личный ящик', ['user_id' => $user->id, 'sender_id' => $senderId, 'email' => $mailbox->email,
                'replaced' => $old->id ?? null]);

            return $senderId;
        });
    }

    /** Открытые заявки и неотправленные письма прежнего ящика — на новый. */
    private function moveWork(int $oldId, int $newId, string $oldEmail, string $newEmail): void
    {
        $db = DB::connection(self::CONN);
        $db->table('requests')->where('sender_id', $oldId)->whereNotIn('status', ['completed', 'cancelled'])
            ->update(['sender_id' => $newId, 'updated_at' => now()]);
        $db->table('email_queue')->where('sender_id', $oldId)->where('status', 'pending')->update([
            'sender_id' => $newId,
            'from_email' => $newEmail,
            'body_html' => DB::raw('REPLACE(body_html, ' . $db->getPdo()->quote($oldEmail) . ', ' . $db->getPdo()->quote($newEmail) . ')'),
            'updated_at' => now(),
        ]);
        $db->table('email_batches')->where('sender_id', $oldId)->whereIn('status', ['pending', 'queued'])->update(['sender_id' => $newId]);
    }

    /** @var array<string,bool> */
    private static array $dkim = [];

    /** DKIM опубликована (типовые селекторы почтовых сервисов: Timeweb — dkim). */
    public static function hasDkim(string $domain): bool
    {
        if (!array_key_exists($domain, self::$dkim)) {
            self::$dkim[$domain] = false;
            foreach (['dkim', 'mail', 'default', 'timeweb', 'beget', 'regru'] as $sel) {
                foreach ((array) @dns_get_record("{$sel}._domainkey.{$domain}", DNS_TXT) as $r) {
                    if (str_contains(strtolower((string) ($r['txt'] ?? '')), 'p=')) {
                        self::$dkim[$domain] = true;
                        break 2;
                    }
                }
            }
        }

        return self::$dkim[$domain];
    }

    private static function normalizePhone(?string $phone): ?string
    {
        $n = trim((string) preg_replace('/[^\d,]+/', '', (string) $phone), ',');

        return $n === '' ? null : mb_substr($n, 0, 20);
    }
}
