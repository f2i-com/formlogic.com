<?php

declare(strict_types=1);

namespace FormLogic\Services;

/** Shared discovery rules for both database and filesystem listings. */
final class CatalogueDiscovery
{
    private const QUARRY_TERMS = ['weighbridge', 'weigh ticket', 'weigh-ticket', 'docket'];

    public static function normalize(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
    }

    public static function matches(array $listing, array $filters): bool
    {
        foreach (['itemType', 'trustLevel'] as $key) {
            if (($filters[$key] ?? '') !== '' && ($listing[$key] ?? null) !== $filters[$key]) return false;
        }
        $industry = $listing['industry'] ?? [];
        if (($filters['industry'] ?? '') !== '' && ($industry['slug'] ?? null) !== $filters['industry']) return false;
        $category = $filters['category'] ?? '';
        // Old links to the original bundled collection still work. Facets count only the specific category.
        if ($category !== '' && $category !== ($listing['category'] ?? null)
            && !($category === 'Business apps' && ($listing['origin'] ?? null) === 'bundled'
                && ($listing['itemType'] ?? null) === 'softn_app')) return false;
        $tags = is_array($listing['tags'] ?? null) ? $listing['tags'] : [];
        if (($filters['tag'] ?? '') !== '' && !in_array($filters['tag'], $tags, true)) return false;
        $free = ($listing['billingModel'] ?? 'free') === 'free' || ($listing['priceCents'] ?? 0) <= 0;
        if (($filters['pricing'] ?? '') === ($free ? 'paid' : 'free')) return false;
        if (!empty($filters['compatibleWith']) && !in_array($listing['compatibleWith'] ?? null, ['any', $filters['compatibleWith'], null], true)) return false;
        $query = self::normalize((string) ($filters['search'] ?? ''));
        if ($query === '') return true;
        $text = self::normalize(implode(' ', [
            $listing['slug'], $listing['name'], $listing['category'] ?? '', $listing['description'] ?? '',
            $industry['name'] ?? '', $industry['slug'] ?? '',
            ...array_filter($tags, 'is_string'),
        ]));
        // Expand only complete aliases. Punctuation otherwise remains literal, including % and _.
        if (in_array($query, self::QUARRY_TERMS, true)) {
            foreach (self::QUARRY_TERMS as $term) if (str_contains($text, $term)) return true;
        }
        if (!preg_match('/^[\p{L}\p{N} ]+$/uD', $query)) return str_contains($text, $query);

        // A visitor can combine a trade with a task, in either order and across fields.
        // Word starts prevent "hair" matching wheelchair. Short terms like IT or HR need a whole word.
        $words = ' ' . preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) . ' ';
        foreach (array_unique(explode(' ', $query)) as $word) {
            $needle = ' ' . $word . (mb_strlen($word, 'UTF-8') < 3 ? ' ' : '');
            if (!str_contains($words, $needle)) return false;
        }
        return true;
    }

    public static function publishedAt(mixed $value): string
    {
        if (!is_string($value) || str_contains($value, "\0")) return '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d\TH:i:s\Z') === $value ? $date->format('Y-m-d H:i:s') : '';
    }

    /** @return array{order:string,items:array} */
    public static function page(array $items, string $sort, int $offset, int $limit): array
    {
        if (!in_array($sort, ['newest', 'top_rated', 'name', 'curated', 'popular'], true)) $sort = 'popular';
        $metric = match ($sort) {
            'popular' => 'downloadCount', 'top_rated' => 'ratingCount', 'newest' => 'createdAt', default => null,
        };
        if ($metric && !array_filter(array_column($items, $metric))) $sort = 'curated';
        foreach ($items as &$row) $row['_name'] = self::normalize($row['name']);
        unset($row);
        usort($items, static function ($a, $b) use ($sort): int {
            $order = match ($sort) {
                'newest' => strcmp($b['createdAt'], $a['createdAt']),
                'top_rated' => ($b['avgRating'] <=> $a['avgRating']) ?: ($b['ratingCount'] <=> $a['ratingCount']),
                'popular' => $b['downloadCount'] <=> $a['downloadCount'],
                default => 0,
            };
            return $order
                ?: ($sort === 'name' ? 0 : $b['featured'] <=> $a['featured'])
                ?: strcmp($a['_name'], $b['_name'])
                ?: strcmp($a['slug'], $b['slug']);
        });
        return ['order' => $sort, 'items' => array_slice($items, $offset, $limit)];
    }
}
