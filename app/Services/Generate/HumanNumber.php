<?php

namespace App\Services\Generate;

use App\Support\Senders\OrgText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Свой журнал заявок у каждого ящика (решение владельца 17.12.2026): вид номера, буквы и начальный номер — постоянные,
 * дальше счёт идёт по порядку. Виды — как нумеруют сами фирмы: «СН-214», «1840/26», «17.12/3», «АК-96», «12-655».
 *
 * Голых чисел не бывает: они совпали бы с ценой или артикулом в ответе поставщика. Латиницы нет — по ней приём
 * отличает прежние короткие метки (IncomingEmailRouter::mentionsNumber).
 */
final class HumanNumber
{
    /** {n} — сквозной счёт, {k} — счёт за день, {p} — буквы ящика, {d}{m}{y}{Y} — дата. */
    private const FORMS = [
        '{p}-{n}' => 10, '{p}{n}' => 8, '{p}/{n}' => 7, '{n}-{p}' => 8, '{n}/{p}' => 8, '{n}{p}' => 5, '{p}.{n}' => 3, '{p}_{n}' => 2,
        '{p}-{n}/{y}' => 6, '{p}{n}/{y}' => 4, '{p}{y}-{n}' => 4, '{p}-{y}/{n}' => 4, '{n}/{y}-{p}' => 4, '{n}-{p}/{y}' => 3,
        '{p}-{m}/{n}' => 4, '{p}{m}-{n}' => 3, '{n}/{m}-{p}' => 3, '{p}-{d}.{m}/{k}' => 2, '{d}{m}/{k}-{p}' => 2,
        // Без букв такие номера у разных ящиков похожи («…/26», «12-…», «17.12/3») — их немного.
        '{n}/{y}' => 4, '{n}-{y}' => 3, '{y}/{n}' => 2, '{y}-{n}' => 2, '{n}/{Y}' => 2, '{Y}-{n}' => 1,
        '{m}/{n}' => 2, '{m}-{n}' => 2, '{n}/{m}' => 2, '{n}-{m}' => 1, '{d}.{m}/{k}' => 1,
    ];

    /** Буквы отдела и слова «заявка»; «имя» и «фирма» — инициалы сотрудника и сокращение названия фирмы. */
    private const LETTERS = ['имя' => 26, 'фирма' => 20, 'СН' => 5, 'ОС' => 5, 'ЗК' => 5, 'З' => 6, 'ЗП' => 4, 'МТО' => 4, 'ОМТС' => 3, 'ТМЦ' => 3,
        'ЗЧ' => 5, 'К' => 4, 'Р' => 3, 'СК' => 3, 'ТО' => 3, 'ЗН' => 3, 'ОЗ' => 3, 'АХО' => 2, 'Ц' => 2];

    /** Следующий номер ящика. $shift — если номер уже занят (два письма собирались одновременно). */
    public static function next(array $sender, int $shift = 0): string
    {
        $id = (int) ($sender['id'] ?? 0);
        $day = now('Europe/Moscow')->startOfDay()->utc();
        $c = DB::connection('reports')->table('email_batches')->where('sender_id', $id)
            ->selectRaw('COUNT(*) n, SUM(created_at >= ?) k', [$day->toDateTimeString()])->first();

        return self::format($sender, (int) $c->n + $shift, (int) $c->k + 1 + $shift, now('Europe/Moscow'));
    }

    public static function format(array $sender, int $count, int $today, Carbon $date): string
    {
        $m = new HumanManner((int) ($sender['id'] ?? 0));
        // У маленькой фирмы за год десятки заявок, у крупной — тысячи; меньше трёх знаков не берём (совпадут с чем угодно).
        $start = $m->pick('number_start', [[110, 480], [480, 990], [1010, 3900], [1010, 3900], [4100, 9400], [10200, 38000]]);
        $n = $m->between('number_first', $start[0], $start[1]) + $count;

        return strtr($m->number(self::FORMS), [
            '{n}' => (string) $n, '{k}' => (string) $today, '{p}' => self::letters($m, $sender),
            '{d}' => $date->format('d'), '{m}' => $date->format('m'), '{y}' => $date->format('y'), '{Y}' => $date->format('Y'),
        ]);
    }

    private static function letters(HumanManner $m, array $sender): string
    {
        $l = $m->numberLetters(self::LETTERS);
        if ($l === 'имя') {
            $p = preg_split('/\s+/u', trim((string) ($sender['sender_full_name'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $l = count($p) === 3 ? mb_substr($p[0], 0, 1) . mb_substr($p[1], 0, 1) : '';
        } elseif ($l === 'фирма') {
            $org = (string) preg_replace('/(?<!\p{L})(ООО|ОАО|ЗАО|АО|ПАО|ИП|филиал)(?!\p{L})/iu', ' ', (string) OrgText::name($sender['organization_name'] ?? ''));
            $w = preg_split('/[^\p{L}]+/u', $org, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $l = count($w) > 1 ? implode('', array_map(static fn ($x) => mb_substr($x, 0, 1), array_slice($w, 0, 3))) : mb_substr($w[0] ?? '', 0, 2);
        }
        $l = mb_strtoupper($l);

        return preg_match('/^[А-ЯЁ]{1,4}$/u', $l) ? $l : $m->pick('number_letters_spare', ['З', 'СН', 'ОС', 'ЗК', 'ЗЧ', 'МТО']);
    }
}
