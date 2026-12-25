{{-- Ход заявки по позициям (App\Services\Admin\RequestFunnel): подбор → письма → ответы → цены. --}}
@php
    $t = $funnel['totals'];
    $msk = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d, 'UTC')->timezone('Europe/Moscow')->format('d.m H:i') : '—';
    $money = fn ($p, $cur) => number_format((float) $p, 2, ',', ' ') . ' ' . (['RUB' => '₽', 'USD' => '$', 'EUR' => '€'][$cur] ?? $cur);
    $kinds = [
        'price' => ['Цена', 'var(--success-700)'], 'question' => ['Вопрос', 'var(--warning-700)'], 'rejection' => ['Отказ', 'var(--error-700)'],
        'reply' => ['Ответил', 'var(--neutral-800)'], 'auto' => ['Автоответ', 'var(--neutral-500)'], 'sent' => ['Ждём ответа', 'var(--neutral-500)'],
        'pending' => ['В очереди', 'var(--neutral-500)'], 'error' => ['Не доставлено', 'var(--error-700)'], 'cancelled' => ['Отменено', 'var(--neutral-500)'],
    ];
    $tones = ['ok' => 'var(--success-700)', 'bad' => 'var(--error-700)', 'wait' => 'var(--neutral-600)', 'muted' => 'var(--neutral-500)'];
    $siteGroups = [
        'asked' => 'Спросили', 'pool' => 'В подборе, ещё не спросили', 'outside' => 'Есть в базе, но не в подборе',
        'checking' => 'На проверке', 'unchecked' => 'Не проверены', 'rejected' => 'Не подошли',
    ];
@endphp

@once
    @push('styles')
    <style>
        .rf-table td { vertical-align: top; }
        .rf-table .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .rf-table tbody.rf-item > tr > td { border-bottom: none; }
        .rf-table tbody.rf-item > tr:last-child > td { border-bottom: 1px solid var(--neutral-200); padding-top: 0; }
        .rf-table tbody.rf-item > tr:hover { background: none; }
        .rf-muted { color: var(--neutral-500); font-size: var(--text-xs); }
        .rf-table details > summary { cursor: pointer; color: var(--primary-700); font-size: var(--text-sm); padding: var(--space-1) 0; }
        .rf-details { display: grid; gap: var(--space-4); padding: var(--space-3) 0; }
        .rf-details h4 { margin: 0 0 var(--space-2); font-size: var(--text-sm); font-weight: 600; }
        .rf-sites { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: var(--space-4); }
        .rf-sites ul { margin: 0; padding: 0; list-style: none; font-size: var(--text-xs); max-height: 260px; overflow-y: auto; }
        .rf-sites li { padding: 2px 0; overflow-wrap: anywhere; }
    </style>
    @endpush
@endonce

<div class="stats-grid" style="margin-bottom: var(--space-6);">
    <x-stat-card value="{{ $t['items'] }}" label="Позиций" icon="package" icon-type="primary" />
    <x-stat-card value="{{ $t['without_letters'] }}" label="Позиций без единого письма" icon="alert-triangle" icon-type="{{ $t['without_letters'] > 0 ? 'warning' : 'primary' }}" />
    <x-stat-card value="{{ $t['sent'] }}" label="{{ $t['pending'] > 0 ? 'Запросов отправлено, ещё ' . $t['pending'] . ' в очереди' : 'Запросов отправлено' }}" icon="send" icon-type="primary" />
    <x-stat-card value="{{ $t['replied'] }}" label="Ответов" icon="mail" icon-type="primary" />
    <x-stat-card value="{{ $t['priced'] }}" label="Позиций с ценой, из них с {{ $t['target'] }} и больше: {{ $t['full'] }}" icon="check-circle" icon-type="success" />
</div>

@if ($funnel['sender'] && ! $funnel['sender']['ok'])
<div class="alert alert-warning" style="margin-bottom: var(--space-6);">
    <i data-lucide="alert-triangle" class="icon-sm"></i>
    <div>Ящик заявки {{ $funnel['sender']['email'] }} сейчас отключён от рассылки. Другой ящик заявка получит с ближайшим планом.</div>
</div>
@endif

