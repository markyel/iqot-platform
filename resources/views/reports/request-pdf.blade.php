<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Отчет по заявке {{ $r->request_number }}</title>
    {{-- Макет как у отчётов до 10.2026 (n8n): шапка со сводкой, сводная таблица, детальные предложения, профили поставщиков. --}}
    <style>
        * { margin: 0; padding: 0; }
        @page { margin: 30px 38px; }
        body { font-family: 'DejaVu Sans Condensed', 'DejaVu Sans', Arial, sans-serif; font-size: 8.5pt; color: #1f2937; }
        .head { text-align: center; padding-bottom: 6px; border-bottom: 2px solid #2b5ea7; margin-bottom: 10px; }
        .head h1 { font-size: 15pt; color: #2b5ea7; font-weight: bold; }
        .logo { display: inline-block; width: 11px; height: 11px; border: 3px solid #2b5ea7; border-radius: 9px; margin-right: 6px; }
        .head .sub { color: #6b7280; font-size: 7.5pt; margin-top: 2px; }
        table { width: 100%; border-collapse: collapse; }
        .info td { border: 1px solid #e5e7eb; background: #f5f7fa; padding: 5px 8px; width: 33%; }
        .info b { color: #2b5ea7; }
        .bar { background: #2b5ea7; color: #fff; font-size: 10.5pt; font-weight: bold; padding: 6px 9px; margin: 12px 0 0; }
        .grid th { background: #2b5ea7; color: #fff; font-size: 7pt; text-align: left; padding: 4px 5px; }
        .grid td { border-bottom: 1px solid #e5e7eb; padding: 4px 5px; vertical-align: top; }
        .grid tr.odd td { background: #f8fafc; }
        .num { text-align: right; white-space: nowrap; }
        .blue { color: #2b5ea7; font-weight: bold; }
        .muted { color: #6b7280; }
        .pos { margin-top: 10px; page-break-inside: avoid; }
        .pos-title { border-left: 4px solid #2b5ea7; background: #eef3fb; color: #1e3a6e; font-size: 9.5pt; font-weight: bold; padding: 5px 8px; }
        .pos-meta { color: #6b7280; font-size: 7pt; padding: 3px 0 3px 2px; }
        .offers th { background: #eef3fb; color: #2b5ea7; font-size: 7pt; text-align: left; padding: 3px 5px; border-bottom: 1px solid #c9d6ea; }
        .offers td { border-bottom: 1px solid #edf0f4; padding: 3px 5px; vertical-align: top; }
        .offers tr.best td { background: #e6f4ea; }
        .sup { color: #2b5ea7; font-weight: bold; }
        .badge { display: inline-block; font-size: 6pt; padding: 1px 4px; border-radius: 3px; color: #fff; }
        .b-best { background: #2e9e4f; }
        .b-yes { background: #2e9e4f; }
        .b-no { background: #e0a800; }
        .note { font-size: 7pt; color: #374151; }
        .none { color: #9ca3af; padding: 4px 6px; }
        .card { border-left: 3px solid #2b5ea7; background: #f5f7fa; padding: 5px 8px; margin-top: 6px; page-break-inside: avoid; }
        .card td { padding: 0; vertical-align: top; }
        .foot { margin-top: 14px; border-top: 1px solid #e5e7eb; padding-top: 5px; text-align: center; color: #6b7280; font-size: 7pt; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    @php
        $items = $r->items;
        $offersAll = $items->flatMap->offers;
        $withOffers = $items->filter(fn ($i) => $i->offers->isNotEmpty())->count();
        $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', ' ') . ' ₽';
        $qty = fn ($i) => rtrim(rtrim(number_format((float) $i->quantity, 3, ',', ' '), '0'), ',') . ' ' . ($i->unit ?: 'шт');
        $pct = fn ($a, $b) => $b > 0 ? number_format(100 * $a / $b, 1, ',', '') . '%' : '—';
        $statusLabel = \App\Models\ExternalRequest::getStatusLabels()[$r->status] ?? $r->status;
        $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        $bestBySupplier = [];
        foreach ($items as $it) {
            if ($first = $it->offers->first()) {
                $bestBySupplier[$first->supplier_id] = ($bestBySupplier[$first->supplier_id] ?? 0) + 1;
            }
        }
        $profiles = $offersAll->groupBy('supplier_id')->map(fn ($g) => ['s' => $g->first()->supplier, 'n' => $g->count(), 'best' => $bestBySupplier[$g->first()->supplier_id] ?? 0])
            ->sortBy(fn ($p) => mb_strtolower((string) ($p['s']->name ?? '')))->values();
    @endphp

    <div class="head">
        <h1><span class="logo"></span>Отчет по заявке {{ $r->request_number }}</h1>
        <div class="sub">Сформирован: {{ $generatedAt->day }} {{ $months[$generatedAt->month] }} {{ $generatedAt->year }} г. в {{ $generatedAt->format('H:i') }}</div>
    </div>

    <table class="info">
        <tr>
            <td><b>Статус:</b> {{ $statusLabel }}</td>
            <td><b>Всего позиций:</b> {{ $items->count() }}</td>
            <td><b>Запрошено поставщиков:</b> {{ $requestedSuppliers }}</td>
        </tr>
        <tr>
            <td><b>Заказчик:</b> {{ $customerName }}</td>
            <td><b>Получено предложений:</b> {{ $offersAll->count() }} ({{ $pct($offersAll->count(), $requestedPairs) }})</td>
            <td><b>Позиций с предложениями:</b> {{ $withOffers }} из {{ $items->count() }} ({{ $pct($withOffers, $items->count()) }})</td>
        </tr>
    </table>

    <div class="bar">Сводная таблица</div>
    <table class="grid">
        <thead>
            <tr>
                <th style="width:3%">№</th>
                <th>Название</th>
                <th class="num" style="width:9%">Мин. цена</th>
                <th class="num" style="width:9%">Средняя</th>
                <th class="num" style="width:9%">Макс. цена</th>
                <th class="num" style="width:5%">Предл.</th>
                <th style="width:16%">Лучший поставщик</th>
            </tr>
        </thead>
        <tbody>
            @foreach($items as $n => $item)
                @php $prices = $item->offers->pluck('price_per_unit')->map(fn ($p) => (float) $p); @endphp
                <tr class="{{ $n % 2 ? 'odd' : '' }}">
                    <td><b>{{ $item->position_number ?: $n + 1 }}</b></td>
                    <td>{{ trim(($item->brand ? $item->brand . ' ' : '') . $item->name) }}@if($item->article) / {{ $item->article }}@endif</td>
                    <td class="num blue">{{ $prices->isEmpty() ? '—' : $money($prices->min()) }}</td>
                    <td class="num">{{ $prices->isEmpty() ? '—' : $money($prices->avg()) }}</td>
                    <td class="num">{{ $prices->isEmpty() ? '—' : $money($prices->max()) }}</td>
                    <td class="num">{{ $prices->count() }}</td>
                    <td class="blue">{{ $item->offers->first()?->supplier?->name ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="page-break"></div>
    <div class="bar">Детальные предложения</div>
    @foreach($items as $n => $item)
        <div class="pos">
            <div class="pos-title">Позиция {{ $item->position_number ?: $n + 1 }}: {{ $item->name }}@if($item->brand) {{ $item->brand }}@endif</div>
            <div class="pos-meta">
                <b>Артикул:</b> {{ $item->article ?: '—' }} | <b>Марка:</b> {{ $item->brand ?: '—' }} | <b>Количество:</b> {{ $qty($item) }}
            </div>
            @if($item->offers->isEmpty())
                <div class="none">Предложений с ценой пока нет</div>
            @else
                <table class="offers">
                    <thead>
                        <tr>
                            <th style="width:22%">Поставщик</th>
                            <th class="num" style="width:9%">Цена/ед.</th>
                            <th class="num" style="width:10%">Сумма</th>
                            <th style="width:5%">НДС</th>
                            <th style="width:6%">Срок</th>
                            <th>Примечания</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($item->offers as $k => $offer)
                            <tr class="{{ $k === 0 ? 'best' : '' }}">
                                <td><span class="sup">{{ $offer->supplier->name ?? '—' }}</span>@if($k === 0)<br><span class="badge b-best">Лучшая цена</span>@endif</td>
                                <td class="num">{{ $money($offer->price_per_unit) }}@if($offer->currency && $offer->currency !== 'RUB') <span class="muted">{{ $offer->currency }}</span>@endif</td>
                                <td class="num"><b>{{ $money($offer->total_price) }}</b></td>
                                <td>
                                    @if($offer->price_includes_vat === null) <span class="muted">—</span>
                                    @elseif($offer->price_includes_vat) <span class="badge b-yes">Да</span>
                                    @else <span class="badge b-no">Нет</span>
                                    @endif
                                </td>
                                <td>{{ $offer->delivery_days ? $offer->delivery_days . ' дн.' : '—' }}</td>
                                <td class="note">{{ \Illuminate\Support\Str::limit(trim(($offer->payment_terms ? $offer->payment_terms . '. ' : '') . ($offer->notes ?? '')), 300) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    @endforeach

    @if($profiles->isNotEmpty())
        <div class="bar" style="margin-top:16px">Профили поставщиков</div>
        @foreach($profiles as $p)
            @php $s = $p['s']; @endphp
            <div class="card">
                <table>
                    <tr>
                        <td style="width:50%">
                            <span class="sup">{{ $s->name ?? '—' }}</span>
                            @if($s?->contact_person)<br><span class="muted">{{ $s->contact_person }}</span>@endif
                            <br><span class="muted">Предложений: {{ $p['n'] }} | Лучшая цена: {{ $p['best'] }}</span>
                        </td>
                        <td>
                            @if($s?->email){{ $s->email }}<br>@endif
                            @if($s?->phone){{ $s->phone }}<br>@endif
                            @if($s?->website){{ $s->website }}@endif
                        </td>
                    </tr>
                </table>
            </div>
        @endforeach
    @endif

    <div class="foot">
        Все цены указаны в рублях (₽), если не указано иное.<br>
        iqot.ru — Intelligent Quotation &amp; Offer Tracking
    </div>
</body>
</html>
