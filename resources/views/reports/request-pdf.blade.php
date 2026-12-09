<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<title>Отчёт по заявке {{ $d['number'] }}</title>
{{-- Макет 12.2026 (дизайн-артефакт «Отчёт по запросу цен», одобрен владельцем). Данные — RequestReportData::build. --}}
@php
    use App\Services\Reports\RequestReportData as D;
    $nb = D::NB;
    $font = fn (int $w) => str_replace('\\', '/', resource_path("fonts/golos/GolosText-{$w}.ttf"));
    $logo = 'data:image/svg+xml;base64,' . base64_encode((string) @file_get_contents(resource_path('images/report-logo.svg')));
    $t = $d['t'];
    $fmtDt = fn ($dt) => $dt ? $dt->format('d.m.Y') : '—';
    $vatChip = function (?bool $v, string $extra = '') { [$c, $txt] = D::vat($v); return '<span class="chip ' . $c . '"' . ($extra ? ' style="' . $extra . '"' : '') . '>' . $txt . '</span>'; };
    $ap = fn (array $o) => $o['fx'] && $o['rate'] !== null ? '≈' . D::NB : '';
    $priceOf = fn (array $o) => $o['rub'] !== null ? $ap($o) . D::money($o['rub']) : D::money($o['orig'], $o['cur']);
    $sumOf = fn (array $o) => $o['rub'] !== null ? $ap($o) . D::money($o['sum']) : D::money($o['sum'], $o['cur']);
    $meta = function (array $p, bool $withQty = false) use ($nb) {
        $parts = array_filter([$p['brand'], $p['article'] !== '' ? 'арт.' . $nb . $p['article'] : '']);
        if ($withQty) { $parts[] = D::qty($p['qty'], $p['unit']); }
        return implode('  ·  ', $parts);
    };
    $cntTxt = fn (int $c) => $c . ' ' . D::plural($c, 'предложение', 'предложения', 'предложений');
    $askedTxt = $d['asked'] . ' ' . D::plural($d['asked'], 'поставщик', 'поставщика', 'поставщиков');
    $asked1 = D::plural($d['asked'], 'запрошен', 'запрошено', 'запрошено');
