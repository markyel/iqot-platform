<?php

namespace App\Console\Commands;

use App\Models\Reports\Sender;
use App\Services\Senders\RelayHttpMailer;
use App\Support\Mail\MailService;
use App\Support\Mail\TestMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;

/**
 * Контрольные письма по доменам ящиков (раз в неделю): «Входящие» или «Спам» в наших контрольных ящиках.
 *
 * Шлём не служебный текст, а последнее настоящее письмо домена: 17.12.2026 eespc.ru со служебной проверкой попал в «Спам»,
 * а с обычным запросом — во «Входящие». Письмо ищем по Message-ID. Итог — mail_route_probes, его читает emails:route-guard.
 */
class RouteProbe extends Command
{
    protected $signature = 'emails:route-probe
        {--domains= : только эти домены, через запятую}
        {--pause=20 : пауза между письмами, секунд}
        {--wait=180 : сколько ждать доставки, секунд}';

    protected $description = 'Почта: контрольные письма с каждого домена — «Входящие» или «Спам»';

    private const CONN = 'reports';

    public function handle(): int
    {
        $boxes = array_values(array_filter((array) config('services.delivery_probe.mailboxes', []), fn ($b) => !empty($b['user']) && !empty($b['password'])));
        if ($boxes === []) {
            $this->error('Не задан контрольный ящик: DELIVERY_PROBE_IMAP_USER / DELIVERY_PROBE_IMAP_PASSWORD');

            return self::FAILURE;
        }
        $only = array_filter(array_map(fn ($d) => mb_strtolower(trim($d)), explode(',', (string) $this->option('domains'))));
        $relay = new RelayHttpMailer();
        $letters = $this->letters($only);
        $sent = [];
        foreach ($boxes as $box) {
            $to = mb_strtolower(trim((string) $box['user']));
            if (!TestMode::allows($to)) {
                $this->warn("Тестовый режим: {$to} нет в EMAILS_TEST_RECIPIENTS");
                continue;
            }
            $service = MailService::of($to);
            $this->info(MailService::label($service) . ': доменов ' . count($letters));
            foreach ($letters as $domain => [$s, $q]) {
                if (!$relay->handlesSender((int) $s->id)) {
                    continue; // мимо релея не шлём: светится IP прода
                }
                $mid = bin2hex(random_bytes(16)) . '@' . $domain;
                $row = ['sender_domain' => $domain, 'service' => $service, 'sender_id' => (int) $s->id, 'message_id' => $mid,
                    'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()];
                try {
                    $relay->send([
                        'smtp_server' => (string) $s->smtp_server, 'smtp_port' => (int) ($s->smtp_port ?: 465),
                        'smtp_user' => (string) ($s->smtp_user ?: $s->email), 'smtp_password' => (string) $s->smtp_password,
                        'smtp_encryption' => (string) ($s->smtp_encryption ?: 'ssl'),
                        'from_email' => (string) $s->email,
                        'from_name' => trim(preg_replace('/["\'`\\\\]/', '', (string) ($s->sender_full_name ?: $s->sender_name ?: ''))) ?: null,
                        'to_email' => $to, 'subject' => trim(preg_replace('/\s+/u', ' ', (string) $q->subject)), 'body_html' => (string) $q->body_html,
                        'body_text' => trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</(p|div|tr|li)>~i', "\n", (string) $q->body_html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                        'message_id' => '<' . $mid . '>', 'reply_to' => (string) $s->email, 'attachments' => [],
                        'verify_cert' => $s->smtp_server === 'smtp.beget.com',
                    ], (int) $q->id);
                    $row['relay'] = $relay->usedRelay;
                    $sent[$mid] = [$domain, $service];
                } catch (\Throwable $e) {
                    $row += ['result' => 'error', 'note' => mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 255)];
                    $this->warn("  {$domain}: " . $row['note']);
                }
                DB::table('mail_route_probes')->insert($row);
                sleep(max(0, (int) $this->option('pause'))); // частые входы подряд хостинги принимают за подбор пароля
            }
        }
        if ($sent === []) {
            return self::SUCCESS;
        }
        sleep(max(30, (int) $this->option('wait')));

        $found = [];
        $unread = []; // службы, чей контрольный ящик не прочитался: это не «письма пропали», итогов по ним не пишем
        foreach ($boxes as $box) {
            try {
                $found += $this->folders($box, array_keys($sent));
            } catch (\Throwable $e) {
                $service = MailService::of(mb_strtolower(trim((string) $box['user'])));
                $unread[$service] = true;
                $this->warn('Контрольный ящик ' . MailService::label($service) . ' не читается: ' . mb_substr($e->getMessage(), 0, 150));
            }
        }
        foreach ($sent as $mid => [$domain, $service]) {
            if (isset($unread[$service])) {
                continue;
            }
            $result = $found[$mid] ?? 'missing';
            DB::table('mail_route_probes')->where('message_id', $mid)->update(['result' => $result, 'updated_at' => now()]);
            $this->line(sprintf('  %-8s %-20s %s', MailService::label($service), $domain, ['inbox' => 'Входящие', 'spam' => 'СПАМ', 'missing' => 'не найдено'][$result]));
        }

        return $unread === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string,array{0:object,1:object}> домен → [ящик, его последнее письмо] */
    private function letters(array $only): array
    {
        $db = DB::connection(self::CONN);
        $last = $db->table('email_queue as q')->join('senders as s', 's.id', '=', 'q.sender_id')
            ->where('s.is_active', 1)->where('s.sending_disabled', 0)->where('q.sent_at', '>=', now()->subDays(14))
            ->selectRaw("LOWER(SUBSTRING_INDEX(s.email, '@', -1)) d, MAX(q.id) id")->groupBy('d')->pluck('id', 'd')->all();
        $out = [];
        foreach ($last as $domain => $id) {
            if ($only !== [] && !in_array($domain, $only, true)) {
                continue;
            }
            $q = $db->table('email_queue')->find($id);
            $s = $q ? Sender::query()->find($q->sender_id) : null;
            if ($s !== null && trim((string) $q->body_html) !== '') {
                $out[(string) $domain] = [$s, $q];
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string,string> Message-ID → inbox | spam */
    private function folders(array $box, array $mids): array
    {
        [$host, $port] = array_pad(explode(':', (string) ($box['imap'] ?? 'imap.yandex.ru:993')), 2, '993');
        $client = (new ClientManager(['options' => ['fetch' => IMAP::FT_PEEK]]))->make([
            'host' => $host, 'port' => (int) $port, 'encryption' => 'ssl', 'validate_cert' => true,
            'username' => $box['user'], 'password' => $box['password'], 'protocol' => 'imap',
        ]);
        $client->connect();
        $out = [];
        foreach ($client->getFolders(false) as $folder) {
            // Mail.ru раскладывает часть писем по подпапкам «Входящих» (INBOX/Newsletters и т. п.) — это тоже дошло.
            $kind = preg_match('/spam|спам|junk/iu', $folder->name . ' ' . $folder->path) ? 'spam'
                : (preg_match('~^INBOX($|[/.|])~i', (string) $folder->path) ? 'inbox' : null);
            if ($kind === null) {
                continue;
            }
            foreach ($folder->query()->leaveUnread()->since(now()->subDay())->setFetchBody(false)->get() as $m) {
                try {
                    $raw = (string) $m->getHeader()->raw;
                    foreach ($mids as $mid) {
                        if (str_contains($raw, $mid)) {
                            $out[$mid] = $kind;
                        }
                    }
                } catch (\Throwable) {
                }
            }
        }
        $client->disconnect();

        return $out;
    }
}
