<?php

namespace App\Services\Senders;

use App\Services\AliasExp\OrgReserve;
use App\Services\AliasExp\PersonaFactory;
use App\Services\Senders\Mailboxes\BegetMailboxProvider;
use App\Services\Senders\Mailboxes\MailboxProvider;
use App\Services\Senders\Mailboxes\RegruMailboxProvider;
use App\Services\Senders\Mailboxes\TimewebMailboxProvider;
use App\Support\Senders\SenderPool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Пополнение основного пула ящиков (решение владельца 27.10.2026). Держим target рабочих ящиков: сначала возвращаются
 * отключённые на живых доменах (emails:revive-senders, живые домены первыми), новые создаём только на недостающее —
 * дефицит = цель − рабочие − ждущие возврата на живых доменах.
 *
 * Ящики создают поставщики (Mailboxes\MailboxProvider): Beget, хостинг REG.RU (ISPmanager), почта Timeweb Cloud. Новые — на живых доменах
 * (DomainHealth: за health_days ≥ min_sent отправок и спам-отказов ≤ max_spam_pct) с MX, которые обслуживает один из
 * поставщиков, не домены ветки «ящик на батч»; не больше per_day в сутки и не больше per_domain_max ящиков на домен
 * (рабочие + ждущие возврата): горит именно домен, а всплеск объёма с домена — главная причина ожогов (июль 2026).
 * Засев: домен поставщика, по которому ещё не набралось min_sent отправок и спам не выше порога (новый домен REG.RU),
 * получает до seed_per_domain ящиков — дальше домен судит DomainHealth по их отправкам. Место на аккаунте
 * (лимит отправки REG.RU 3000/сутки на аккаунт) — MailboxProvider::roomLeft, общее для доменов одного аккаунта.
 * Домены — по свободному месту, затем по чистоте.
 *
 * Ящик — как у ветки «ящик на батч» (вымышленная персона, организация из резерва — давнее всех использованная), но
 * обычный входящий: без пересылки, ответы читает приём по IMAP; пул main, стартовый лимит прогрева (рампу ведёт
 * emails:warmup-ramp). Сбой после создания ящика у поставщика — ящик удаляем.
 */
class MailboxReplenisher
{
    /** @var MailboxProvider[] */
    private array $providers;

    public function __construct(
        BegetMailboxProvider $beget,
        RegruMailboxProvider $regru,
        TimewebMailboxProvider $timeweb,
        private readonly OrgReserve $reserve,
        private readonly PersonaFactory $personas,
        private readonly BulkSenderImporter $importer,
    ) {
        $this->providers = [$beget, $regru, $timeweb];
    }

    /**
     * Сколько ящиков создать на каких доменах: по одному на домен с наименьшим занятым местом (при равном — чище),
     * пока не закрыт дефицит, не исчерпан дневной лимит, есть место под потолком домена (свой max — у засеваемого)
     * и на аккаунте домена ($accountRoom; аккаунта нет в списке — без ограничения).
     *
     * @param array<string,array{occupied:int, spam_pct:float, max?:int, account?:string}> $domains
     * @param array<string,int> $accountRoom
     * @return array<string,int>
     */
    public static function allocate(int $deficit, array $domains, int $perDay, int $perDomainMax, array $accountRoom = []): array
    {
        $left = min(max(0, $deficit), max(0, $perDay));
        $out = [];
        $taken = [];
        while ($left > 0) {
            $best = null;
            $bestKey = null;
            foreach ($domains as $d => $x) {
                $occupied = $x['occupied'] + ($out[$d] ?? 0);
                if ($occupied >= ($x['max'] ?? $perDomainMax)) {
                    continue;
                }
                $acc = $x['account'] ?? null;
                if ($acc !== null && isset($accountRoom[$acc]) && ($taken[$acc] ?? 0) >= $accountRoom[$acc]) {
                    continue;
                }
                $key = [$occupied, $x['spam_pct']];
                if ($bestKey === null || $key < $bestKey) {
                    $best = $d;
                    $bestKey = $key;
                }
            }
            if ($best === null) {
                break;
            }
            $out[$best] = ($out[$best] ?? 0) + 1;
            if (($acc = $domains[$best]['account'] ?? null) !== null) {
                $taken[$acc] = ($taken[$acc] ?? 0) + 1;
            }
            $left--;
        }

        return $out;
    }