@endphp
<style>
@foreach ([400, 500, 600, 700] as $w)
@if (is_file($font($w)))
@font-face { font-family: 'Golos Text'; font-style: normal; font-weight: {{ $w }}; src: url('{{ $font($w) }}') format('truetype'); }
@endif
@endforeach
@page { margin: 30px 40px 44px 40px; }
body { margin: 0; color: #17202B; font-family: 'Golos Text', 'DejaVu Sans', Arial, sans-serif; font-size: 11px; line-height: 1.38; }
table { border-collapse: collapse; width: 100%; }
.mast td { padding: 0 0 9px; vertical-align: bottom; border-bottom: 2px solid #1E3A5F; }
.mast .meta { text-align: right; color: #5B6573; font-size: 10.5px; line-height: 1.45; }
.mast .meta b { color: #17202B; font-weight: 600; }
.kind { font-size: 10px; font-weight: 600; letter-spacing: .6px; text-transform: uppercase; color: #5B6573; }
h1 { margin: 14px 0 3px; font-size: 23px; line-height: 1.2; font-weight: 700; color: #1E3A5F; }
.sub { color: #5B6573; font-size: 11.5px; }
.sub b { color: #17202B; font-weight: 500; }
.kpi { margin-top: 13px; }
.kpi td.tile { width: 25%; vertical-align: top; background: #F3F6FA; border-radius: 6px; padding: 10px 14px 11px; }
.kpi td.gap { width: 10px; padding: 0; }
.tile .l { font-size: 9.5px; color: #5B6573; text-transform: uppercase; letter-spacing: .5px; font-weight: 600; }
.tile .v { font-size: 22px; line-height: 1.15; font-weight: 700; color: #17202B; margin-top: 5px; white-space: nowrap; }
.tile .v small { font-size: 13px; font-weight: 600; color: #5B6573; }
.tile .v .chip { font-size: 9px; margin-left: 6px; }
.tile .s { font-size: 10.5px; color: #5B6573; margin-top: 3px; white-space: nowrap; }
.kpi td.tile.dark { background: #1E3A5F; }
.tile.dark .l, .tile.dark .s { color: #C9D7E8; }
.tile.dark .v, .tile.dark .v small { color: #FFFFFF; }
.kpi td.tile.acc { background: #FFF3EA; }
.tile.acc .v { color: #B84D00; }
h2 { margin: 18px 0 7px; font-size: 14.5px; line-height: 1.2; font-weight: 700; color: #1E3A5F; }
h2 span { font-weight: 400; color: #5B6573; font-size: 11px; padding-left: 8px; }
.grid th { font-size: 9px; font-weight: 600; color: #5B6573; text-transform: uppercase; letter-spacing: .35px; text-align: left; padding: 0 6px 5px; border-bottom: 1.5px solid #1E3A5F; vertical-align: bottom; line-height: 1.25; }
.grid td { padding: 6px 6px; border-bottom: 1px solid #E3E7ED; vertical-align: top; }
.grid thead { display: table-header-group; }
.grid tr { page-break-inside: avoid; }
.r { text-align: right; white-space: nowrap; }
.no { color: #5B6573; font-weight: 600; }
.nm { font-weight: 500; }
.mt { color: #5B6573; }
.mt10 { color: #5B6573; font-size: 10px; }
.best { font-weight: 700; color: #B84D00; }
.sum { font-weight: 600; }
.alt { font-size: 10px; color: #5B6573; margin-top: 2px; white-space: nowrap; }
.chip { display: inline; font-size: 8.5px; line-height: 1.3; font-weight: 600; padding: 1px 5px; border-radius: 3px; white-space: nowrap; }
.v1 { background: #E6EEF7; color: #1E3A5F; }
.v0 { background: #EEF0F3; color: #4A5361; }
.vn { background: #FFFFFF; border: 1px dashed #8C95A1; color: #4A5361; padding: 0 4px; }
.tag { display: inline-block; font-size: 8.5px; line-height: 1.3; font-weight: 700; padding: 1px 6px; border-radius: 3px; background: #C25400; color: #FFFFFF; letter-spacing: .2px; }
.tot td { border-bottom: none; border-top: 1.5px solid #1E3A5F; font-weight: 700; padding-top: 7px; }
.legend { margin-top: 8px; font-size: 10px; color: #5B6573; }
.legend .chip { margin: 0 3px 0 8px; }
.foot { position: fixed; left: 0; right: 0; bottom: -30px; border-top: 1px solid #E3E7ED; padding-top: 6px; font-size: 9.5px; color: #5B6573; }
.foot td { vertical-align: top; }
.pos { margin-top: 12px; }
.pos.keep { page-break-inside: avoid; }
.pos-h td { background: #F3F6FA; padding: 8px 10px; vertical-align: middle; }
.pos-h td.first { border-radius: 6px 0 0 6px; width: 30px; padding-right: 0; }
.pos-h td.lastc { border-radius: 0 6px 6px 0; text-align: right; white-space: nowrap; color: #5B6573; font-size: 10.5px; }
.num { display: block; width: 26px; height: 19px; padding-top: 7px; line-height: 1; border-radius: 5px; background: #1E3A5F; color: #FFFFFF; font-weight: 700; font-size: 12px; text-align: center; }
.pos-name { font-size: 12.5px; font-weight: 600; color: #17202B; line-height: 1.3; }
.pos-meta { font-size: 10.5px; color: #5B6573; margin-top: 1px; }
.offers th { padding-top: 8px; }
.offers th, .offers td { padding-left: 5px; padding-right: 5px; }
.offers tr.win td { background: #FFF6EE; }
.sup { font-weight: 600; }
.terms { font-weight: 600; color: #17202B; }
.cnt { color: #17202B; font-weight: 600; }
.grp td { background: #FFFFFF; padding: 12px 6px 4px; border-bottom: 1px solid #C9D3DF; font-size: 9.5px; font-weight: 700; color: #1E3A5F; text-transform: uppercase; letter-spacing: .4px; }
.pills .p { display: inline-block; min-width: 16px; text-align: center; font-size: 9.5px; font-weight: 700; padding: 1px 4px; border-radius: 3px; background: #FFF0E3; color: #B84D00; margin: 0 2px 2px 0; }
.contact { font-size: 10.5px; line-height: 1.45; }
.compact td { padding: 2px 6px; }
.single h1 { margin-top: 10px; }
.single .kpi { margin-top: 10px; }
.single .legend { margin-top: 6px; }
.compact th { padding-bottom: 3px; }
.end { margin-top: 16px; padding-top: 8px; border-top: 1px solid #E3E7ED; text-align: center; color: #5B6573; font-size: 10px; line-height: 1.5; }
.end b { color: #1E3A5F; font-weight: 600; }
.fx { font-size: 10px; color: #5B6573; margin-top: 2px; white-space: nowrap; }
.nofx { font-size: 10px; color: #B84D00; margin-top: 2px; white-space: nowrap; }
.page-break { page-break-before: always; }
</style>
</head>
<body class="{{ $d['single'] ? 'single' : '' }}">

<div class="foot"><table><tr>
    <td>Цены — как указали поставщики, за единицу; сумма — к оплате за запрошенное количество (с учётом упаковки и минимальной партии), лучшее предложение — с наименьшей суммой. Отчёт IQOT по заявке {{ $d['number'] }}.</td>
    <td class="r" style="width:110px"></td>
</tr></table></div>

<table class="mast"><tr>
    <td style="width:50%">
        <table style="width:auto"><tr>
            <td style="border:none;padding:0 16px 0 0;vertical-align:middle"><img src="{{ $logo }}" style="height:40px;width:83px" alt="IQOT"></td>
            <td style="border:none;border-left:1px solid #C9D3DF;padding:3px 0 3px 16px;vertical-align:middle" class="kind">Отчёт по запросу цен</td>
        </tr></table>
    </td>
    <td class="meta">Сформирован <b>{{ $d['generatedAt']->format('d.m.Y, H:i') }}</b> МСК<br>Заявка от {{ $fmtDt($d['createdAt']) }}</td>
</tr></table>

<h1>Заявка {{ $d['number'] }}</h1>
<div class="sub">Заказчик: <b>{{ $d['customer'] }}</b> · статус: <b>{{ $d['status'] }}</b> · {{ $t['items'] }} {{ D::plural($t['items'], 'позиция', 'позиции', 'позиций') }}, {{ $asked1 }} {{ $askedTxt }}</div>

@if ($d['single'])
    {{-- Заявка на одну позицию — одна страница. --}}
    @php
        $p = $d['positions'][0];
        $b = $p['best'];
        $alt = $b && $b['vat'] === true ? $b : $p['alt'];
        $unit = $p['unit'];
    @endphp
    <table class="kpi"><tr>
        <td class="tile dark"><div class="l">Лучшее предложение</div>
            @if ($b)
                <div class="v">{{ $priceOf($b) }} <small>за {{ $unit }}</small>{!! $vatChip($b['vat']) !!}</div>
                <div class="s">{{ $b['sup'] }} · {{ $sumOf($b) }} за {{ D::qty($p['qty'], $unit) }}</div>
            @else
                <div class="v">—</div><div class="s">цен пока нет</div>
            @endif
        </td><td class="gap"></td>
        <td class="tile acc"><div class="l">Лучшее с НДС</div>
            @if ($alt)
                <div class="v">{{ $priceOf($alt) }} <small>за {{ $unit }}</small></div>
                <div class="s">{{ $alt['sup'] }} · {{ $sumOf($alt) }} за {{ D::qty($p['qty'], $unit) }}</div>
            @else
                <div class="v">—</div><div class="s">нет предложений с НДС</div>
            @endif
        </td><td class="gap"></td>
        <td class="tile"><div class="l">Предложений с ценой</div><div class="v">{{ $t['offers'] }}</div><div class="s">{{ $asked1 }} {{ $askedTxt }}</div></td><td class="gap"></td>
        <td class="tile"><div class="l">Разброс цен за {{ $unit }}</div>
            <div class="v">{{ $p['min'] === null ? '—' : ($p['pricedCount'] > 1 ? D::plain($p['min']) . ' – ' . D::plain($p['max']) : D::money($p['min'])) }}</div>
            <div class="s">{{ $p['avg'] === null ? '' : 'средняя ' . D::money(round($p['avg'])) }}</div></td>
    </tr></table>

    @include('reports.request-pdf-position', ['p' => $p, 'contacts' => false, 'top' => 10, 'supW' => 140])

    <div class="legend">НДС в цене: <span class="chip v1">с НДС</span>включён <span class="chip v0">без НДС</span>не включён <span class="chip vn">НДС ?</span>поставщик не указал — уточните перед заказом.@if ($d['fxUsed']) <b style="color:#1E3A5F">≈</b> — цена дана в валюте и пересчитана в рубли по курсу ЦБ РФ.@endif КП и счета, присланные поставщиками файлами, — в комплекте «отчёт + КП».</div>

    {{-- Контакты — отдельной таблицей, не в строках с ценами (замечание владельца 04.12.2026). --}}
    @if ($d['suppliers'])
        <h2 style="margin:8px 0 4px">Контакты поставщиков<span>в порядке предложений</span></h2>
        <table class="grid compact">
            <thead><tr>
                <th>Поставщик</th>
                <th style="width:170px">Телефон</th>
                <th style="width:240px">Эл. почта</th>
                <th style="width:200px">Сайт</th>
            </tr></thead>
            <tbody>
            @foreach ($p['offers'] as $o)
                <tr>
                    <td><span class="sup">{{ $o['sup'] }}</span>@if ($o['contact'] !== '') <span class="mt10">· {{ $o['contact'] }}</span>@endif</td>
                    <td class="contact">{{ $o['phone'] ?: '—' }}</td>
                    <td class="contact">{{ $o['email'] ?: '—' }}</td>
                    <td class="contact">{{ $o['site'] ?: '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
@else
    <table class="kpi"><tr>
        <td class="tile dark"><div class="l">Сумма по лучшим ценам</div>
            <div class="v">{{ $t['fxBest'] ? '≈' . $nb : '' }}{{ D::money($t['best']) }}</div>
            <div class="s">{{ $t['bestVat'] }} из {{ $t['covered'] }} — с НДС{{ $t['fxBest'] ? ' · ' . $t['fxBest'] . ' — из валюты' : '' }}</div></td><td class="gap"></td>
        <td class="tile acc"><div class="l">Экономия к средней цене</div>
            <div class="v">{{ D::money(round($t['save'])) }}</div>
            <div class="s">на {{ $t['savePct'] }}% ниже средних цен</div></td><td class="gap"></td>
        <td class="tile"><div class="l">Предложений с ценой</div><div class="v">{{ $t['offers'] }}</div>
            <div class="s">от {{ $t['sups'] }} {{ D::plural($t['sups'], 'поставщика', 'поставщиков', 'поставщиков') }} (запрошено {{ $d['asked'] }})</div></td><td class="gap"></td>
        <td class="tile"><div class="l">Позиций с ценами</div><div class="v">{{ $t['covered'] }} <small>из {{ $t['items'] }}</small></div>
            <div class="s">{{ $t['covered'] === $t['items'] ? 'по каждой позиции есть цена' : ($t['items'] - $t['covered']) . ' — пока без цен' }}</div></td>
    </tr></table>

    <h2>Сравнение цен по позициям<span>лучшее предложение по каждой позиции; подробности — на следующих страницах</span></h2>
    <table class="grid">
        <thead><tr>
            <th style="width:22px">№</th>
            <th>Позиция</th>
            <th class="r" style="width:52px">Кол-во</th>
            <th class="r" style="width:40px">Предл.</th>
            <th class="r" style="width:132px">Цена лучшего за ед.</th>
            <th class="r" style="width:84px">Сумма</th>
            <th style="width:150px">Поставщик</th>
            <th class="r" style="width:96px">Цены, ₽ за ед.</th>
            <th class="r" style="width:72px">Экономия*</th>
        </tr></thead>
        <tbody>
        @foreach ($d['positions'] as $p)
            @php $b = $p['best']; $m = $meta($p); @endphp
            <tr>
                <td class="no">{{ $p['n'] }}</td>
                <td><span class="nm">{{ $p['name'] }}</span>@if ($m !== '') <span class="mt">· {{ $m }}</span>@endif</td>
                <td class="r">{{ D::qty($p['qty'], $p['unit']) }}</td>
                <td class="r">{{ count($p['offers']) }}</td>
                @if ($b)
                    <td class="r"><span class="best">{{ $priceOf($b) }}</span> {!! $vatChip($b['vat']) !!}
                        @if ($b['fx'])<div class="fx">{{ D::fxLine($b) }}</div>@endif
                        @if ($p['alt'])<div class="alt">с НДС: {{ $priceOf($p['alt']) }}, {{ $p['alt']['sup'] }}</div>@endif
                    </td>
                    <td class="r sum">{{ $sumOf($b) }}</td>
                    <td><span class="sup">{{ $b['sup'] }}</span><div class="mt10">{{ $b['days'] ? 'срок ' . D::days($b['days']) : 'срок не указан' }}</div></td>
                    <td class="r">{{ $p['pricedCount'] > 1 ? D::plain($p['min']) . ' – ' . D::plain($p['max']) : D::plain($p['min']) }}<div class="mt10">средняя {{ D::plain(round($p['avg'])) }}</div></td>
                    <td class="r">{{ $p['pricedCount'] > 1 ? D::money(round(($p['avg'] - $p['min']) * $p['qty'])) : '—' }}</td>
                @else
                    <td class="r mt" colspan="5">{{ count($p['offers']) ? 'цены только в валюте без курса' : 'предложений с ценой пока нет' }}</td>
                    <td class="r mt">—</td>
                @endif
            </tr>
        @endforeach
        <tr class="tot">
            <td></td>
            <td colspan="4">Итого по лучшим ценам</td>
            <td class="r">{{ $t['fxBest'] ? '≈' . $nb : '' }}{{ D::money($t['best']) }}</td>
            <td colspan="2"></td>
            <td class="r" style="color:#B84D00">{{ D::money(round($t['save'])) }}</td>
        </tr>
        </tbody>
    </table>
    <div class="legend">НДС в цене: <span class="chip v1">с НДС</span>включён <span class="chip v0">без НДС</span>не включён <span class="chip vn">НДС ?</span>поставщик не указал.@if ($d['fxUsed']) <b style="color:#1E3A5F">≈</b> — цена дана в валюте и пересчитана в рубли по курсу ЦБ РФ{{ $d['ratesDate'] ? ' на ' . $d['ratesDate']->format('d.m.Y') : '' }} (под ценой — исходная цена и курс).@endif Если лучшая цена без НДС, под ней — лучшая цена с НДС. * Экономия — разница между средней и лучшей ценой за всё количество.</div>

    <div class="page-break"></div>
    <h2 style="margin-top:0">Предложения по позициям<span>по возрастанию цены за единицу; «к лучшей» — насколько дороже лучшего предложения@if ($d['fxUsed']); ≈ — пересчёт из валюты@endif</span></h2>
    @foreach ($d['positions'] as $p)
        @include('reports.request-pdf-position', ['p' => $p, 'contacts' => false, 'top' => 12])
    @endforeach

    @if ($d['suppliers'])
        <div class="page-break"></div>
        @php $bestSum = array_sum(array_map(fn ($s) => $s['sum'], $d['winners'])); @endphp
        <h2 style="margin-top:0">Поставщики и контакты<span>сначала — у кого лучшие цены: заказ у них по своим позициям даёт {{ $t['fxBest'] ? '≈' . $nb : '' }}{{ D::money($bestSum) }}</span></h2>
        <table class="grid">
            <thead><tr>
                <th>Поставщик</th>
                <th style="width:150px">Лучшее предложение по позициям</th>
                <th class="r" style="width:92px">Сумма по лучшим</th>
                <th class="r" style="width:66px">Предложений</th>
                <th style="width:130px">Телефон</th>
                <th style="width:180px">Эл. почта</th>
                <th style="width:150px">Сайт</th>
            </tr></thead>
            <tbody>
            @foreach ([['С лучшими ценами', $d['winners'], true], ['Остальные ответившие', $d['rest'], false]] as [$title, $list, $win])
                @continue($list === [])
                <tr class="grp"><td colspan="7">{{ $title }} · {{ count($list) }}</td></tr>
                @foreach ($list as $s)
                    <tr>
                        <td><span class="sup">{{ $s['name'] }}</span>@if ($s['contact'] !== '')<div class="mt10">{{ $s['contact'] }}</div>@endif</td>
                        @if ($win)
                            <td class="pills">@foreach ($s['won'] as $w)<span class="p">{{ $w }}</span>@endforeach</td>
                            <td class="r best">{{ $s['fx'] ? '≈' . $nb : '' }}{{ D::money($s['sum']) }}</td>
                        @else
                            <td class="mt">—</td>
                            <td class="r mt">—</td>
                        @endif
                        <td class="r">{{ $s['cnt'] }}</td>
                        <td class="contact">{{ $s['phone'] ?: '—' }}</td>
                        <td class="contact">{{ $s['email'] ?: '—' }}</td>
                        <td class="contact">{{ $s['site'] ?: '—' }}</td>
                    </tr>
                @endforeach
            @endforeach
            </tbody>
        </table>
    @endif
@endif

<div class="end"{!! $d['single'] ? ' style="margin-top:8px;padding-top:5px"' : '' !!}>Все цены указаны в рублях (₽).@if ($d['fxUsed']) Цены в иностранной валюте пересчитаны по курсу ЦБ РФ{{ $d['ratesDate'] ? ' на ' . $d['ratesDate']->format('d.m.Y') : '' }} и отмечены знаком ≈.@endif<br><b>iqot.ru</b> — Intelligent Quotation &amp; Offer Tracking</div>
{{-- «iqot.ru · стр. N из M» справа в подвале: общее число страниц dompdf знает только в скрипте,
     и скрипт обходит уже свёрстанные страницы — поэтому он в самом конце документа. --}}
<script type="text/php">
if (isset($pdf)) {
    $pdf->page_script(function ($num, $count, $canvas, $fm) {
        $f = $fm->getFont('Golos Text', 'normal') ?: $fm->getFont('DejaVu Sans', 'normal');
        $text = "iqot.ru · стр. {$num} из {$count}";
        $w = $fm->getTextWidth($text, $f, 7.1);
        $canvas->text($canvas->get_width() - 30 - $w, $canvas->get_height() - 22.8, $text, $f, 7.1, [0.357, 0.396, 0.451]);
    });
}
</script>
</body>
</html>
