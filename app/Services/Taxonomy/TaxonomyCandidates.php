<?php

namespace App\Services\Taxonomy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Кандидаты в таксономию (09.12.2026, решение владельца): позиция легла в тип не точно — сохраняем предложение
 * недостающего типа (и группы) или области вместе с самой позицией. Одинаковые по смыслу названия копятся в одном
 * кандидате (norm_key — слова без окончаний, по алфавиту). Сами типы не создаются — это решает еженедельный обзор
 * (taxonomy:review) и владелец.
 */
class TaxonomyCandidates
{
    /**
     * @param array{fit?:?string,suggest_type?:?string,suggest_group?:?string,suggest_domain?:?string,product_type_id?:?int,domain_id?:?int,type_confidence?:?float} $result
     * @param array{name?:?string,brand?:?string,article?:?string,category?:?string} $item
     */
    public static function record(array $result, array $item, string $source, ?string $refTable = null, ?int $refId = null, ?string $client = null): void
    {
        $fit = (string) ($result['fit'] ?? 'exact');
        $type = trim((string) ($result['suggest_type'] ?? ''));
        $domain = trim((string) ($result['suggest_domain'] ?? ''));
        if (($fit === 'exact' || $fit === '') && $domain === '') {
            return;
        }
        try {
            $suggestions = [];
            if ($fit !== 'exact' && $type !== '') {
                $suggestions[] = ['type', $type, trim((string) ($result['suggest_group'] ?? '')) ?: null];
            }
            if ($domain !== '') {
                $suggestions[] = ['domain', $domain, null];
            }
            foreach ($suggestions as [$kind, $name, $group]) {
                $key = self::normKey($name);
                if ($key === '') {
                    continue;
                }
                $now = now();
                DB::table('taxonomy_candidates')->insertOrIgnore(['kind' => $kind, 'norm_key' => $key, 'name' => mb_substr($name, 0, 255),
                    'group_name' => $group ? mb_substr($group, 0, 255) : null, 'first_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                $cand = DB::table('taxonomy_candidates')->where('kind', $kind)->where('norm_key', $key)->first(['id']);
                // Та же запись (категория, позиция) — один раз: категорию мониторинга переклассифицировали на каждую загрузку
                // позиций (14.12.2026: категория №20 — 39 строк и hits=39 при одной категории).
                if ($refTable !== null && $refId !== null && DB::table('taxonomy_candidate_items')->where('candidate_id', $cand->id)
                    ->where('ref_table', $refTable)->where('ref_id', $refId)->exists()) {
                    continue;
                }
                DB::table('taxonomy_candidates')->where('id', $cand->id)->update(['hits' => DB::raw('hits + 1'), 'last_seen_at' => $now, 'updated_at' => $now]);
                DB::table('taxonomy_candidate_items')->insert([
                    'candidate_id' => $cand->id, 'source' => $source, 'ref_table' => $refTable, 'ref_id' => $refId,
                    'client' => $client ? mb_substr($client, 0, 100) : null,
                    'item_name' => mb_substr(trim((string) ($item['name'] ?? '')), 0, 500),
                    'brand' => isset($item['brand']) ? mb_substr((string) $item['brand'], 0, 255) : null,
                    'article' => isset($item['article']) ? mb_substr((string) $item['article'], 0, 255) : null,
                    'client_category' => isset($item['category']) ? mb_substr((string) $item['category'], 0, 500) : null,
                    'fit' => $fit === 'exact' ? 'approximate' : $fit,
                    'assigned_type_id' => $result['product_type_id'] ?? null, 'assigned_domain_id' => $result['domain_id'] ?? null,
                    'confidence' => $result['type_confidence'] ?? null, 'created_at' => $now,
                ]);
            }
        } catch (\Throwable $e) {
            // Учёт кандидатов не должен ломать классификацию.
            Log::warning('TaxonomyCandidates: не записан', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** «Запчасти для сельхозтехники» и «Сельхозтехника: запчасти» → один ключ: слова ≥3 букв, без окончаний, по алфавиту. */
    public static function normKey(string $name): string
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)) ?: [] as $w) {
            if (mb_strlen($w) < 3 || in_array($w, ['для', 'или', 'под', 'без', 'and', 'the', 'прочие', 'прочее'], true)) {
                continue;
            }
            $words[mb_substr($w, 0, max(4, mb_strlen($w) - 2))] = true;
        }
        $k = array_keys($words);
        sort($k);

        return mb_substr(implode(' ', $k), 0, 191);
    }
}
