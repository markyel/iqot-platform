<?php

namespace App\Services\Reports;

use App\Models\ExternalRequest;
use App\Models\Report;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * PDF-отчёт по заявке (позиции, предложения поставщиков с контактами, сравнение цен) — dompdf из reports.
 * Заменяет n8n-воркфлоу «report-management» + вебхук report-ready-pdf (n8n выключен 10.2026).
 * Пишет готовую строку reports (status=ready, pdf_content base64) — скачивание в контроллерах не менялось.
 * Комплект (04.12.2026, решение владельца): ZIP — отчёт + документы из ответов поставщиков по заявке (КП, счета).
 */
class RequestPdfReport
{
    public const TTL_DAYS = 30;

    /** Документы поставщиков в комплекте; картинки — только крупные (сканы), без логотипов и подписей. */
    private const DOC_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'xlsm', 'rtf', 'odt', 'ods', 'zip', 'rar', '7z', 'txt', 'csv'];

    private const IMAGE_MIN_BYTES = 100_000;

    /**
     * @param int $mainRequestId id в reports.requests
     * @param int $localRequestId reports.request_id в iqot (у админки — тот же id заявки reports, у кабинета — id локальной заявки)
     */
    public function generate(int $mainRequestId, int $localRequestId, ?int $userId, string $customerName): Report
    {
        $externalRequest = ExternalRequest::with([
            'items' => fn ($q) => $q->orderBy('position_number'),
            // Порядок и лучшая цена — по рублёвой цене (курс ЦБ), считает RequestReportData.
            'items.offers' => fn ($q) => $q->whereIn('status', ['received', 'processed'])->where('price_per_unit', '>', 0),
            'items.offers.supplier',
        ])->findOrFail($mainRequestId);

        $items = $externalRequest->items;
        $offers = $items->flatMap->offers;
        // Кого спросили: пары позиция×поставщик с ушедшим письмом.
        $asked = DB::connection('reports')->table('request_item_responses as x')
            ->join('email_queue as q', 'q.id', '=', 'x.email_queue_id')
            ->whereIn('x.request_item_id', $items->pluck('id')->all())->whereNotNull('q.sent_at')
            ->selectRaw('COUNT(*) pairs, COUNT(DISTINCT x.supplier_id) suppliers')->first();
        [$rates, $ratesDate] = self::rates();
        $pdf = Pdf::loadView('reports.request-pdf', [
            'd' => RequestReportData::build($externalRequest, $customerName, now('Europe/Moscow'), (int) ($asked->suppliers ?? 0), $rates, $ratesDate),
        ])->setPaper('a4', 'landscape')->setOption(['isPhpEnabled' => true]); // «стр. N из M» — скрипт страницы в шаблоне

        Report::where('request_id', $localRequestId)->whereNotNull('pdf_content')->delete();
        $report = Report::create([
            'request_id' => $localRequestId,
            'user_id' => $userId,
            'code' => 'PDF-' . now('Europe/Moscow')->format('Ymd') . '-' . str_pad((string) $mainRequestId, 6, '0', STR_PAD_LEFT),
            'title' => "PDF отчет по заявке {$externalRequest->request_number}",
            'type' => 'single',
            'report_type' => 'request',
            'status' => 'ready',
            'items_count' => $items->count(),
            'items_with_offers' => $items->filter(fn ($i) => $i->offers->isNotEmpty())->count(),
            'suppliers_responded' => $offers->pluck('supplier_id')->unique()->count(),
            'total_offers' => $offers->count(),
            'file_path' => 'report-' . preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $externalRequest->request_number) . '.pdf',
            'pdf_content' => base64_encode($pdf->output()),
            'pdf_expires_at' => now()->addDays(self::TTL_DAYS),
            'generated_at' => now(),
        ]);

        return $report;
    }

    /**
     * Курсы ЦБ РФ из reports.currency_rates (`currency:update-rates`): код => рублей за 1 единицу, и дата курсов.
     *
     * @return array{0: array<string,float>, 1: ?\Carbon\Carbon}
     */
    public static function rates(): array
    {
        $rows = DB::connection('reports')->table('currency_rates')->where('is_active', 1)->where('currency_code', '<>', 'RUB')
            ->get(['currency_code', 'rate_to_rub', 'updated_at']);
        $rates = [];
        foreach ($rows as $r) {
            if ((float) $r->rate_to_rub > 0) {
                $rates[strtoupper($r->currency_code)] = (float) $r->rate_to_rub;
            }
        }
        $date = $rows->max('updated_at');

        return [$rates, $date ? \Carbon\Carbon::parse($date)->timezone('Europe/Moscow') : null];
    }

    /**
     * Документы из ответов поставщиков по заявке: входящие письма бесед её батчей (пара батч×поставщик из
     * request_item_responses), вложения с диска public.
     *
     * @return array<int, array{path: string, name: string, supplier: string}>
     */
    public function supplierDocuments(int $mainRequestId): array
    {
        $rows = DB::connection('reports')->table('email_attachments as a')
            ->join('email_messages as m', 'm.id', '=', 'a.email_message_id')
            ->join('email_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->join('suppliers as s', 's.id', '=', 'c.supplier_id')
            ->where('m.direction', 'incoming')
            ->whereExists(fn ($q) => $q->from('request_item_responses as x')
                ->join('request_items as ri', 'ri.id', '=', 'x.request_item_id')
                ->whereColumn('x.batch_id', 'c.batch_id')->whereColumn('x.supplier_id', 'c.supplier_id')
                ->where('ri.request_id', $mainRequestId))
            ->orderBy('s.name')->orderBy('a.id')
            ->get(['a.id', 'a.file_name', 'a.local_path', 'a.file_size', 'a.mime_type', 's.name as supplier']);

        $out = [];
        foreach ($rows as $r) {
            $path = (string) $r->local_path;
            if ($path === '' || !Storage::disk('public')->exists($path)) {
                continue;
            }
            $ext = mb_strtolower(pathinfo((string) $r->file_name, PATHINFO_EXTENSION));
            $isImage = str_starts_with((string) $r->mime_type, 'image/') || in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'bmp', 'webp', 'tif', 'tiff'], true);
            if (!in_array($ext, self::DOC_EXT, true) && !($isImage && (int) $r->file_size >= self::IMAGE_MIN_BYTES)) {
                continue;
            }
            $out[] = ['path' => Storage::disk('public')->path($path), 'name' => (string) $r->file_name, 'supplier' => (string) $r->supplier];
        }

        return $out;
    }

    /**
     * ZIP-комплект: отчёт PDF + «КП поставщиков/<Поставщик>/<файл>». Возвращает путь к временному файлу.
     */
    public function pack(Report $report, int $mainRequestId): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'iqot-pack-');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Не удалось создать архив');
        }
        $zip->addFromString(basename((string) $report->file_path), base64_decode((string) $report->pdf_content));
        $used = [];
        foreach ($this->supplierDocuments($mainRequestId) as $doc) {
            $dir = 'КП поставщиков/' . self::safeName($doc['supplier'] ?: 'Поставщик');
            $name = self::safeName($doc['name'] ?: 'документ');
            $key = $dir . '/' . $name;
            for ($n = 2; isset($used[$key]); $n++) {
                $key = $dir . '/' . pathinfo($name, PATHINFO_FILENAME) . " ({$n})" . (pathinfo($name, PATHINFO_EXTENSION) !== '' ? '.' . pathinfo($name, PATHINFO_EXTENSION) : '');
            }
            $used[$key] = true;
            $zip->addFile($doc['path'], $key);
        }
        $zip->close();

        return $tmp;
    }

    private static function safeName(string $s): string
    {
        $s = trim((string) preg_replace('~[\\\\/:*?"<>|\x00-\x1F]+~u', '_', $s));

        return mb_substr($s !== '' ? $s : '_', 0, 120);
    }
}