<div class="card" style="margin-bottom: var(--space-6);">
    <div class="card-header">
        <h3 style="margin: 0; font-size: var(--text-lg); font-weight: 600;">Позиции и ход рассылки</h3>
    </div>
    <div class="card-body" style="padding: 0;">
        <div class="table-container" style="border: none;">
            <table class="table rf-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Позиция</th>
                        <th class="num" title="Поставщики, подходящие по типу и области, и те, у кого товар нашёлся на сайте, включая уже спрошенных">В подборе</th>
                        <th class="num" title="Сайты из поиска Яндекса по этой позиции">Найдено сайтов</th>
                        <th class="num">Отправлено</th>
                        <th class="num">Ответили</th>
                        <th class="num">Цен</th>
                    </tr>
                </thead>
                @foreach ($funnel['items'] as $i)
                    @php($g = $i['sites']['groups'])
                    <tbody class="rf-item">
                        <tr>
                            <td>{{ $i['pos'] ?? $loop->iteration }}</td>
                            <td>
                                <div style="font-weight: 500; color: var(--neutral-900);">{{ $i['name'] }}</div>
                                <div class="rf-muted">
                                    {{ implode(' · ', array_filter([$i['brand'], $i['article'], \App\Support\Format::qty($i['qty'] ?? 1) . ' ' . $i['unit']])) }}
                                </div>
                                <div class="rf-muted">{{ $i['type'] ?? 'тип не определён' }} / {{ $i['domain'] ?? 'область не определена' }}</div>
                            </td>
                            <td class="num" style="{{ $i['pool'] === 0 ? 'color: var(--error-700);' : '' }}">
                                {{ $i['pool'] }}
                                @if ($i['left'] > 0)<div class="rf-muted">не спросили {{ $i['left'] }}</div>@endif
                            </td>
                            <td class="num">
                                {{ $i['sites']['total'] ?: '—' }}
                                @if (count($g['outside']) > 0)<div class="rf-muted">вне подбора {{ count($g['outside']) }}</div>@endif
                                @if (count($g['unchecked']) > 0)<div class="rf-muted">не проверено {{ count($g['unchecked']) }}</div>@endif
                            </td>
                            <td class="num">
                                {{ $i['sent'] }}
                                @if ($i['pending'] > 0)<div class="rf-muted">в очереди {{ $i['pending'] }}</div>@endif
                                @if ($i['failed'] > 0)<div class="rf-muted">не ушло {{ $i['failed'] }}</div>@endif
                            </td>
                            <td class="num">
                                {{ $i['replied'] }}
                                @if ($i['rejected'] > 0)<div class="rf-muted">отказов {{ $i['rejected'] }}</div>@endif
                                @if ($i['questions'] > 0)<div class="rf-muted">вопросов {{ $i['questions'] }}</div>@endif
                            </td>
                            <td class="num"><strong>{{ $i['priced'] }}</strong><div class="rf-muted">из {{ $i['target'] }}</div></td>
                        </tr>
                        <tr>
                            <td></td>
                            <td colspan="6">
                                <div style="color: {{ $tones[$i['verdict']['tone']] }}; font-size: var(--text-sm);">{{ $i['verdict']['text'] }}</div>
                                @if ($i['letters'] !== [] || $i['waiting'] !== [] || $i['sites']['total'] > 0)
                                <details>
                                    <summary>Поставщики и сайты</summary>
                                    <div class="rf-details">
                                        @if ($i['letters'] !== [])
                                        <div class="table-container">
                                            <table class="table">
                                                <thead><tr><th>Поставщик</th><th>Письмо</th><th>Итог</th><th>Что ответил</th></tr></thead>
                                                <tbody>
                                                    @foreach ($i['letters'] as $l)
                                                    <tr>
                                                        <td>{{ $l['supplier'] }}<div class="rf-muted">{{ $l['email'] }}</div></td>
                                                        <td style="white-space: nowrap;">{{ $msk($l['at']) }}<div class="rf-muted">с {{ $l['from'] }}</div></td>
                                                        <td style="white-space: nowrap; color: {{ $kinds[$l['kind']][1] }};">
                                                            {{ $kinds[$l['kind']][0] }}
                                                            @if ($l['price'] !== null)<div>{{ $money($l['price'], $l['currency']) }}</div>@endif
                                                            @if ($l['reply_at'])<div class="rf-muted">{{ $msk($l['reply_at']) }}</div>@endif
                                                        </td>
                                                        <td style="font-size: var(--text-xs);">{{ $l['reply_text'] ?? ($l['kind'] === 'error' ? \Illuminate\Support\Str::limit((string) $l['error'], 200) : '') }}</td>
                                                    </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                        @endif
                                        @if ($i['waiting'] !== [])
                                        <div>
                                            <h4>В подборе, письма ещё не было ({{ count($i['waiting']) }})</h4>
                                            <div style="font-size: var(--text-xs);">
                                                @foreach (array_slice($i['waiting'], 0, 60) as $w){{ $w['name'] }}{{ $w['rotation'] ? ' (ящик писал недавно)' : '' }}{{ $loop->last ? '' : ', ' }}@endforeach{{ count($i['waiting']) > 60 ? ' и ещё ' . (count($i['waiting']) - 60) : '' }}
                                            </div>
                                        </div>
                                        @endif
                                        @if ($i['sites']['total'] > 0)
                                        <div>
                                            <h4>Сайты из поиска по позиции ({{ $i['sites']['total'] }})</h4>
                                            <div class="rf-sites">
                                                @foreach ($siteGroups as $key => $label)
                                                    @continue($g[$key] === [])
                                                    <div>
                                                        <div style="font-size: var(--text-xs); font-weight: 600; margin-bottom: var(--space-1);">{{ $label }}: {{ count($g[$key]) }}</div>
                                                        <ul>
                                                            @foreach ($g[$key] as $s)
                                                            <li><a href="{{ \Illuminate\Support\Str::startsWith($s['url'], ['http://', 'https://']) ? $s['url'] : '#' }}" target="_blank" rel="noopener noreferrer">{{ $s['host'] }}</a>@if ($s['note'])<span class="rf-muted"> — {{ \Illuminate\Support\Str::limit($s['note'], 120) }}</span>@endif</li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                        @endif
                                    </div>
                                </details>
                                @endif
                            </td>
                        </tr>
                    </tbody>
                @endforeach
            </table>
        </div>
    </div>
</div>
