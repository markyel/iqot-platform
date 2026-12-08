<?php

namespace App\Console\Commands;

use App\Services\Api\OpenAIClassifierClient;
use App\Services\Questions\ReplyAuditor;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ежедневная проверка отправленных ответов поставщикам (08.12.2026, решение владельца): ReplyAuditor пишет reply_audits,
 * --report — сводка за МСК-сутки с ошибочными и слабыми ответами (её разбирает утренняя проверка).
 */
class AuditSupplierReplies extends Command
{
    protected $signature = 'emails:audit-replies
        {--date= : МСК-сутки (Y-m-d), по умолчанию сегодня}
        {--report : Только сводка, без проверки}
        {--limit=500 : Потолок ответов за прогон}';

    protected $description = 'Проверить отправленные ответы поставщикам (правила + ИИ) и показать сводку';

    public function handle(): int
    {
        $day = $this->option('date') ? Carbon::parse((string) $this->option('date'), 'Europe/Moscow') : now('Europe/Moscow');
        $from = $day->copy()->startOfDay()->utc();
        $to = $day->copy()->endOfDay()->utc();

        if (!$this->option('report')) {
            $cfg = config('services.email_questions');
            $oc = config('services.openai_classifier');
            $client = new OpenAIClassifierClient(
                baseUrl: rtrim((string) ($oc['base_url'] ?? ''), '/'),
                apiKey: (string) ($oc['api_key'] ?? ''),
                proxyKey: (string) ($oc['proxy_key'] ?? ''),
                modelMini: (string) ($oc['model_mini'] ?? 'gpt-4o-mini'),
                modelFull: (string) ($oc['model_full'] ?? 'gpt-4o'),
                timeout: (int) ($cfg['timeout'] ?? 60),
            );
            $r = (new ReplyAuditor($client, (string) ($cfg['model'] ?? 'gpt-4o-mini')))->run($from, $to, (int) $this->option('limit'));
            $this->info('Проверено: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        }

        return $this->report($day, $from, $to);
    }

    private function report(Carbon $day, Carbon $from, Carbon $to): int
    {
        $rows = DB::table('reply_audits')->whereBetween('sent_at', [$from, $to])->orderBy('id')->get();
        $sent = DB::connection('reports')->table('outgoing_replies')->where('status', 'sent')->whereBetween('sent_at', [$from, $to])->count();
        $this->line("Ответы поставщикам за {$day->format('d.m.Y')} (МСК): отправлено {$sent}, проверено {$rows->count()}");
        foreach (['ok', 'weak', 'wrong'] as $v) {
            $g = $rows->where('verdict', $v);
            $this->line(sprintf('  %-5s %3d  (%s)', $v, $g->count(),
                $g->groupBy('answered_by')->map->count()->map(fn ($n, $k) => "{$k} {$n}")->implode(', ')));
        }
        foreach (['wrong', 'weak'] as $v) {
            foreach ($rows->where('verdict', $v) as $a) {
                $this->line('');
                $this->line(sprintf('[%s] ответ #%d, вопрос #%s, %s, %s', mb_strtoupper($v), $a->outgoing_reply_id,
                    $a->supplier_question_id ?? '—', $a->answered_by, $a->request_source));
                $this->line('  Вопрос: ' . $this->flat($a->question_text, 300));
                $this->line('  Ответ:  ' . $this->flat($a->answer_text, 400));
                $issues = json_decode((string) $a->issues, true) ?: [];
                if ($issues) {
                    $this->line('  Проблемы: ' . implode('; ', $issues));
                }
                if ($a->reason) {
                    $this->line('  Почему: ' . $this->flat($a->reason, 300));
                }
                if ($a->better_answer) {
                    $this->line('  Лучше: ' . $this->flat($a->better_answer, 400));
                }
            }
        }

        return self::SUCCESS;
    }

    private function flat(?string $s, int $n): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $s)), 0, $n);
    }
}
