<?php

namespace App\Services\Senders;

use App\Support\Mail\MailService;
use App\Support\Senders\SenderPool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Автомат «домен ящиков → почтовая служба получателя» (решение владельца 17.12.2026, вместо ручного списка Mail.ru).
 *
 * Один и тот же домен у разных служб живёт по-разному: Mail.ru отклоняет письма старых .ru-доменов, Яндекс их принимает,
 * зато молча кладёт в «Спам» письма доменов Sprinthost (отказов ноль, ответов вдвое меньше). Каждую ночь пара «домен →
 * служба» оценивается по трём признакам: спам-отказы, доля ответов против других наших доменов у той же службы,
 * контрольные письма (emails:route-probe). Отказ «(ultimately generated from …)» — отклонена копия, которую поставщик
 * пересылает на другой ящик; само письмо он получил и отвечает, поэтому такие отказы не считаем (17.12.2026: 320 «отказов
 * REG.RU» дали 6 таких адресов). Плохая пара — пауза 14 дней, повторно — 30; после паузы — проба на небольшом числе
 * поставщиков и возврат. Паузы исполняет готовый механизм SenderPauses (ключ route:<домен>): его учитывают план дня,
 * мониторинг, запись писем и диспетчер.
 *
 * Режимы (EMAILS_ROUTE_GUARD): watch — только считает и показывает, работает ручной список Mail.ru; on — управляет.
 * Домены ветки «ящик на батч» только показываются (решение владельца).
 */
class MailRoutes
{
    private const CONN = 'reports';
    public const SNAPSHOT = 'mail:routes:snapshot';

    /** Службы, из-за которых домен не годится личным ящикам и пополнению: у них большая часть поставщиков. */
    private const MAJOR = ['mailru', 'yandex'];

    public static function mode(): string
    {
        $m = (string) config('services.email_routes.mode', 'watch');

        return in_array($m, ['off', 'watch', 'on'], true) ? $m : 'watch';
    }

    /** @return array<int,string> домены, с которых письма на Mail.ru или Яндекс остановлены */
    public static function dirtyDomains(): array
    {
        if (self::mode() !== 'on') {
            return self::manualMailru();
        }

        return DB::table('mail_routes')->whereIn('service', self::MAJOR)->whereIn('status', ['paused', 'trial'])
            ->distinct()->pluck('sender_domain')->all();
    }

