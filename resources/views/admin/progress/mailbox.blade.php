@extends('layouts.cabinet')

@php
    use App\Services\Admin\MailboxDashboard as MD;
    $v = $data['value'] ?? null;
    $s = $v['s'] ?? null;
    $fmt = fn ($n) => number_format((float) $n, 0, '.', ' ');
    $msk = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->timezone('Europe/Moscow')->format('d.m.y H:i') : '—';
    $statusBadge = [
        'sent' => 'badge-success', 'replied' => 'badge-success', 'reply_processed' => 'badge-success', 'in_conversation' => 'badge-success',
        'pending' => 'badge-info', 'sending' => 'badge-info', 'error' => 'badge-error', 'cancelled' => 'badge-secondary',
    ];
    if ($s) {
        $state = match (true) {
            (int) $s->is_active !== 1 => 'inactive',
            (int) $s->sending_disabled === 1 => 'disabled',
            $s->blocked_until && \Illuminate\Support\Carbon::parse($s->blocked_until)->isFuture() => 'paused',
            default => 'ready',
        };
        $tot = ['sent' => 0, 'replied' => 0, 'spam' => 0, 'dead' => 0, 'errors' => 0];
        foreach ($v['daily'] as $d) { foreach ($tot as $k => $_) { $tot[$k] += $d[$k] ?? 0; } }
    }
@endphp

@section('title', $s ? $s->email : 'Ящик')

