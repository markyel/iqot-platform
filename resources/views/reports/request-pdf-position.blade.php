{{-- Карточка позиции с предложениями (отчёт по заявке). $p — позиция из RequestReportData, $contacts — контакты под поставщиком (заявка на 1 позицию). --}}
@php
    use App\Services\Reports\RequestReportData as D;
    $nb = D::NB;
    $c = count($p['offers']);
    $ap = fn (array $o) => $o['fx'] && $o['rate'] !== null ? '≈' . $nb : '';
    // Не разрывать блок между страницами — только если он невысокий: высоту задают примечания поставщиков, а не число
    // строк (09.12.2026: 5 предложений с длинными примечаниями уехали со 2-й страницы, первая осталась пустой).
    $keep = array_sum(array_map(fn ($o) => max(2, (int) ceil((mb_strlen($o['terms']) + min(320, mb_strlen($o['note']))) / 105)), $p['offers'])) <= 14;
    $parts = array_filter([$p['brand'], $p['article'] !== '' ? 'арт.' . $nb . $p['article'] : '', D::qty($p['qty'], $p['unit'])]);
@endphp
<div class="pos{{ $keep ? ' keep' : '' }}" style="margin-top:{{ $top }}px">
    <table class="pos-h"><tr>
        <td class="first"><span class="num">{{ $p['n'] }}</span></td>
        <td><div class="pos-name">{{ $p['name'] }}</div><div class="pos-meta">{{ implode('  ·  ', $parts) }}</div></td>
        <td class="lastc"><span class="cnt">{{ $c }} {{ D::plural($c, 'предложение', 'предложения', 'предложений') }}</span>
            @if ($p['min'] !== null)<br>{{ $p['pricedCount'] > 1 ? 'от ' . D::money($p['min']) . ' до ' . D::money($p['max']) : D::money($p['min']) }}@endif
        </td>
    </tr></table>
    @if ($c === 0)
        <div class="mt" style="padding:8px 6px">Предложений с ценой пока нет.</div>
    @else
        <table class="grid offers">
            <thead><tr>
                <th style="width:18px">#</th>
                <th style="width:{{ $supW ?? ($contacts ? 190 : 160) }}px">{{ $contacts ? 'Поставщик и контакты' : 'Поставщик' }}</th>
                <th class="r" style="width:78px">Цена за ед.</th>
                <th class="r" style="width:48px">К лучшей</th>
                <th class="r" style="width:84px">Сумма</th>
                <th style="width:52px">НДС</th>
                <th class="r" style="width:42px">Срок</th>
                <th>Условия и примечания поставщика</th>
            </tr></thead>
            <tbody>
            @foreach ($p['offers'] as $k => $o)
                @php [$vc, $vt] = D::vat($o['vat']); @endphp
                <tr class="{{ $o['win'] ? 'win' : '' }}">
                    <td class="no">{{ $k + 1 }}</td>
                    <td>
                        <span class="sup">{{ $o['sup'] }}</span>
                        @if ($o['win']){!! $contacts ? ' ' : '<br>' !!}<span class="tag">ВЫГОДНЕЕ ВСЕГО</span>@endif
                        @if ($contacts)
                            @php $line2 = implode(' · ', array_filter([$o['email'], $o['site']])); @endphp
                            <div class="contact mt">{{ $o['contact'] !== '' ? $o['contact'] . ', ' : '' }}{{ $o['phone'] ?: '' }}@if ($line2 !== '')<br>{{ $line2 }}@endif</div>
                        @endif
                    </td>
                    <td class="r">
                        @if ($o['rub'] !== null)
                            <span class="{{ $o['win'] ? 'best' : 'sum' }}">{{ $ap($o) }}{{ D::money($o['rub']) }}</span>
                            @if ($o['fx'])<div class="fx">{{ D::fxLine($o) }}</div>@endif
                        @else
                            <span class="sum">{{ D::money($o['orig'], $o['cur']) }}</span><div class="nofx">курс не задан</div>
                        @endif
                    </td>
                    <td class="r mt">{{ $o['diff'] === null ? '—' : '+' . $o['diff'] . '%' }}</td>
                    <td class="r sum">{{ $o['rub'] !== null ? $ap($o) . D::money($o['sum']) : D::money($o['sum'], $o['cur']) }}</td>
                    <td><span class="chip {{ $vc }}">{{ $vt }}</span></td>
                    <td class="r">{{ D::days($o['days']) }}</td>
                    <td>@if ($o['terms'] !== '')<span class="terms">{{ rtrim($o['terms'], '. ') }}.</span> @endif{{ $o['note'] !== '' ? \Illuminate\Support\Str::limit($o['note'], 320) : ($o['terms'] !== '' ? '' : '—') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
