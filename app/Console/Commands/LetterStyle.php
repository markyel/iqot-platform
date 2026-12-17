<?php

namespace App\Console\Commands;

use App\Services\Generate\CampaignSenderAssigner;
use App\Services\Generate\CampaignTokenGenerator;
use App\Services\Generate\HumanLetter;
use App\Services\Generate\HumanManner;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Письма «как пишет клиент» против прежних шаблонов (решение владельца 17.12.2026: половина ящиков каждого домена,
 * сравнить через две недели; новые домены — сразу по-новому).
 *  assign  — разложить ящики без стиля: в домене поровну, новые домены — целиком human;
 *  report  — ответы, цены и спам-отказы двух стилей, в том числе у одних и тех же поставщиков;
 *  preview — готовые письма на настоящих позициях (ничего не пишет в базу и не отправляет).
 */
class LetterStyle extends Command
{
    protected $signature = 'emails:letter-style {action=report : assign | report | preview}
        {--dry-run : assign — только показать}
        {--from= : report — с какого момента отправки, UTC (по умолчанию 14 дней)}
        {--min-age=72 : report — письма старше N часов, чтобы ответы успели прийти}
        {--count=20 : preview — сколько писем}
        {--json : preview — в JSON}';

    protected $description = 'Почта: стиль писем ящика — раскладка, сравнение, примеры';