    /**
     * @return array{target:int, working:int, revivable:int, deficit:int, live:array<string,float>, seed:string[],
     *               providers:array<string,string>, plan:array<string,int>, created:string[], errors:string[]}
     */
    public function run(bool $dryRun = false): array
    {
        $cfg = (array) config('services.mailbox_replenish', []);
        $target = max(0, (int) ($cfg['target'] ?? 90));
        $perDay = max(0, (int) ($cfg['per_day'] ?? 2));
        $perDomainMax = max(1, (int) ($cfg['per_domain_max'] ?? 8));
        $seedMax = max(0, min($perDomainMax, (int) ($cfg['seed_per_domain'] ?? 2)));
        $maxSpam = (float) ($cfg['max_spam_pct'] ?? 3);
        $minSent = max(1, (int) ($cfg['min_sent'] ?? 50));

        $health = DomainHealth::byDomain(max(1, (int) ($cfg['health_days'] ?? 7)));
        try {
            $aliasDomains = DB::table('alias_domains')->pluck('domain')->map(fn ($d) => mb_strtolower((string) $d))->flip()->all();
        } catch (\Throwable) {
            $aliasDomains = [];
        }
        $live = array_filter($health, fn ($h, $d) => !isset($aliasDomains[$d]) && DomainHealth::isLive($h, $maxSpam, $minSent), ARRAY_FILTER_USE_BOTH);
        $working = array_sum(array_column($health, 'working'));
        $revivable = array_sum(array_column($live, 'disabled'));
        $res = ['target' => $target, 'working' => $working, 'revivable' => $revivable, 'deficit' => $target - $working - $revivable,
            'live' => array_map(fn ($h) => $h['spam_pct'], $live), 'seed' => [], 'providers' => [], 'plan' => [], 'created' => [], 'errors' => []];
        $providers = array_values(array_filter($this->providers, fn (MailboxProvider $p) => $p->isConfigured()));
        if ($res['deficit'] <= 0 || $providers === []) {
            return $res;
        }

        // Кандидаты: живые домены поставщиков + засев новых доменов поставщиков.
        $candidates = [];
        foreach ($live as $d => $h) {
            $candidates[$d] = ['h' => $h, 'max' => $perDomainMax];
        }
        foreach ($providers as $p) {
            foreach ($p->seedDomains() as $d) {
                $h = $health[$d] ?? ['sent' => 0, 'spam_pct' => 0.0, 'working' => 0, 'disabled' => 0];
                if (isset($candidates[$d]) || isset($aliasDomains[$d]) || $h['sent'] >= $minSent || $h['spam_pct'] > $maxSpam) {
                    continue;
                }
                $candidates[$d] = ['h' => $h, 'max' => $seedMax];
                $res['seed'][] = $d;
            }
        }

        $domains = [];
        $owner = [];
        $accountRoom = [];
        // Ящики резерва личных ящиков делят домен с общим пулом (05.12.2026): потолок домена — по всем ящикам вместе.
        $reserveByDomain = self::reserveByDomain();
        foreach ($candidates as $d => $c) {
            if (!checkdnsrr($d, 'MX')) {
                continue;
            }
            $p = null;
            foreach ($providers as $candidate) {
                if ($candidate->manages($d)) {
                    $p = $candidate;
                    break;
                }
            }
            if ($p === null) {
                continue;
            }
            $acc = $p->account($d);
            if (!array_key_exists($acc, $accountRoom) && ($room = $p->roomLeft($d)) !== null) {
                $accountRoom[$acc] = $room;
            }
            $owner[$d] = $p;
            $res['providers'][$d] = $p->name();
            $domains[$d] = ['occupied' => $c['h']['working'] + $c['h']['disabled'] + ($reserveByDomain[$d] ?? 0), 'spam_pct' => $c['h']['spam_pct'], 'max' => $c['max'], 'account' => $acc];
        }
        $res['plan'] = self::allocate($res['deficit'], $domains, $perDay, $perDomainMax, $accountRoom);
        if ($dryRun) {
            return $res;
        }
        foreach ($res['plan'] as $d => $n) {
            for ($i = 0; $i < $n; $i++) {
                try {
                    $res['created'][] = $this->create($owner[$d], $d);
                } catch (\Throwable $e) {
                    $res['errors'][] = "{$d}: " . $e->getMessage();
                    Log::error('MailboxReplenisher: ящик не создан', ['domain' => $d, 'provider' => $owner[$d]->name(), 'error' => $e->getMessage()]);
                }
            }
        }

        return $res;
    }

