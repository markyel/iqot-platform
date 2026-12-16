<?php

namespace App\Services\Monitoring\Web;

/**
 * Минимальный парсер robots.txt (порт Content Engine): группы User-agent / Allow /
 * Disallow / Crawl-delay / Request-rate, самое длинное совпадение побеждает. Для нас действует
 * группа IQOTBot, если она есть, иначе «*».
 */
final class RobotsTxt
{
    /** @var array<int, array{agents: array<int,string>, rules: array<int, array{allow: bool, path: string}>, delay: float}> */
    private array $groups = [];

    /** @var array<int, string> */
    private array $sitemaps = [];

    public static function parse(string $content): self
    {
        $robots = new self();
        $idx = null;
        $lastWasAgent = false;
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = strtolower($key);
            if ($key === 'user-agent') {
                if (!$lastWasAgent || $idx === null) {
                    $robots->groups[] = ['agents' => [], 'rules' => [], 'delay' => 0.0];
                    $idx = array_key_last($robots->groups);
                }
                $robots->groups[$idx]['agents'][] = strtolower($value);
                $lastWasAgent = true;
                continue;
            }
            $lastWasAgent = false;
            if ($key === 'sitemap') {
                $robots->sitemaps[] = $value;
                continue;
            }
            if ($idx !== null && $key === 'crawl-delay' && is_numeric($v = str_replace(',', '.', $value))) {
                $robots->groups[$idx]['delay'] = max($robots->groups[$idx]['delay'], (float) $v);
                continue;
            }
            // Request-rate: 1/10 — страниц/секунд; период бывает с единицей (1/5m).
            if ($idx !== null && $key === 'request-rate' && preg_match('~^(\d+)\s*/\s*(\d+)\s*([smh]?)~i', $value, $m) && (int) $m[1] > 0) {
                $sec = (int) $m[2] * ['' => 1, 's' => 1, 'm' => 60, 'h' => 3600][strtolower($m[3])];
                $robots->groups[$idx]['delay'] = max($robots->groups[$idx]['delay'], $sec / (int) $m[1]);
                continue;
            }
            if (($key === 'allow' || $key === 'disallow') && $idx !== null) {
                $robots->groups[$idx]['rules'][] = ['allow' => $key === 'allow', 'path' => $value];
            }
        }

        return $robots;
    }

    public function isAllowed(string $path, string $userAgent = 'iqotbot'): bool
    {
        $group = $this->groupFor(strtolower($userAgent));
        if ($group === null) {
            return true;
        }
        $best = null;
        $bestLen = -1;
        foreach ($group['rules'] as $rule) {
            if ($rule['path'] === '') {
                continue;
            }
            if ($this->matches($rule['path'], $path) && strlen($rule['path']) > $bestLen) {
                $best = $rule;
                $bestLen = strlen($rule['path']);
            }
        }

        return $best === null ? true : $best['allow'];
    }

    /** Пауза между страницами, которую просит сайт (Crawl-delay / Request-rate), мс; 0 — не задана. Не больше 10 мин. */
    public function delayMs(string $userAgent = 'iqotbot'): int
    {
        return (int) round(1000 * min(600, $this->groupFor(strtolower($userAgent))['delay'] ?? 0));
    }

    /** @return array<int, string> */
    public function sitemaps(): array
    {
        return $this->sitemaps;
    }

    private function groupFor(string $ua): ?array
    {
        // Групп одного робота бывает несколько (lzpro.ru — две «*»): их правила складываются (RFC 9309).
        $own = [];
        $star = [];
        foreach ($this->groups as $group) {
            foreach ($group['agents'] as $agent) {
                if ($agent !== '*' && $agent !== '' && str_contains($ua, $agent)) {
                    $own[] = $group;
                    break;
                }
                if ($agent === '*') {
                    $star[] = $group;
                    break;
                }
            }
        }
        $groups = $own ?: $star;

        return $groups === [] ? null : ['agents' => [], 'rules' => array_merge(...array_column($groups, 'rules')),
            'delay' => max(array_column($groups, 'delay'))];
    }

    private function matches(string $pattern, string $path): bool
    {
        $regex = '~^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($pattern, '~')) . '~';

        return (bool) preg_match($regex, $path);
    }
}
