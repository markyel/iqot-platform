@extends('layouts.cabinet')

@php
    use App\Services\Admin\MailboxDashboard as MD;
    $v = $data['value'] ?? [];
    $fmt = fn ($n) => number_format((float) $n, 0, '.', ' ');
    $msk = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->timezone('Europe/Moscow')->format('d.m H:i') : '—';
    $day = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->timezone('Europe/Moscow')->format('d.m.y') : '—';
    $stateBadge = [
        'ready' => 'badge-success', 'limit' => 'badge-info', 'paused' => 'badge-warning', 'disabled' => 'badge-error', 'inactive' => 'badge-secondary',
    ];
    $qs = fn (array $over) => route('admin.progress.mailboxes', array_filter(array_merge($filters, $over), fn ($x) => $x !== null && $x !== ''));
    $pct = fn ($x) => $x === null ? '—' : rtrim(rtrim(number_format($x, 1, ',', ''), '0'), ',') . '%';
@endphp

@section('title', 'Ящики')

@push('styles')
<style>
.mbx-mobile { display: none; }
@media (max-width: 768px) { .mbx-mobile { display: inline; } .table-cards .mbx-desktop { display: none !important; } }
</style>
@endpush

@section('content')
    <x-page-header title="Ящики" description="Все почтовые ящики рассылки: пул, состояние, лимиты, отправки, ответы, спам-отказы и ошибки за 7 и 30 дней; резерв личных ящиков." />
    @include('admin.progress._nav')

    @if (! ($data['ok'] ?? false))
        <div class="card"><div class="card-body"><p>Не удалось получить данные.</p>
            <p style="color: var(--color-text-muted); font-size: var(--text-sm);">{{ $data['error'] ?? '' }}</p></div></div>
    @else
        @php($sum = $v['summary'])
        <div class="stats-grid" style="margin-bottom: var(--space-4);">
            <x-stat-card value="{{ $fmt($sum['by_state']['ready'] ?? 0) }} из {{ $fmt($sum['total']) }}" label="Готовы слать" icon="mail" icon-type="success" />
            <x-stat-card value="{{ $fmt(($sum['by_state']['paused'] ?? 0) + ($sum['by_state']['limit'] ?? 0)) }}" label="На паузе / лимит дня выбран" icon="pause-circle" icon-type="warning" />
            <x-stat-card value="{{ $fmt($sum['by_state']['disabled'] ?? 0) }}" label="Отправка отключена (спам-гвард)" icon="shield-off" icon-type="error" />
            <x-stat-card value="{{ $fmt($sum['by_state']['inactive'] ?? 0) }}" label="Выключены" icon="x-circle" icon-type="primary" />
        </div>
        <div style="margin-bottom: var(--space-5); color: var(--color-text-muted); font-size: var(--text-sm);">
            По пулам:
            @foreach (MD::POOLS as $k => $label)
                <a href="{{ $qs(['pool' => $k]) }}">{{ $label }} — {{ $fmt($sum['by_pool'][$k] ?? 0) }}</a>@if (! $loop->last) · @endif
            @endforeach
            · в резерве свободно {{ count($v['reserve']) }} (на чистых доменах {{ count(array_filter($v['reserve'], fn ($r) => ! $r['mailru'])) }})
        </div>

        <form method="GET" action="{{ route('admin.progress.mailboxes') }}" class="card" style="margin-bottom: var(--space-5);">
            <div class="card-body" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: end;">
                <label style="display: grid; gap: 4px; font-size: var(--text-sm);">Пул
                    <select name="pool" class="input">
                        <option value="">все</option>
                        @foreach (MD::POOLS as $k => $label)<option value="{{ $k }}" @selected(($filters['pool'] ?? '') === $k)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label style="display: grid; gap: 4px; font-size: var(--text-sm);">Состояние
                    <select name="state" class="input">
                        <option value="">все</option>
                        @foreach (MD::STATES as $k => $label)<option value="{{ $k }}" @selected(($filters['state'] ?? '') === $k)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label style="display: grid; gap: 4px; font-size: var(--text-sm);">Домен
                    <select name="domain" class="input">
                        <option value="">все</option>
                        @foreach (collect($v['domains'])->sort() as $d)<option value="{{ $d }}" @selected(($filters['domain'] ?? '') === $d)>{{ $d }}</option>@endforeach
                    </select>
                </label>
                <label style="display: grid; gap: 4px; font-size: var(--text-sm);">Поставщик
                    <select name="provider" class="input">
                        <option value="">все</option>
                        @foreach (['Beget', 'REG.RU', 'Timeweb', 'Sprinthost', 'Яндекс', 'Mail.ru'] as $p)<option value="{{ $p }}" @selected(($filters['provider'] ?? '') === $p)>{{ $p }}</option>@endforeach
                    </select>
                </label>
                <label style="display: grid; gap: 4px; font-size: var(--text-sm);">Поиск
                    <input type="text" name="q" value="{{ $filters['q'] ?? '' }}" class="input" placeholder="адрес, имя, причина">
                </label>
                <label style="display: grid; gap: 4px; font-size: var(--text-sm);">Сортировка
                    <select name="sort" class="input">
                        @foreach (['' => 'по номеру', 'today' => 'отправлено сегодня', 'sent7' => 'отправлено за 7 дн', 'sent30' => 'отправлено за 30 дн', 'reply' => 'доля ответов', 'spam' => 'доля спама', 'errors' => 'ошибки', 'last' => 'последняя отправка'] as $k => $label)<option value="{{ $k }}" @selected(($filters['sort'] ?? '') === $k)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <x-button type="submit" variant="primary" icon="filter">Показать</x-button>
                <a href="{{ route('admin.progress.mailboxes') }}" class="btn">Сбросить</a>
            </div>
        </form>

        <div class="card" style="margin-bottom: var(--space-6);">
            <div class="card-header"><h3 class="card-title">Ящики · {{ count($v['rows']) }}</h3></div>
            <div class="table-container">
                <table class="table table-cards" style="font-size: var(--text-sm);">
                    <thead><tr>
                        <th><a href="{{ $qs(['sort' => null]) }}">#</a></th>
                        <th>Ящик</th>
                        <th>Пул</th>
                        <th>Домен</th>
                        <th>Состояние</th>
                        <th style="text-align: right;"><a href="{{ $qs(['sort' => 'today']) }}">Сегодня / лимит</a></th>
                        <th style="text-align: right;">В очереди</th>
                        <th style="text-align: right;"><a href="{{ $qs(['sort' => 'sent7']) }}">Отпр. 7 дн</a></th>
                        <th class="mbx-desktop" style="text-align: right;"><a href="{{ $qs(['sort' => 'sent30']) }}">30 дн</a></th>
                        <th style="text-align: right;"><a href="{{ $qs(['sort' => 'reply']) }}">Ответы 7 дн</a></th>
                        <th style="text-align: right;"><a href="{{ $qs(['sort' => 'spam']) }}">Спам 7 дн</a></th>
                        <th style="text-align: right;"><a href="{{ $qs(['sort' => 'errors']) }}">Ошибки 7 дн</a></th>
                        <th><a href="{{ $qs(['sort' => 'last']) }}">Последняя</a></th>
                    </tr></thead>
                    <tbody>
                    @forelse ($v['rows'] as $r)
                        <tr>
                            <td data-label="#"><div class="cell">{{ $r['id'] }}</div></td>
                            <td data-label="Ящик"><div class="cell">
                                <a href="{{ route('admin.progress.mailbox', $r['id']) }}"><b>{{ $r['email'] }}</b></a>
                                <div style="color: var(--color-text-muted);">{{ $r['name'] }}@if ($r['template']) · {{ $r['template'] }}@endif</div>
                            </div></td>
                            <td data-label="Пул"><div class="cell">
                                {{ MD::POOLS[$r['pool']] ?? $r['pool'] }}
                                @if ($r['owner'])<div style="color: var(--color-text-muted);">{{ $r['owner']->email }}</div>
                                @elseif ($r['pool'] === 'personal')<div style="color: var(--color-text-muted);">заменён</div>@endif
                            </div></td>
                            <td data-label="Домен"><div class="cell">
                                {{ $r['domain'] }}
                                <div style="color: var(--color-text-muted);">{{ $r['provider'] }}@if ($r['domain_spam'] !== null) · спам домена {{ $pct($r['domain_spam']) }}@endif @if ($r['mailru']) · <span title="письма на Mail.ru стоят (гвард)">Mail.ru ✕</span>@endif</div>
                            </div></td>
                            <td data-label="Состояние"><div class="cell">
                                <span class="badge {{ $stateBadge[$r['state']] }}">{{ MD::STATES[$r['state']] }}</span>
                                @if ($r['state'] === 'paused')<div style="color: var(--color-text-muted);">до {{ $msk($r['blocked_until']) }}</div>@endif
                                @if ($r['reason'] !== '' && in_array($r['state'], ['disabled', 'inactive', 'paused'], true))
                                    <div style="color: var(--color-text-muted); max-width: 260px;" title="{{ $r['reason'] }}">{{ \Illuminate\Support\Str::limit($r['reason'], 70) }}</div>
                                @endif
                            </div></td>
                            <td data-label="Сегодня / лимит" style="text-align: right;"><div class="cell">{{ $fmt($r['today']) }} / {{ $fmt($r['limit']) }}</div></td>
                            <td data-label="В очереди" style="text-align: right;"><div class="cell">{{ $r['pending'] ? $fmt($r['pending']) : '—' }}</div></td>
                            <td data-label="Отпр. 7 / 30 дн" style="text-align: right;"><div class="cell">{{ $fmt($r['s7']) }}<span class="mbx-mobile"> / {{ $fmt($r['s30']) }}</span></div></td>
                            <td data-label="30 дн" class="mbx-desktop" style="text-align: right;"><div class="cell">{{ $fmt($r['s30']) }}</div></td>
                            <td data-label="Ответы 7 дн" style="text-align: right;"><div class="cell">{{ $r['r7'] ? $fmt($r['r7']) . ' (' . $pct($r['reply7']) . ')' : '—' }}</div></td>
                            <td data-label="Спам 7 дн" style="text-align: right; {{ ($r['spam7pct'] ?? 0) > 3 ? 'color: var(--red-600); font-weight: 600;' : '' }}"><div class="cell">{{ $r['spam7'] ? $fmt($r['spam7']) . ' (' . $pct($r['spam7pct']) . ')' : '—' }}</div></td>
                            <td data-label="Ошибки 7 дн" style="text-align: right; {{ $r['errors7'] > 0 ? 'color: var(--red-600);' : '' }}"><div class="cell">{{ $r['errors7'] ?: '—' }}</div></td>
                            <td data-label="Последняя"><div class="cell">{{ $msk($r['last_sent']) }}</div></td>
                        </tr>
                    @empty
                        <tr><td colspan="13" style="color: var(--color-text-muted);">Нет ящиков под фильтр.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Резерв личных ящиков · свободно {{ count($v['reserve']) }}</h3></div>
            <div class="card-body" style="color: var(--color-text-muted); font-size: var(--text-sm); padding-bottom: 0;">
                Выдаются клиентам при первой заявке: сначала на чистых доменах (вне гварда Mail.ru), перед выдачей — проверка входа SMTP;
                ящик, заведённый пополнением, — только при опубликованной DKIM. Пополнение — раз в час до {{ config('services.personal_senders.reserve_target', 10) }} на чистых доменах.
            </div>
            <div class="table-container">
                <table class="table" style="font-size: var(--text-sm);">
                    <thead><tr><th>#</th><th>Ящик</th><th>Домен</th><th>Поставщик</th><th>Откуда</th><th>DKIM</th><th>Mail.ru</th><th>Заведён</th></tr></thead>
                    <tbody>
                    @forelse ($v['reserve'] as $r)
                        <tr>
                            <td>{{ $r['id'] }}</td>
                            <td><b>{{ $r['email'] }}</b></td>
                            <td>{{ $r['domain'] }}</td>
                            <td>{{ $r['provider'] }}</td>
                            <td>{{ $r['new'] ? 'пополнение' : 'старый резерв' }}</td>
                            <td>{!! $r['dkim'] ? '<span class="badge badge-success">есть</span>' : '<span class="badge badge-secondary">нет</span>' !!}</td>
                            <td>{!! $r['mailru'] ? '<span class="badge badge-warning">гвард</span>' : '<span class="badge badge-success">чисто</span>' !!}</td>
                            <td>{{ $day($r['created']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" style="color: var(--color-text-muted);">Резерв пуст.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