    /**
     * Ящики на конкретном домене вне дефицита пула (ручной засев/проверка домена): тот же путь создания, но в пределах
     * потолка домена (засев — seed_per_domain, живой — per_domain_max) и места на аккаунте поставщика.
     *
     * @return array{created:string[], errors:string[], provider:?string, room:?int}
     */
    public function createOn(string $domain, int $count): array
    {
        $cfg = (array) config('services.mailbox_replenish', []);
        $domain = mb_strtolower(trim($domain));
        $res = ['created' => [], 'errors' => [], 'provider' => null, 'room' => null];
        $provider = null;
        foreach ($this->providers as $p) {
            if ($p->isConfigured() && $p->manages($domain)) {
                $provider = $p;
                break;
            }
        }
        if ($provider === null) {
            $res['errors'][] = "{$domain}: домен не обслуживает ни один настроенный поставщик";

            return $res;
        }
        $res['provider'] = $provider->name();
        $h = DomainHealth::byDomain(max(1, (int) ($cfg['health_days'] ?? 7)))[$domain] ?? ['sent' => 0, 'spam_pct' => 0.0, 'working' => 0, 'disabled' => 0];
        $live = DomainHealth::isLive($h, (float) ($cfg['max_spam_pct'] ?? 3), max(1, (int) ($cfg['min_sent'] ?? 50)));
        $max = $live ? max(1, (int) ($cfg['per_domain_max'] ?? 8)) : max(0, (int) ($cfg['seed_per_domain'] ?? 2));
        $left = max(0, $max - $h['working'] - $h['disabled']);
        if (($room = $provider->roomLeft($domain)) !== null) {
            $res['room'] = $room;
            $left = min($left, $room);
        }
        $n = min(max(0, $count), $left);
        if ($n < $count) {
            $res['errors'][] = "{$domain}: можно создать {$n} из {$count} (потолок домена {$max}, занято " . ($h['working'] + $h['disabled'])
                . ($room !== null ? ", место на аккаунте {$room}" : '') . ')';
        }
        for ($i = 0; $i < $n; $i++) {
            try {
                $res['created'][] = $this->create($provider, $domain);
            } catch (\Throwable $e) {
                $res['errors'][] = "{$domain}: " . $e->getMessage();
                Log::error('MailboxReplenisher: ящик не создан', ['domain' => $domain, 'provider' => $provider->name(), 'error' => $e->getMessage()]);
            }
        }

        return $res;
    }

    /**
     * Ящики домена вне общего пула (учёт здоровья доменов их не видит): свободные ящики резерва и выданные клиентам
     * личные (пул personal, рабочие). Нужны для общего потолка домена.
     *
     * @return array<string,int> домен => ящиков
     */
    private static function reserveByDomain(): array
    {
        $out = [];
        $emails = app(PersonalSenders::class)->reserveQuery()->pluck('email')->all();
        foreach (DB::connection('reports')->table('senders')->where('pool', SenderPool::PERSONAL)->where('is_active', 1)->pluck('email') as $e) {
            $emails[] = $e;
        }
        foreach ($emails as $e) {
            $d = mb_strtolower((string) substr(strrchr((string) $e, '@'), 1));
            $out[$d] = ($out[$d] ?? 0) + 1;
        }

        return $out;
    }

    /** Ролевые адреса личных ящиков: ящик подписывается именем клиента, адрес на чужую фамилию выглядел бы странно. */
    private const RESERVE_LOCALS = ['zakupki', 'snab', 'zakaz', 'snabzhenie', 'postavki', 'omts', 'mto', 'tender', 'zayavki', 'supply',
        'purchase', 'procurement', 'order', 'zakupka', 'snabgenie', 'kp', 'zapros', 'office'];

