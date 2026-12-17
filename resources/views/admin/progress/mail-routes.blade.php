@extends('layouts.cabinet')

@php
    use App\Support\Mail\MailService;
    $v = $data['value'] ?? null;
    $fmt = fn ($n) => number_format((float) $n, 0, '.', ' ');
    $pct = fn ($x) => $x === null ? '—' : rtrim(rtrim(number_format($x, 1, ',', ''), '0'), ',') . '%';
    $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->timezone('Europe/Moscow')->format('d.m') : '';
    $rows = collect($v['services'] ?? [])->flatMap(fn ($s) => array_values($s['rows']));
    $badge = function (array $r) use ($day, $v) {
        $on = ($v['mode'] ?? '') === 'on';
        return match (true) {
            $r['watch_only'] => $r['verdict'] === 'bad' ? ['badge-warning', 'плохо, только наблюдаем'] : ['badge-secondary', 'наблюдаем'],
            $r['status'] === 'paused' => ['badge-error', ($on || str_starts_with((string) $r['why'], 'из ручного') ? 'остановлено' : 'остановил бы') . ' до ' . $day($r['until'])],
            $r['status'] === 'trial' => ['badge-info', 'проба'],
            $r['verdict'] === 'kept' => ['badge-warning', 'плохо, но заменить некем'],
            $r['n'] < 8 => ['badge-secondary', 'мало писем'],
            default => ['badge-success', 'пишем'],
        };
    };
@endphp

@section('title', 'Почтовые службы')

@section('content')
    <x-page-header title="Почтовые службы" description="Каким почтовым службам получателей с каких наших доменов писать. Автомат решает каждую ночь по отказам, ответам и контрольным письмам за три недели." />
    @include('admin.progress._nav')

    @if (! ($data['ok'] ?? false))
        <div class="card"><div class="card-body"><p>Не удалось получить данные.</p>
            <p style="color: var(--color-text-muted); font-size: var(--text-sm);">{{ $data['error'] ?? '' }}</p></div></div>
    @elseif ($v === null)
        <div class="card"><div class="card-body"><p>Оценки ещё не было: первая — в 06:50 МСК.</p></div></div>
    @else
        @if ($v['mode'] !== 'on')
            <div class="card" style="margin-bottom: var(--space-5);"><div class="card-body">
                <span class="badge badge-info">Режим наблюдения</span>
                Автомат только показывает, что сделал бы. Сейчас работает ручной список доменов для Mail.ru.
            </div></div>
        @endif
        <div class="stats-grid" style="margin-bottom: var(--space-5);">
            <x-stat-card value="{{ $fmt($rows->where('status', 'paused')->count()) }}" label="{{ $v['mode'] === 'on' ? 'Остановлено пар' : 'Остановил бы пар' }} «домен → служба»" icon="pause-circle" icon-type="warning" />
            <x-stat-card value="{{ $fmt($rows->where('status', 'trial')->count()) }}" label="На пробе после паузы" icon="refresh-cw" icon-type="primary" />
            <x-stat-card value="{{ $fmt(collect($v['services'])->where('closed', true)->count()) }}" label="Служб отказывают всем" icon="x-circle" icon-type="error" />
            <x-stat-card value="{{ \Illuminate\Support\Carbon::parse($v['at'])->timezone('Europe/Moscow')->format('d.m H:i') }}" label="Последняя оценка, МСК" icon="clock" icon-type="primary" />
        </div>

        @foreach ($v['services'] as $service => $s)
            @continue($s['letters'] < 30 && ! collect($s['rows'])->contains(fn ($r) => $r['status'] !== 'active'))
            <div class="card" style="margin-bottom: var(--space-5);">
                <div class="card-header">
                    <h3 class="card-title">{{ MailService::label((string) $service) }}</h3>
                    <span style="color: var(--color-text-muted); font-size: var(--text-sm);">
                        писем {{ $fmt($s['letters']) }}@if ($s['bench'] !== null), обычно отвечают {{ $pct($s['bench']) }}@endif
                        @if ($s['short']) · <span class="badge badge-warning">мало хороших доменов</span>@endif
                    </span>
                </div>
                @if ($s['closed'])
                    <div class="card-body"><span class="badge badge-error">Отказывает почти всем нашим доменам</span>
                        Смена ящика не поможет: поставщикам на этой службе лучше звонить или искать другой адрес.</div>
                @endif
                <div class="table-container">
                    <table class="table">
                        <thead><tr><th>Домен</th><th>Решение</th><th>Писем</th><th>Спам-отказы</th><th>Отвечают</th><th>Контрольное письмо</th><th>Почему</th></tr></thead>
                        <tbody>
                            @foreach (collect($s['rows'])->sortByDesc('n') as $domain => $r)
                                @php([$cls, $text] = $badge($r))
                                <tr>
                                    <td><strong>{{ $domain }}</strong></td>
                                    <td><span class="badge {{ $cls }}">{{ $text }}</span></td>
                                    <td>{{ $fmt($r['n']) }}</td>
                                    <td>{{ $r['n'] >= 8 ? $pct(min(100, $r['spam_pct'])) : '—' }}</td>
                                    <td>{{ $r['aged'] >= 10 ? $pct($r['reply_pct']) : '—' }}</td>
                                    <td>{{ ['inbox' => 'Входящие', 'spam' => 'Спам'][$r['probe']] ?? '—' }}</td>
                                    <td class="wrap">{{ $r['why'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    @endif
@endsection