    private const CONN = 'reports';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'assign' => $this->assign(),
            'preview' => $this->preview(),
            default => $this->report(),
        };
    }

    private function assign(): int
    {
        $db = DB::connection(self::CONN);
        $rows = $db->table('senders')->where('is_active', 1)->whereIn('pool', ['main', 'personal'])->orderBy('id')->get(['id', 'email', 'letter_style']);
        $always = (array) config('services.email_generate.human.domains', []);
        $count = [];
        $domainOf = static fn ($r) => mb_strtolower(ltrim((string) strrchr((string) $r->email, '@'), '@'));
        foreach ($rows as $r) {
            if ($r->letter_style !== null) {
                $count[$domainOf($r)][$r->letter_style] = ($count[$domainOf($r)][$r->letter_style] ?? 0) + 1;
            }
        }
        $total = ['human' => 0, 'template' => 0];
        foreach ($count as $c) {
            foreach ($total as $k => $_) {
                $total[$k] += $c[$k] ?? 0;
            }
        }
        $set = 0;
        foreach ($rows as $r) {
            if ($r->letter_style !== null) {
                continue;
            }
            $d = $domainOf($r);
            $h = $count[$d]['human'] ?? 0;
            $t = $count[$d]['template'] ?? 0;
            // Поровну в домене; при равенстве — где меньше всего (домены с одним ящиком не уходят все в одну сторону).
            $style = match (true) {
                in_array($d, $always, true) => 'human',
                $h !== $t => $h < $t ? 'human' : 'template',
                default => $total['human'] <= $total['template'] ? 'human' : 'template',
            };
            $count[$d][$style] = ($count[$d][$style] ?? 0) + 1;
            if (!in_array($d, $always, true)) {
                $total[$style]++;
            }
            if (!$this->option('dry-run')) {
                $db->table('senders')->where('id', $r->id)->whereNull('letter_style')->update(['letter_style' => $style]);
            }
            $set++;
        }
        ksort($count);
        $this->table(['домен', 'по-новому', 'по шаблону'], array_map(fn ($d, $c) => [$d, $c['human'] ?? 0, $c['template'] ?? 0], array_keys($count), $count));
        $this->info(($this->option('dry-run') ? 'Было бы разложено: ' : 'Разложено ящиков: ') . $set);

        return self::SUCCESS;
    }

    private function report(): int
    {
        $db = DB::connection(self::CONN);
        $from = $this->option('from') ? Carbon::parse((string) $this->option('from')) : now()->subDays(14);
        $to = now()->subHours(max(0, (int) $this->option('min-age')));

        $rows = [];
        $db->table('email_queue as q')->join('email_batches as b', 'b.id', '=', 'q.batch_id')->join('senders as s', 's.id', '=', 'q.sender_id')
            ->whereBetween('q.sent_at', [$from, $to])->where('b.is_customer_request', 0)
            ->selectRaw("q.id, q.sender_id, q.batch_id, q.supplier_id, LOWER(q.to_email) to_email, q.sent_at, q.replied_at, b.request_items, b.ai_model = 'human' human, s.pool")
            ->orderBy('q.id')->chunk(5000, function ($c) use (&$rows) {
                array_push($rows, ...$c->all());
            });
        $priced = $db->table('request_item_responses')->whereNotNull('price')->where('updated_at', '>=', $from)
            ->get(['request_item_id', 'supplier_id'])->mapWithKeys(fn ($r) => [$r->request_item_id . ':' . $r->supplier_id => true])->all();
        $spam = $db->table('unidentified_emails')->where('reason', 'bounce')->where('bounce_reason', 'spam')->where('created_at', '>=', $from)
            ->whereNotNull('failed_recipient')->get(['sender_id', 'failed_recipient'])
            ->mapWithKeys(fn ($b) => [$b->sender_id . '|' . mb_strtolower((string) $b->failed_recipient) => true])->all();

        foreach (['main' => 'Основной пул', 'alias' => 'Ящик на батч'] as $pool => $title) {
            $stat = [];
            $bySupplier = [];
            foreach ($rows as $r) {
                if (($r->pool === 'alias') !== ($pool === 'alias')) {
                    continue;
                }
                $k = (int) $r->human;
                $hasPrice = false;
                foreach (json_decode((string) $r->request_items, true) ?: [] as $id) {
                    $hasPrice = $hasPrice || isset($priced[$id . ':' . $r->supplier_id]);
                }
                $one = [1, $r->replied_at !== null ? 1 : 0, $hasPrice ? 1 : 0, isset($spam[$r->sender_id . '|' . $r->to_email]) ? 1 : 0];
                foreach ($one as $i => $v) {
                    $stat[$k][$i] = ($stat[$k][$i] ?? 0) + $v;
                    $bySupplier[$r->to_email][$k][$i] = ($bySupplier[$r->to_email][$k][$i] ?? 0) + $v;
                }
            }
            // Одни и те же поставщики: у каждого — письма обоих стилей; вес — меньшее из двух чисел писем.
            $same = [0 => [0, 0, 0], 1 => [0, 0, 0]];
            foreach ($bySupplier as $s) {
                if (isset($s[0], $s[1])) {
                    $w = min($s[0][0], $s[1][0]);
                    foreach ([0, 1] as $k) {
                        $same[$k][0] += $w;
                        $same[$k][1] += $w * $s[$k][1] / $s[$k][0];
                        $same[$k][2] += $w * $s[$k][2] / $s[$k][0];
                    }
                }
            }
            $pct = fn ($n, $of) => number_format($of ? 100 * $n / $of : 0, 1, ',', '') . '%';
            $this->line("<info>{$title}</info>");
            $this->table(['стиль', 'писем', 'ответили', 'с ценой', 'спам-отказы', 'у тех же поставщиков: ответили', 'с ценой', 'вес'], array_map(fn ($k) => [
                $k ? 'как клиент' : 'шаблон', $stat[$k][0] ?? 0, $pct($stat[$k][1] ?? 0, $stat[$k][0] ?? 0), $pct($stat[$k][2] ?? 0, $stat[$k][0] ?? 0), $pct($stat[$k][3] ?? 0, $stat[$k][0] ?? 0),
                $pct($same[$k][1], $same[$k][0]), $pct($same[$k][2], $same[$k][0]), (int) $same[$k][0],
            ], [1, 0]));
        }
        $this->line("Письма {$from} — {$to} UTC, без именных заявок.");

        return self::SUCCESS;
    }

    private function preview(): int
    {
        $db = DB::connection(self::CONN);
        $n = max(1, (int) $this->option('count'));
        $senders = $db->table('senders')->where('is_active', 1)->where('sending_disabled', 0)->where('pool', 'main')
            ->inRandomOrder()->limit($n)->pluck('id')->all();
        $items = $db->table('request_items')->where('created_at', '>=', now()->subDays(14))->inRandomOrder()->limit($n)
            ->get(['id', 'request_id', 'name', 'brand', 'article', 'quantity', 'unit', 'description'])->map(fn ($r) => (array) $r)->all();
        $assigner = new CampaignSenderAssigner();
        $out = [];
        foreach ($items as $i => $item) {
            $sender = $assigner->fullSender((int) $senders[$i % count($senders)]);
            $m = new HumanManner((int) $sender['id']);
            $letter = HumanLetter::compose($sender, [$item], CampaignTokenGenerator::humanNumber($m->numberStyle()), md5((string) $item['name']));
            $out[] = ['from' => (string) $sender['email']] + $letter;
            if (!$this->option('json')) {
                $this->line("<info>── {$sender['email']}</info>\nТема: {$letter['subject']}\n{$letter['text']}\n");
            }
        }
        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