    /**
     * Резерв личных ящиков клиентов (05.12.2026): держим reserve_target свободных строк reports.reserved_emails.
     * Новые — через API поставщика на живых доменах (как пополнение пула, без доменов из гварда Mail.ru и ветки
     * «ящик на батч»), не больше reserve_per_run за прогон и per_domain_max ящиков на домен (вместе с резервом).
     *
     * @return array{free:int, target:int, plan:array<string,int>, created:string[], errors:string[]}
     */
    public function replenishReserve(bool $dryRun = false): array
    {
        $cfg = (array) config('services.mailbox_replenish', []);
        $pcfg = (array) config('services.personal_senders', []);
        $target = max(0, (int) ($pcfg['reserve_target'] ?? 10));
        // В норму идут ящики вне списка гварда Mail.ru: остальные — запас на крайний случай (их письма на Mail.ru стоят).
        $free = count(app(PersonalSenders::class)->goodReserve());
        $res = ['free' => $free, 'target' => $target, 'plan' => [], 'created' => [], 'errors' => []];
        $deficit = $target - $free;
        $providers = array_values(array_filter($this->providers, fn (MailboxProvider $p) => $p->isConfigured()));
        if ($deficit <= 0 || $providers === []) {
            return $res;
        }
        $maxSpam = (float) ($cfg['max_spam_pct'] ?? 3);
        $minSent = max(1, (int) ($cfg['min_sent'] ?? 50));
        $perDomainMax = max(1, (int) ($cfg['per_domain_max'] ?? 8));
        $health = DomainHealth::byDomain(max(1, (int) ($cfg['health_days'] ?? 7)));
        $mailru = array_flip(array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])));
        try {
            $aliasDomains = DB::table('alias_domains')->pluck('domain')->map(fn ($d) => mb_strtolower((string) $d))->flip()->all();
        } catch (\Throwable) {
            $aliasDomains = [];
        }
        $reserveByDomain = self::reserveByDomain();
        $domains = [];
        $owner = [];
        $accountRoom = [];
        // Кандидаты: живые домены и засеваемые домены поставщиков (новый домен без истории — до seed_per_domain ящиков,
        // 05.12.2026: Beget API недоступен, резерв растёт на новых доменах Timeweb/REG.RU).
        $seedMax = max(0, min($perDomainMax, (int) ($cfg['seed_per_domain'] ?? 2)));
        $cands = [];
        foreach ($health as $d => $h) {
            if (DomainHealth::isLive($h, $maxSpam, $minSent)) {
                $cands[$d] = ['h' => $h, 'max' => $perDomainMax];
            }
        }
        foreach ($providers as $p) {
            foreach ($p->seedDomains() as $d) {
                $h = $health[$d] ?? ['sent' => 0, 'spam_pct' => 0.0, 'working' => 0, 'disabled' => 0];
                if (!isset($cands[$d]) && $h['sent'] < $minSent && $h['spam_pct'] <= $maxSpam) {
                    $cands[$d] = ['h' => $h, 'max' => $seedMax];
                }
            }
        }
        foreach ($cands as $d => $c) {
            $h = $c['h'];
            if (isset($aliasDomains[$d]) || isset($mailru[$d]) || !checkdnsrr($d, 'MX')) {
                continue;
            }
            $p = null;
            foreach ($providers as $candidate) {
                if ($candidate->manages($d)) {
                    $p = $candidate;
                    break;
                }
            }
            if ($p === null) {
                continue;
            }
            $acc = $p->account($d);
            if (!array_key_exists($acc, $accountRoom) && ($room = $p->roomLeft($d)) !== null) {
                $accountRoom[$acc] = $room;
            }
            $owner[$d] = $p;
            // Ящик резерва ничего не шлёт — место на аккаунте не занимает (решение владельца 05.12.2026); выданные клиентам
            // соблюдают суточный лимит аккаунта при рассылке (SmtpServerCaps). Потолок домена — вместе с общим пулом.
            $domains[$d] = ['occupied' => $h['working'] + $h['disabled'] + ($reserveByDomain[$d] ?? 0), 'spam_pct' => $h['spam_pct'],
                'max' => $c['max'], 'account' => null];
        }
        $res['plan'] = self::allocate($deficit, $domains, max(0, (int) ($pcfg['reserve_per_run'] ?? 4)), $perDomainMax, $accountRoom);
        if ($dryRun) {
            return $res;
        }
        foreach ($res['plan'] as $d => $n) {
            for ($i = 0; $i < $n; $i++) {
                try {
                    $res['created'][] = $this->createReserve($owner[$d], $d);
                } catch (\Throwable $e) {
                    $res['errors'][] = "{$d}: " . $e->getMessage();
                    Log::error('MailboxReplenisher: ящик резерва не создан', ['domain' => $d, 'provider' => $owner[$d]->name(), 'error' => $e->getMessage()]);
                }
            }
        }

        return $res;
    }

    /**
     * Ящики резерва на заданном домене сверх цели (ручной запрос владельца, 11.12.2026: «2 ящика на stroy-lift.ru в
     * резерв»). Проверки домена — как у пополнения: обслуживает настроенный поставщик, есть MX, не домен гварда Mail.ru
     * и не домен «ящика на батч», не выше потолка домена (общий пул + резерв).
     *
     * @return array{plan:int, created:list<string>, errors:list<string>}
     */
    public function addReserve(string $domain, int $count, bool $dryRun = false): array
    {
        $d = mb_strtolower(trim($domain));
        $res = ['plan' => 0, 'created' => [], 'errors' => []];
        $p = null;
        foreach ($this->providers as $candidate) {
            if ($candidate->isConfigured() && $candidate->manages($d)) {
                $p = $candidate;
                break;
            }
        }
        $mailru = array_map('mb_strtolower', (array) config('services.email_dispatch.mailru_blocked_sender_domains', []));
        try {
            $alias = DB::table('alias_domains')->where('domain', $d)->exists();
        } catch (\Throwable) {
            $alias = false;
        }
        $why = match (true) {
            $p === null => 'домен не обслуживает ни один настроенный поставщик',
            !checkdnsrr($d, 'MX') => 'у домена нет MX',
            in_array($d, $mailru, true) => 'домен в стоп-листе гварда Mail.ru',
            $alias => 'домен ветки «ящик на батч»',
            default => null,
        };
        if ($why !== null) {
            $res['errors'][] = "{$d}: {$why}";

            return $res;
        }
        $cfg = (array) config('services.mailbox_replenish', []);
        $h = DomainHealth::byDomain(max(1, (int) ($cfg['health_days'] ?? 7)))[$d] ?? ['working' => 0, 'disabled' => 0];
        $occupied = $h['working'] + $h['disabled'] + (self::reserveByDomain()[$d] ?? 0);
        $room = max(0, max(1, (int) ($cfg['per_domain_max'] ?? 8)) - $occupied);
        $res['plan'] = min(max(0, $count), $room);
        if ($res['plan'] < $count) {
            $res['errors'][] = "{$d}: на домене занято {$occupied}, потолок " . (int) ($cfg['per_domain_max'] ?? 8) . " — можно {$res['plan']}";
        }
        if ($dryRun) {
            return $res;
        }
        for ($i = 0; $i < $res['plan']; $i++) {
            try {
                $res['created'][] = $this->createReserve($p, $d);
            } catch (\Throwable $e) {
                $res['errors'][] = "{$d}: " . $e->getMessage();
            }
        }

        return $res;
    }

    private function createReserve(MailboxProvider $provider, string $domain): string
    {
        $taken = [];
        foreach ($provider->mailboxes($domain) as $local) {
            $taken[mb_strtolower((string) $local)] = true;
        }
        foreach (DB::connection('reports')->table('senders')->where('email', 'like', '%@' . $domain)->pluck('email') as $e) {
            $taken[mb_strtolower(strstr((string) $e, '@', true))] = true;
        }
        foreach (DB::connection('reports')->table('reserved_emails')->where('email', 'like', '%@' . $domain)->pluck('email') as $e) {
            $taken[mb_strtolower(strstr((string) $e, '@', true))] = true;
        }
        // Сначала все ролевые имена без номера (zakupki, snab, zakaz…), номер — только когда имена кончились.
        $local = null;
        for ($n = 0; $n < 10 && $local === null; $n++) {
            foreach (self::RESERVE_LOCALS as $base) {
                $cand = $n === 0 ? $base : $base . ($n + 1);
                if (!isset($taken[$cand])) {
                    $local = $cand;
                    break;
                }
            }
        }
        $local ??= 'zakupki' . random_int(100, 999);
        $password = $provider->password();
        [$smtpHost, $smtpPort] = array_pad(explode(':', $provider->smtp($domain), 2), 2, '465');
        [$imapHost, $imapPort] = array_pad(explode(':', $provider->imap($domain), 2), 2, '993');
        $provider->createMailbox($domain, $local, $password);
        $email = $local . '@' . $domain;
        try {
            DB::connection('reports')->table('reserved_emails')->insert([
                'email' => $email, 'smtp_server' => $smtpHost, 'smtp_port' => (int) $smtpPort, 'imap_server' => $imapHost, 'imap_port' => (int) $imapPort,
                'username' => $email, 'password' => $password, 'encryption' => 'ssl', 'is_assigned' => 0, 'is_active' => 1,
                'notes' => 'резерв личных ящиков, ' . $provider->name(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            try {
                $provider->dropMailbox($domain, $local);
            } catch (\Throwable) {
            }
            throw $e;
        }
        Log::info('MailboxReplenisher: ящик резерва создан', ['email' => $email, 'provider' => $provider->name()]);

        return $email;
    }

    private function create(MailboxProvider $provider, string $domain): string
    {
        if (!SenderPool::hasColumn()) {
            throw new RuntimeException('Нет колонки reports.senders.pool — нужна миграция.');
        }
        $org = $this->reserve->pickLeastRecentlyUsed() ?? throw new RuntimeException('Резерв организаций пуст');

        // Занятые адреса: ящики домена у поставщика (в т.ч. заведённые вручную) и отправители на домене.
        $taken = [];
        foreach ($provider->mailboxes($domain) as $local) {
            $taken[mb_strtolower($local . '@' . $domain)] = true;
        }
        foreach (DB::connection('reports')->table('senders')->where('email', 'like', '%@' . $domain)->pluck('email') as $e) {
            $taken[mb_strtolower((string) $e)] = true;
        }
        $persona = $this->personas->make($domain, $taken);
        $password = $provider->password();
        $phone = PersonaFactory::legendPhone($org->phone, (string) $org->inn);

        $provider->createMailbox($domain, $persona['local'], $password);
        try {
            $res = $this->importer->importBlocks([[
                'email' => $persona['email'], 'password' => $password, 'user' => $persona['email'],
                'smtp' => $provider->smtp($domain), 'imap' => $provider->imap($domain),
                'name' => $persona['display_name'], 'fullname' => $persona['full_name'], 'phone' => $phone,
                'company' => OrgReserve::displayName((string) $org->name), 'inn' => $org->inn, 'kpp' => $org->kpp, 'ogrn' => $org->ogrn,
                'address' => $org->legal_address, 'company_phone' => $phone, 'director' => $org->director_name,
                'sender_overrides' => ['pool' => SenderPool::MAIN, 'daily_limit' => max(1, (int) config('services.email_warmup.start', 30))],
            ]]);
            $row = $res['rows'][0] ?? [];
            if (($row['status'] ?? '') !== 'created') {
                throw new RuntimeException('Отправитель не создан: ' . ($row['message'] ?? '?'));
            }
        } catch (\Throwable $e) {
            try {
                $provider->dropMailbox($domain, $persona['local']);
            } catch (\Throwable $drop) {
                Log::warning('MailboxReplenisher: откат ящика не удался', ['email' => $persona['email'], 'error' => $drop->getMessage()]);
            }
            throw $e;
        }
        $this->reserve->markUsed((int) $org->id);
        Log::info('MailboxReplenisher: ящик создан', ['email' => $persona['email'], 'provider' => $provider->name(),
            'sender_id' => $row['sender_id'] ?? null, 'org' => $org->inn]);

        return $persona['email'];
    }
}
