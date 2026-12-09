<?php

namespace App\Console\Commands;

use App\Services\Taxonomy\TaxonomyApply;
use Illuminate\Console\Command;

/**
 * Применить одобренное владельцем изменение таксономии (TaxonomyApply): перенос позиций и переоценка поставщиков.
 *
 *   create-type    --name="…" --group="Группа или id" [--keywords="a,b"] --candidate=ID… [--domain=ID]
 *   create-domain  --name="…" [--keywords="a,b"] --candidate=ID…
 *   merge-types    --from=ID --into=ID
 *   split-type     --type=ID --parts="Название A::слово,слово|Название B::слово"
 *   rename-type    --type=ID --name="…" [--keywords="…"]
 *   add-keywords   --type=ID --keywords="a,b"
 *   reject         --candidate=ID… [--reason="…"]
 * --dry-run — только подсчёт затронутого, без записи.
 */
class TaxonomyApplyCommand extends Command
{
    protected $signature = 'taxonomy:apply {action : create-type|create-domain|merge-types|split-type|rename-type|add-keywords|reject}
        {--name=} {--group=} {--keywords=} {--candidate=*} {--domain=} {--type=} {--from=} {--into=} {--parts=} {--reason=}
        {--dry-run : Показать, что затронет, без записи}';

    protected $description = 'Применить изменение таксономии с переносом позиций и переоценкой поставщиков';

    public function handle(): int
    {
        $svc = (new TaxonomyApply())->dryRun((bool) $this->option('dry-run'));
        $kw = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('keywords')))));
        $cands = array_map('intval', (array) $this->option('candidate'));
        $need = function (string ...$opts): bool {
            foreach ($opts as $o) {
                if (blank($this->option($o)) && !($o === 'candidate' && $this->option('candidate'))) {
                    $this->error("Нужен параметр --{$o}");

                    return false;
                }
            }

            return true;
        };

        $res = match ($this->argument('action')) {
            'create-type' => $need('name', 'group', 'candidate')
                ? $svc->createType((string) $this->option('name'), (string) $this->option('group'), $kw, $cands, $this->option('domain') ? (int) $this->option('domain') : null) : null,
            'create-domain' => $need('name', 'candidate') ? $svc->createDomain((string) $this->option('name'), $kw, $cands) : null,
            'merge-types' => $need('from', 'into') ? $svc->mergeTypes((int) $this->option('from'), (int) $this->option('into')) : null,
            'split-type' => $need('type', 'parts') ? $svc->splitType((int) $this->option('type'), $this->parts((string) $this->option('parts'))) : null,
            'rename-type' => $need('type', 'name') ? $svc->renameType((int) $this->option('type'), (string) $this->option('name'), $kw) : null,
            'add-keywords' => $need('type', 'keywords') ? $svc->addKeywords((int) $this->option('type'), $kw) : null,
            'reject' => $need('candidate') ? $svc->rejectCandidates($cands, $this->option('reason')) : null,
            default => null,
        };
        if ($res === null) {
            $this->error('Неизвестное действие или не хватает параметров. См. описание команды.');

            return self::FAILURE;
        }
        $this->line(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    /** «Название A::слово,слово|Название B::слово» → [['name'=>…, 'keywords'=>[…]], …] */
    private function parts(string $s): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode('|', $s))) as $p) {
            [$name, $kw] = array_pad(explode('::', $p, 2), 2, '');
            $out[] = ['name' => trim($name), 'keywords' => array_values(array_filter(array_map('trim', explode(',', $kw))))];
        }

        return $out;
    }
}