@section('content')
    <x-page-header :title="$s ? $s->email : 'Ящик'" description="Профиль, состояние и статистика ящика за 30 дней." />
    @include('admin.progress._nav')
    <p style="margin-bottom: var(--space-4);"><a href="{{ route('admin.progress.mailboxes') }}">← Все ящики</a></p>

    @if (! ($data['ok'] ?? false) || ! $s)
        <div class="card"><div class="card-body"><p>Не удалось получить данные.</p>
            <p style="color: var(--color-text-muted); font-size: var(--text-sm);">{{ $data['error'] ?? '' }}</p></div></div>
    @else
        <div class="stats-grid" style="margin-bottom: var(--space-5);">
            <x-stat-card value="{{ $fmt($tot['sent']) }}" label="Отправлено за 30 дней" icon="send" icon-type="primary" />
            <x-stat-card value="{{ $fmt($tot['replied']) }}{{ $tot['sent'] ? ' (' . round(100 * $tot['replied'] / $tot['sent'], 1) . '%)' : '' }}" label="Ответили" icon="message-circle" icon-type="success" />
            <x-stat-card value="{{ $fmt($tot['spam']) }}{{ $tot['sent'] ? ' (' . round(100 * $tot['spam'] / $tot['sent'], 1) . '%)' : '' }}" label="Спам-отказы" icon="shield-off" icon-type="{{ $tot['sent'] && $tot['spam'] / $tot['sent'] > 0.03 ? 'error' : 'warning' }}" />
            <x-stat-card value="{{ $fmt($tot['dead']) }} / {{ $fmt($tot['errors']) }}" label="Мёртвые адреса / ошибки отправки" icon="alert-triangle" icon-type="error" />
        </div>

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr)); gap: var(--space-5); margin-bottom: var(--space-6);">
            <div class="card">
                <div class="card-header"><h3 class="card-title">Ящик</h3></div>
                <div class="card-body">
                    <table class="table table-kv" style="font-size: var(--text-sm);"><tbody>
                        <tr><td>#</td><td>{{ $s->id }}</td></tr>
                        <tr><td>Состояние</td><td>
                            <span class="badge {{ ['ready' => 'badge-success', 'paused' => 'badge-warning', 'disabled' => 'badge-error', 'inactive' => 'badge-secondary'][$state] }}">{{ MD::STATES[$state] }}</span>
                            @if ($state === 'paused') до {{ $msk($s->blocked_until) }}@endif
                        </td></tr>
                        @if ($s->block_reason)<tr><td>Причина</td><td>{{ $s->block_reason }}</td></tr>@endif
                        <tr><td>Блокировок</td><td>{{ (int) $s->block_count }}@if ($s->last_block_at) · последняя {{ $msk($s->last_block_at) }}@endif</td></tr>
                        <tr><td>Пул</td><td>{{ MD::POOLS[$s->pool ?: 'main'] ?? $s->pool }}</td></tr>
                        <tr><td>Отправитель</td><td>{{ trim((string) ($s->sender_full_name ?: $s->sender_name)) ?: '—' }}</td></tr>
                        <tr><td>Лимит в день</td><td>{{ $fmt($s->daily_limit) }} · пауза между письмами {{ (int) $s->send_delay_seconds }} с</td></tr>
                        <tr><td>Последняя отправка</td><td>{{ $msk($s->last_send_at) }}</td></tr>
                        <tr><td>Шаблон</td><td>{{ $v['template'] ?? '—' }}</td></tr>
                        <tr><td>SMTP</td><td>{{ $s->smtp_server }}:{{ $s->smtp_port }} ({{ $v['provider'] }})</td></tr>
                        <tr><td>IMAP</td><td>{{ $s->imap_server ?: '—' }}{{ $s->imap_port ? ':' . $s->imap_port : '' }}</td></tr>
                        <tr><td>Заведён</td><td>{{ $msk($s->created_at) }}</td></tr>
                    </tbody></table>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h3 class="card-title">Домен {{ $v['domain'] }}</h3></div>
                <div class="card-body" style="font-size: var(--text-sm);">
                    @php($h = $v['domain_health'])
                    @if ($h)
                        <p>За 7 дней (основной пул): отправлено {{ $fmt($h['sent']) }}, спам-отказов {{ $fmt($h['spam']) }} ({{ $h['spam_pct'] }}%), мёртвых {{ $fmt($h['dead']) }}.</p>
                        <p>Ящиков на домене: рабочих {{ $h['working'] }}, с отключённой отправкой {{ $h['disabled'] }}, выключено {{ $h['off'] }}.</p>
                        <p>
                            @if (\App\Services\Senders\DomainHealth::isLive($h, (float) config('services.mailbox_replenish.max_spam_pct', 3), (int) config('services.mailbox_replenish.min_sent', 50)))
                                <span class="badge badge-success">живой домен</span>
                            @elseif ($h['sent'] < (int) config('services.mailbox_replenish.min_sent', 50))
                                <span class="badge badge-secondary">мало отправок для оценки</span>
                            @else
                                <span class="badge badge-error">домен горит</span>
                            @endif
                        </p>
                    @else
                        <p style="color: var(--color-text-muted);">Нет данных по домену в основном пуле.</p>
                    @endif
                    @if (in_array($v['domain'], \App\Services\Senders\MailRoutes::dirtyDomains(), true))
                        <p><span class="badge badge-warning">служба остановлена</span> с этого домена не уходят письма поставщикам на Mail.ru или Яндексе — <a href="{{ route('admin.progress.mail-routes') }}">почтовые службы</a>.</p>
                    @endif
                </div>

                <div class="card-header"><h3 class="card-title">Организация и владелец</h3></div>
                <div class="card-body" style="font-size: var(--text-sm);">
                    <p>Организация: {{ $v['org'] ? $v['org']->name . ($v['org']->inn ? ', ИНН ' . $v['org']->inn : '') : '—' }}</p>
                    @if ($v['owner'])
                        <p>Личный ящик клиента: <a href="{{ route('admin.users.sender.show', $v['owner']->id) }}">{{ $v['owner']->name }} ({{ $v['owner']->email }})</a>,
                            режим {{ $v['owner']->send_mode === 'anonymous' ? 'анонимный' : 'личный' }}</p>
                    @endif
                    @if (count($v['open_requests']))
                        <p>Закреплённые открытые заявки:</p>
                        <ul style="margin: 0; padding-left: 18px;">
                            @foreach ($v['open_requests'] as $r)
                                <li><a href="{{ route('admin.progress.request', $r->id) }}">{{ $r->request_number }}</a> — {{ $r->status }}, {{ $r->send_mode === 'anonymous' ? 'анонимно' : 'лично' }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>

        <div class="card" style="margin-bottom: var(--space-6);">
            <div class="card-header"><h3 class="card-title">По дням (МСК), 30 дней</h3></div>
            <div class="table-container">
                <table class="table" style="font-size: var(--text-sm);">
                    <thead><tr><th>День</th><th style="text-align: right;">Отправлено</th><th style="text-align: right;">Ответили</th><th style="text-align: right;">Спам-отказы</th><th style="text-align: right;">Мёртвые</th><th style="text-align: right;">Ошибки</th></tr></thead>
                    <tbody>
                    @forelse ($v['daily'] as $d => $x)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($d)->format('d.m.y, D') }}</td>
                            <td style="text-align: right;">{{ $fmt($x['sent']) }}</td>
                            <td style="text-align: right;">{{ $x['replied'] ?: '—' }}</td>
                            <td style="text-align: right; {{ $x['spam'] > 0 ? 'color: var(--red-600);' : '' }}">{{ $x['spam'] ?: '—' }}</td>
                            <td style="text-align: right;">{{ $x['dead'] ?: '—' }}</td>
                            <td style="text-align: right; {{ $x['errors'] > 0 ? 'color: var(--red-600);' : '' }}">{{ $x['errors'] ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="color: var(--color-text-muted);">За 30 дней писем не было.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card" style="margin-bottom: var(--space-6);">
            <div class="card-header"><h3 class="card-title">Последние письма</h3></div>
            <div class="table-container">
                <table class="table" style="font-size: var(--text-sm);">
                    <thead><tr><th>#</th><th>Кому</th><th>Тема</th><th>Статус</th><th>Отправлено</th><th>Ошибка</th></tr></thead>
                    <tbody>
                    @forelse ($v['recent'] as $m)
                        <tr>
                            <td>{{ $m->id }}</td>
                            <td>{{ $m->to_email }}</td>
                            <td class="wrap">{{ \Illuminate\Support\Str::limit((string) $m->subject, 60) }}</td>
                            <td><span class="badge {{ $statusBadge[$m->status] ?? 'badge-secondary' }}">{{ $m->status }}</span>@if ($m->retry_count) · повтор {{ $m->retry_count }}@endif</td>
                            <td>{{ $msk($m->sent_at) }}</td>
                            <td class="wrap" style="max-width: 320px; color: var(--color-text-muted);" title="{{ $m->error_message }}">{{ \Illuminate\Support\Str::limit((string) $m->error_message, 90) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="color: var(--color-text-muted);">Писем нет.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card" style="margin-bottom: var(--space-6);">
            <div class="card-header"><h3 class="card-title">Отказы доставки (последние 15)</h3></div>
            <div class="table-container">
                <table class="table" style="font-size: var(--text-sm);">
                    <thead><tr><th>Когда</th><th>Адресат</th><th>Вид</th><th>Текст</th></tr></thead>
                    <tbody>
                    @forelse ($v['bounces'] as $b)
                        <tr>
                            <td>{{ $msk($b->created_at) }}</td>
                            <td>{{ $b->failed_recipient ?: '—' }}</td>
                            <td><span class="badge {{ $b->bounce_reason === 'spam' ? 'badge-error' : 'badge-secondary' }}">{{ ['spam' => 'спам', 'forwarded' => 'копия при пересылке', 'permanent' => 'адреса нет'][$b->bounce_reason] ?? ($b->bounce_reason ?: '—') }}</span></td>
                            <td class="wrap" style="max-width: 520px; color: var(--color-text-muted);">{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', (string) $b->body_text), 200) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" style="color: var(--color-text-muted);">Отказов нет.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">Действующие паузы получателей · {{ count($v['pauses']) }}</h3></div>
            <div class="table-container">
                <table class="table" style="font-size: var(--text-sm);">
                    <thead><tr><th>Получатель</th><th>Охват</th><th>До</th><th>Сигналов</th><th>Причина</th></tr></thead>
                    <tbody>
                    @forelse ($v['pauses'] as $p)
                        <tr>
                            <td>{{ $p->recipient_email }}</td>
                            <td>{{ $p->scope === 'mailbox' ? 'этот ящик' : 'домен ' . $p->sender_domain }}</td>
                            <td>{{ $msk($p->paused_until) }}</td>
                            <td>{{ $p->signals }}</td>
                            <td class="wrap" style="color: var(--color-text-muted);">{{ \Illuminate\Support\Str::limit((string) $p->last_reason, 100) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" style="color: var(--color-text-muted);">Пауз нет.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