    /** @return array<int,string> */
    public static function manualMailru(): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($d) => mb_strtolower(trim((string) $d)),
            (array) config('services.email_dispatch.mailru_blocked_sender_domains', [])))));
    }

    /**
     * Оценка и (в режиме on) управление.
     *
     * @return array<string,mixed> снимок для админки
     */
    public function run(bool $dry = false): array
    {
        $cfg = (array) config('services.email_routes', []);
        $apply = self::mode() === 'on' && !$dry;
        $now = now();

        $routes = $this->routes($apply);
        $watchOnly = $this->watchOnly();
        $boxes = $this->workingMailboxes();
        $probes = $this->lastProbes();
        $stats = $this->stats((int) ($cfg['window_days'] ?? 21), $routes);
        foreach ($routes as $r) {
            $stats[$r->service] ??= [];
        }

        $suppliers = $this->suppliersByService();
        $workDays = max(1, (int) ($cfg['window_days'] ?? 21) * 5 / 7);

        $services = [];
        $changes = [];
        foreach ($stats as $service => $byDomain) {
            // Пары на паузе и пробе видны и без свежих писем.
            $stopped = [];
            $trials = 0;
            foreach ($routes as $r) {
                if ($r->service === $service && $r->status !== 'active') {
                    $stopped[$r->sender_domain] = true;
                    $byDomain[$r->sender_domain] ??= ['n' => 0, 'spam' => 0, 'aged' => 0, 'replied' => 0];
                    $trials += $r->status === 'trial' ? 1 : 0;
                }
            }
            $letters = array_sum(array_column($byDomain, 'n'));
            // Ящик пишет поставщику раз в 7 дней: чтобы разнести письма службы в день, ящиков нужно не меньше этого (с запасом ×1,5).
            $own = array_sum(array_column(array_diff_key($byDomain, $watchOnly), 'n')) / $workDays;
            $need = (int) ceil(1.5 * $own * 7 / max(1, count($suppliers[$service] ?? [])));
            $j = self::judge($byDomain, $watchOnly, $probes[$service] ?? [], $boxes, $stopped,
                ['min_mailboxes' => max((int) ($cfg['min_mailboxes'] ?? 5), $need)] + $cfg);
            foreach ($j['rows'] as $domain => $row) {
                $route = $routes[$domain . '|' . $service] ?? null;
                $next = isset($watchOnly[$domain]) ? null
                    : self::transition($route, $row, $probes[$service][$domain] ?? [], $trials, $now, $cfg);
                if ($next !== null) {
                    $changes[] = ['domain' => $domain, 'service' => $service, 'from' => $route->status ?? 'active', 'to' => $next['status'], 'reason' => $next['reason']];
                    $trials += $next['status'] === 'trial' ? 1 : 0;
                    if ($apply) {
                        DB::table('mail_routes')->updateOrInsert(['sender_domain' => $domain, 'service' => $service],
                            $next + ['changed_at' => $now, 'updated_at' => $now] + ($route ? [] : ['created_at' => $now]));
                    }
                }
                $status = $next['status'] ?? ($route->status ?? 'active');
                unset($j['rows'][$domain]['spam_to']);
                $j['rows'][$domain] += ['boxes' => $boxes[$domain] ?? 0, 'watch_only' => isset($watchOnly[$domain]),
                    'probe' => ($probes[$service][$domain] ?? [])[0] ?? null, 'status' => $status,
                    'until' => $next !== null ? ($next['paused_until'] ?? null) : ($route->paused_until ?? null),
                    'why' => $next['reason'] ?? ($status !== 'active' ? $route->reason : $row['reason'])];
            }
            $services[$service] = $j + ['letters' => $letters];
        }
        uasort($services, fn ($a, $b) => $b['letters'] <=> $a['letters']);

        $snapshot = ['at' => $now->toIso8601String(), 'mode' => $dry ? 'watch' : self::mode(), 'services' => $services, 'changes' => $changes,
            'enforced' => $apply ? $this->enforce($suppliers, (int) ($cfg['trial_suppliers'] ?? 15)) : null];
        if (!$dry) {
            Cache::forever(self::SNAPSHOT, $snapshot);
        }

        return $snapshot;
    }

    /**
     * Оценка доменов у одной почтовой службы.
     *
     * @param array<string,array{n:int,spam:int,aged:int,replied:int,spam_to?:array<int,string>}> $byDomain письма за окно;
     *        aged/replied — у которых было время на ответ; spam_to — адреса, чьи серверы отклонили письмо как спам
     * @param array<string,true> $watchOnly домены, которые только показываем (в эталон не входят)
     * @param array<string,array<int,string>> $probes домен → результаты контрольных писем, последние первыми
     * @param array<string,int> $boxes рабочих ящиков общего пула на домене
     * @param array<string,true> $stopped уже на паузе или пробе
     * @return array{closed:bool, bench:?float, rows:array<string,array<string,mixed>>, short:bool}
     */
    public static function judge(array $byDomain, array $watchOnly, array $probes, array $boxes, array $stopped, array $cfg): array
    {
        $spamPct = (float) ($cfg['spam_pct'] ?? 5);
        $rows = [];
        foreach ($byDomain as $d => $s) {
            $share = $s['n'] > 0 ? 100 * $s['spam'] / $s['n'] : 0.0;
            $rows[$d] = $s + ['spam_pct' => round($share, 1), 'reply_pct' => $s['aged'] > 0 ? round(100 * $s['replied'] / $s['aged'], 1) : null,
                'verdict' => 'ok', 'reason' => null];
            // Отказы одного-двух адресов — их личный фильтр, а не решение службы.
            if ($s['n'] >= (int) ($cfg['min_letters_spam'] ?? 8) && count(array_unique($s['spam_to'] ?? [])) >= 3 && $share >= $spamPct) {
                $rows[$d]['verdict'] = 'bad';
                $rows[$d]['reason'] = sprintf('отклоняют как спам: %d из %d', $s['spam'], $s['n']);
            }
        }

        // Служба отказывает почти всем нашим доменам: смена ящика не поможет, паузы бессмысленны.
        $n = array_sum(array_column($byDomain, 'n'));
        $spam = array_sum(array_column($byDomain, 'spam'));
        $refusers = count(array_unique(array_merge([], ...array_values(array_map(fn ($s) => $s['spam_to'] ?? [], $byDomain)))));
        $clean = array_filter($rows, fn ($r) => $r['n'] >= 15 && $r['spam_pct'] < $spamPct);
        if ($n >= 30 && $spam / $n >= 0.15 && $refusers >= 3 && $clean === []) {
            foreach ($rows as $d => $r) {
                $rows[$d]['verdict'] = 'ok';
            }

            return ['closed' => true, 'bench' => null, 'rows' => $rows, 'short' => false];
        }

        // Тихий «Спам»: ответов значимо меньше, чем с остальных наших доменов у этой же службы. Самый слабый выбывает
        // из эталона, и сравнение повторяется — иначе плохие домены занижают эталон друг другу.
        $minAged = (int) ($cfg['min_letters_reply'] ?? 40);
        do {
            $worst = null;
            foreach ($rows as $d => $r) {
                if ($r['verdict'] === 'bad' || $r['aged'] < $minAged) {
                    continue;
                }
                [$bn, $br, $bd] = self::benchmark($rows, $watchOnly, (string) $d);
                if (($probes[$d][0] ?? null) === 'inbox') {
                    continue; // контрольное письмо дошло: редкие ответы — не «Спам» (tocorpmail.site после переезда на Beget, 17.12.2026)
                }
                if ($bn < 300 || $bd < 3 || $br / $bn < 0.08) {
                    continue; // сравнивать не с чем: один-два домена — не «обычная» доля ответов службы
                }
                $p = $r['replied'] / $r['aged'];
                $b = $br / $bn;
                $pool = ($r['replied'] + $br) / ($r['aged'] + $bn);
                $z = ($b - $p) / sqrt(max(1e-9, $pool * (1 - $pool) * (1 / $r['aged'] + 1 / $bn)));
                $silent = $p <= (float) ($cfg['reply_ratio'] ?? 0.65) * $b && $z >= (float) ($cfg['reply_z'] ?? 2.6);
                $seen = array_slice($probes[$d] ?? [], 0, 2) === ['spam', 'spam'] && $p < 0.85 * $b;
                if (($silent || $seen) && ($worst === null || $z > $worst[1])) {
                    $worst = [$d, $z, sprintf('отвечают %s%% против %s%% с других доменов', self::num(100 * $p), self::num(100 * $b))
                        . ($seen ? ', контрольные письма в «Спаме»' : '')];
                }
            }
            if ($worst !== null) {
                $rows[$worst[0]]['verdict'] = 'bad';
                $rows[$worst[0]]['reason'] = $worst[2];
            }
        } while ($worst !== null);
        [$bn, $br] = self::benchmark($rows, $watchOnly, null);
        $bench = $bn >= 150 ? round(100 * $br / $bn, 1) : null;

        // Не оставить службу без отправителей: минимум доменов и ящиков продолжают писать, даже если они не идеальны.
        $usable = fn (string $d) => !isset($watchOnly[$d]) && ($boxes[$d] ?? 0) > 0 && !isset($stopped[$d]);
        $free = [];
        foreach ($boxes as $d => $c) {
            if ($usable((string) $d) && ($rows[$d]['verdict'] ?? 'ok') !== 'bad') {
                $free[$d] = $c;
            }
        }
        $bad = array_filter($rows, fn ($r, $d) => $r['verdict'] === 'bad' && $usable((string) $d), ARRAY_FILTER_USE_BOTH);
        uasort($bad, fn ($a, $b) => [$a['spam_pct'], -($a['reply_pct'] ?? 0)] <=> [$b['spam_pct'], -($b['reply_pct'] ?? 0)]);
        $short = false;
        foreach (array_keys($bad) as $d) {
            if (count($free) >= (int) ($cfg['min_domains'] ?? 2) && array_sum($free) >= (int) ($cfg['min_mailboxes'] ?? 5)) {
                break;
            }
            $rows[$d]['verdict'] = 'kept';
            $rows[$d]['reason'] .= '; оставлен: иначе службе почти некому писать';
            $free[$d] = $boxes[$d];
            $short = true;
        }

        return ['closed' => false, 'bench' => $bench, 'rows' => $rows, 'short' => $short];
    }

    /** @return array{0:int,1:int,2:int} письма, ответы и число эталонных доменов службы, кроме $except */
    private static function benchmark(array $rows, array $watchOnly, ?string $except): array
    {
        $n = $r = $domains = 0;
        foreach ($rows as $d => $x) {
            if ($d !== $except && $x['verdict'] !== 'bad' && !isset($watchOnly[$d])) {
                $n += $x['aged'];
                $r += $x['replied'];
                $domains += $x['aged'] >= 15 ? 1 : 0;
            }
        }

        return [$n, $r, $domains];
    }

    /**
     * Следующее состояние пары или null — без изменений.
     *
     * @param object|null $route строка mail_routes (null — пара ещё ни разу не останавливалась)
     * @param array<int,string> $probes результаты контрольных писем, последние первыми
     * @return array<string,mixed>|null
     */
    public static function transition(?object $route, array $row, array $probes, int $trials, Carbon $now, array $cfg): ?array
    {
        $pause = function (string $reason) use ($route, $now, $cfg): array {
            // Давняя остановка (больше 90 дней без повторов) не делает новую «повторной».
            $recent = $route !== null && $route->changed_at !== null && Carbon::parse($route->changed_at)->gt($now->copy()->subDays(90));
            $strikes = ($recent ? (int) $route->strikes : 0) + 1;

            return ['status' => 'paused', 'strikes' => $strikes, 'trial_started_at' => null, 'reason' => mb_substr($reason, 0, 255),
                'paused_until' => $now->copy()->addDays((int) ($strikes > 1 ? ($cfg['pause_again_days'] ?? 30) : ($cfg['pause_days'] ?? 14)))->toDateTimeString()];
        };
        $status = $route->status ?? 'active';

        if ($status === 'active') {
            return $row['verdict'] === 'bad' ? $pause((string) $row['reason']) : null;
        }
        if ($status === 'paused') {
            if ($route->paused_until !== null && Carbon::parse($route->paused_until)->gt($now)) {
                return null;
            }
            if (($probes[0] ?? null) === 'spam') {
                return $pause('контрольное письмо снова в «Спаме»');
            }
            if ($trials >= (int) ($cfg['max_trials'] ?? 3)) {
                return null; // ждёт очереди: не открываем службу сразу всем подозрительным доменам
            }

            return ['status' => 'trial', 'trial_started_at' => $now->toDateTimeString(), 'stats_from' => $now->toDateString(),
                'paused_until' => null, 'reason' => 'проба после паузы'];
        }

        // Проба: в оценке письма только с её начала (stats_from).
        if ($row['spam'] >= 2) {
            return $pause(sprintf('проба: отклонили %d из %d', $row['spam'], $row['n']));
        }
        if (($probes[0] ?? null) === 'spam') {
            return $pause('проба: контрольное письмо в «Спаме»');
        }
        $days = $route->trial_started_at !== null ? Carbon::parse($route->trial_started_at)->diffInDays($now) : 0;
        if ($row['n'] >= (int) ($cfg['trial_letters'] ?? 10) && $days >= 3) {
            return ['status' => 'active', 'trial_started_at' => null, 'paused_until' => null,
                'reason' => sprintf('проба прошла: писем %d, отказов %d', $row['n'], $row['spam'])];
        }

        return null;
    }

    /**
     * Паузы «поставщик × домен» и снятие писем, уже стоящих в очереди (иначе ждали бы конца паузы). Отменённое письмо
     * освобождает пару «позиция × поставщик»: план дня спросит с другого домена (как у прежнего гварда Mail.ru).
     *
     * @param array<string,array<int,string>> $byService служба → поставщик → адрес
     * @return array{pairs:int, cancelled:int}
     */
    private function enforce(array $byService, int $trialSuppliers): array
    {
        $db = DB::connection(self::CONN);
        $now = now()->startOfSecond();
        $until = $now->copy()->addDays(3)->toDateTimeString(); // продлевается каждую ночь; автомат встал — пауза кончится сама
        $pairs = $cancelled = 0;
        foreach (DB::table('mail_routes')->whereIn('status', ['paused', 'trial'])->get() as $r) {
            $targets = $byService[$r->service] ?? [];
            if ($r->status === 'trial') {
                $ids = array_keys($targets);
                usort($ids, fn ($a, $b) => crc32($r->sender_domain . ':' . $a) <=> crc32($r->sender_domain . ':' . $b));
                $targets = array_diff_key($targets, array_flip(array_slice($ids, 0, $trialSuppliers)));
            }
            $rows = [];
            foreach ($targets as $id => $email) {
                $rows[] = ['supplier_id' => $id, 'pause_key' => 'route:' . $r->sender_domain, 'recipient_email' => $email, 'scope' => 'domain',
                    'sender_id' => null, 'sender_domain' => $r->sender_domain, 'signals' => 1, 'paused_until' => $until, 'last_signal_at' => $now,
                    'last_reason' => mb_substr(MailService::label((string) $r->service) . ': ' . $r->reason, 0, 255), 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                $db->table('supplier_sender_pauses')->upsert($chunk, ['supplier_id', 'pause_key'],
                    ['recipient_email', 'paused_until', 'last_signal_at', 'last_reason', 'updated_at']);
                $cancelled += $db->table('email_queue as q')->join('senders as s', 's.id', '=', 'q.sender_id')
                    ->where('q.status', 'pending')->whereIn('q.supplier_id', array_column($chunk, 'supplier_id'))
                    ->whereRaw("LOWER(SUBSTRING_INDEX(s.email, '@', -1)) = ?", [$r->sender_domain])
                    ->update(['q.status' => 'cancelled', 'q.error_message' => 'mail route: domain paused for recipient service', 'q.updated_at' => $now]);
            }
            $pairs += count($rows);
        }
        // Возвращённые пары и паузы прежнего ручного списка — снять сразу, не дожидаясь срока.
        $db->table('supplier_sender_pauses')->where('pause_key', 'like', 'mailru:%')->delete();
        $db->table('supplier_sender_pauses')->where('pause_key', 'like', 'route:%')->where('updated_at', '<', $now)->delete();

        return ['pairs' => $pairs, 'cancelled' => $cancelled];
    }

    /** @return array<string,array<int,string>> служба → поставщик → адрес */
    private function suppliersByService(): array
    {
        $out = [];
        foreach (DB::connection(self::CONN)->table('suppliers')->where('is_active', 1)->where('notify_email', 1)->where('email', 'like', '%@%')->get(['id', 'email']) as $s) {
            $out[MailService::of((string) $s->email)][(int) $s->id] = mb_strtolower(trim((string) $s->email));
        }

        return $out;
    }

    /** @return array<string,object> «домен|служба» → строка mail_routes; ручной список Mail.ru — начальное состояние */
    private function routes(bool $persist): array
    {
        $out = [];
        foreach (DB::table('mail_routes')->get() as $r) {
            $out[$r->sender_domain . '|' . $r->service] = $r;
        }
        if ($out !== []) {
            return $out;
        }
        $now = now();
        foreach (self::manualMailru() as $d) {
            $row = ['sender_domain' => $d, 'service' => 'mailru', 'status' => 'paused', 'strikes' => 1,
                'paused_until' => $now->copy()->addDays(14)->toDateTimeString(), 'trial_started_at' => null, 'stats_from' => null,
                'reason' => 'из ручного списка', 'changed_at' => $now->toDateTimeString()];
            if ($persist) {
                DB::table('mail_routes')->insert($row + ['created_at' => $now, 'updated_at' => $now]);
            }
            $out[$d . '|mailru'] = (object) $row;
        }

        return $out;
    }

    /** @return array<string,true> домены ветки «ящик на батч» и заданные в настройке */
    private function watchOnly(): array
    {
        $alias = DB::connection(self::CONN)->table('senders')->where('pool', SenderPool::ALIAS)
            ->selectRaw("DISTINCT LOWER(SUBSTRING_INDEX(email, '@', -1)) d")->pluck('d')->all();

        return array_fill_keys(array_merge($alias, array_map('mb_strtolower', (array) config('services.email_routes.watch_only', []))), true);
    }

    /** @return array<string,int> рабочих ящиков общего пула на домене */
    private function workingMailboxes(): array
    {
        return array_map('intval', SenderPool::onlyMain(DB::connection(self::CONN)->table('senders'))->where('is_active', 1)->where('sending_disabled', 0)
            ->selectRaw("LOWER(SUBSTRING_INDEX(email, '@', -1)) d, COUNT(*) c")->groupBy('d')->pluck('c', 'd')->all());
    }

    /** @return array<string,array<string,array<int,string>>> служба → домен → результаты, последние первыми (2 недели: старше — уже не показатель) */
    private function lastProbes(): array
    {
        $out = [];
        foreach (DB::table('mail_route_probes')->whereIn('result', ['inbox', 'spam'])->where('sent_at', '>=', now()->subDays(15))
            ->orderByDesc('sent_at')->orderByDesc('id')->get(['service', 'sender_domain', 'result']) as $p) {
            $out[$p->service][$p->sender_domain][] = $p->result;
        }

        return $out;
    }

    /**
     * Письма, спам-отказы и ответы за окно: служба → домен → {n, spam, aged, replied}. У возвращённой пары — только с stats_from.
     *
     * @param array<string,object> $routes
     * @return array<string,array<string,array{n:int,spam:int,aged:int,replied:int}>>
     */
    private function stats(int $days, array $routes): array
    {
        $db = DB::connection(self::CONN);
        $since = now()->subDays($days);
        $aged = now()->subDays(2)->toDateTimeString();
        $out = [];
        $skip = fn (string $d, string $svc, string $day) => in_array($svc, [MailService::OWN, MailService::DEAD, MailService::UNKNOWN], true)
            || (($from = $routes[$d . '|' . $svc]->stats_from ?? null) !== null && $day < (string) $from);

        foreach ($db->table('email_queue')->where('sent_at', '>=', $since)
            ->selectRaw("LOWER(SUBSTRING_INDEX(from_email, '@', -1)) fd, LOWER(SUBSTRING_INDEX(to_email, '@', -1)) td, DATE(sent_at) day, COUNT(*) n,
                SUM(sent_at < ?) aged, SUM(sent_at < ? AND replied_at IS NOT NULL) replied", [$aged, $aged])
            ->groupBy('fd', 'td', 'day')->get() as $r) {
            $svc = MailService::of((string) $r->td);
            if ($skip($r->fd, $svc, (string) $r->day)) {
                continue;
            }
            $x = $out[$svc][$r->fd] ?? ['n' => 0, 'spam' => 0, 'aged' => 0, 'replied' => 0];
            $out[$svc][$r->fd] = ['n' => $x['n'] + (int) $r->n, 'spam' => 0, 'aged' => $x['aged'] + (int) $r->aged, 'replied' => $x['replied'] + (int) $r->replied];
        }
        foreach ($db->table('unidentified_emails as u')->join('senders as s', 's.id', '=', 'u.sender_id')
            ->where('u.reason', 'bounce')->where('u.bounce_reason', 'spam')->where('u.created_at', '>=', $since)->whereNotNull('u.failed_recipient')
            ->selectRaw("LOWER(SUBSTRING_INDEX(s.email, '@', -1)) fd, LOWER(u.failed_recipient) fr, DATE(u.created_at) day, COUNT(*) c")
            ->groupBy('fd', 'fr', 'day')->get() as $r) {
            $svc = MailService::of((string) $r->fr);
            if (!$skip($r->fd, $svc, (string) $r->day) && isset($out[$svc][$r->fd])) {
                $out[$svc][$r->fd]['spam'] += (int) $r->c;
                $out[$svc][$r->fd]['spam_to'][] = (string) $r->fr;
            }
        }

        return $out;
    }

    private static function num(float $x): string
    {
        return rtrim(rtrim(number_format($x, 1, ',', ''), '0'), ',');
    }
}
