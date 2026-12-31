<?php

declare(strict_types=1);

namespace FormLogic\Services;

/** Reviewed templates only. Never infer publication or a connection from a category name. */
final class IndustryDirectory
{
    private const MINING = [
        'fl-111-mine-shift-handover' => [
            'Pass unresolved work to the next shift without losing where each action began.',
            ['Shift comparison', 'Equipment status notes', 'Open action history'],
            'Set up work areas and shifts.', 'Operators enter observations. Supervisors review unresolved actions.',
        ],
        'fl-112-quarry-weighbridge-dockets' => [
            'Issue a numbered dispatch docket and check daily outbound tonnes.',
            ['Numbered docket', 'Remaining order quantity', 'Daily tonnes by truck'],
            'Set up accounts, materials and trucks.', 'Weighbridge staff record loads. Restrict voids to authorised staff.',
        ],
        'fl-113-mining-component-rebuilds' => [
            'Follow a serialised component through removal, rebuild and refit.',
            ['Component history', 'Rebuild job', 'Exchange pool availability'],
            'Register machines and component serials.', 'Workshop users track jobs. Completion does not certify fitness for service.',
        ],
        'fl-114-drill-core-sample-register' => [
            'Locate a drill core tray and prepare sample intervals for dispatch.',
            ['Tray location', 'Lithology log', 'Laboratory dispatch list'],
            'Set up holes and rack locations.', 'Exploration staff log samples. Review requested intervals before dispatch.',
        ],
        'fl-115-ore-stockpile-reconciliation' => [
            'Compare stockpile movements with an independent closing survey.',
            ['Movement ledger', 'Calculated closing tonnes', 'Survey variance'],
            'Define stockpiles, opening quantities and units.', 'Production clerks post movements. Surveyors enter independent estimates.',
        ],
        'fl-116-haul-road-maintenance' => [
            'Group road issues by location and track work through inspection.',
            ['Issue register', 'Grader task', 'Inspection note'],
            'Set up road locations.', 'Operators raise issues. Supervisors review and maintenance planners assign tasks.',
        ],
        'fl-117-heavy-equipment-standby' => [
            'See when equipment stopped and check overlapping downtime.',
            ['Stoppage timeline', 'Shift downtime', 'Delay breakdown'],
            'Define equipment and shift boundaries.', 'Operators log stops. Supervisors review delays.',
        ],
    ];

    private static function definitions(): array
    {
        static $definitions = null;
        if ($definitions === null) {
            $definitions = self::resource('catalogue-industries');
            foreach (self::additions() as $id => $apps) {
                array_push($definitions[$id]['listings'], ...array_keys($apps));
            }
        }
        return $definitions;
    }

    /**
     * Apps added since the 281 that the suites were reviewed against: industry => slug => search phrases.
     * They have a file of their own because the suite release is built from the listings in the other one.
     */
    private static function additions(): array
    {
        static $additions = null;
        return $additions ??= self::resource('catalogue-additions');
    }

    private static function resource(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/resources/$name.json"), true, 32, JSON_THROW_ON_ERROR);
    }

    public static function listing(string $slug): array
    {
        // The same reviewed slugs drive the guides, the public gallery and its filters.
        // Adding a category or tag to a publisher's manifest cannot put it in a guide.
        static $index = null;
        if ($index === null) {
            $terms = array_merge(self::resource('catalogue-search'), ...array_values(self::additions()));
            $index = [];
            foreach (self::definitions() as $id => $group) {
                foreach ($group['listings'] as $app) {
                    $index[$app] = [
                        'industry' => ['slug' => $id, 'name' => $group['name']],
                        'category' => $group['category'],
                        'tags' => $terms[$app] ?? [],
                    ];
                }
            }
        }
        $result = $index[$slug] ?? [];
        if (isset(self::MINING[$slug])) {
            [$summary, $outputs, $setup, $roles] = self::MINING[$slug];
            $result['task'] = compact('summary', 'outputs', 'setup', 'roles');
        }
        return $result;
    }

    /** No database publisher can claim a reviewed slot. Closed, non-demo and missing listings stay out. */
    public static function browse(?string $slug, ?SoftnPackCatalog $catalogue = null): ?array
    {
        $inventory = ($catalogue ?? new SoftnPackCatalog())->loadMeta();
        $groups = [];
        $selected = null;
        foreach (self::definitions() as $key => $group) {
            $slugs = array_values(array_filter($group['listings'], static fn(string $id): bool =>
                isset($inventory[$id]) && ($inventory[$id]['demoEnabled'] ?? true) === true
                && ($inventory[$id]['status'] ?? 'published') === 'published'
                && ($inventory[$id]['visibility'] ?? 'public') === 'public'
                && ($inventory[$id]['sourceVisibility'] ?? 'open') === 'open'
            ));
            if (!$slugs) continue;
            $groups[] = ['slug' => $key, 'name' => $group['name'], 'headline' => $group['headline'], 'count' => count($slugs)];
            if ($slug === $key) {
                $selected = [
                    'slug' => $key, 'name' => $group['name'], 'headline' => $group['headline'],
                    'workflows' => $group['workflows'],
                    'apps' => array_map(static fn(string $id): array => SoftnPackCatalog::summary($inventory[$id]), $slugs),
                ];
            }
        }
        if ($slug !== null && $selected === null) return null;
        return ['groups' => $groups, 'selected' => $selected];
    }

    public static function seo(array $directory, ?string $base, bool $clean): array
    {
        $group = $directory['selected'];
        $path = '/industries' . ($group ? '/' . $group['slug'] : '');
        $title = ($group['name'] ?? 'Industry') . ' apps | FormLogic';
        $headline = $group['headline'] ?? 'Find business apps by industry';
        $description = $group ? implode('. ', $group['workflows']) . '.' : 'Explore industry workflows and try apps in a temporary sandbox.';
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $content = '<main><h1>' . $escape($headline) . '</h1><p>' . $escape($description) . '</p><ul>';
        foreach ($group['apps'] ?? $directory['groups'] as $item) {
            $content .= '<li><a href="' . ($group ? '/packs/' : '/industries/') . $escape($item['slug']) . '">' . $escape($item['name']) . '</a></li>';
        }
        $image = $group['apps'][0]['screenshot'] ?? '';
        // Only use site-hosted image paths, never a publisher-supplied remote URL.
        if (!is_string($image) || !preg_match('~^/(?:screenshots|api/packs/catalog)/~D', $image)) $image = '/og-image.png';
        return [
            'title' => $title, 'description' => $description, 'canonicalUrl' => ($base ?? '') . $path,
            'ogImage' => ($base ?? '') . $image, 'jsonLd' => null, 'pagePath' => $path, 'themeColor' => null,
            'indexable' => $clean && $base !== null && count($directory['groups']) > 0,
            'robots' => 'index, follow', 'snapshotHtml' => $content . '</ul></main>',
        ];
    }
}
