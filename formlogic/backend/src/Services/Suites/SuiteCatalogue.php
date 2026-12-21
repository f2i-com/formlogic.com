<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

/** Build-time, reviewed metadata. Guests and imported packs cannot define a suite. */
final class SuiteCatalogue
{
    public const DIGEST = '09c5e12d4aa4e255d5c60187bd363dd2bf1e011f2e6024e0a18b093317dae9e8';

    public static function release(): array
    {
        static $cache;
        if ($cache === null) {
            $text = file_get_contents(dirname(__DIR__, 3).'/resources/suites/catalogue.v1.json');
            SuiteFailure::check(is_string($text) && hash_equals(self::DIGEST, hash('sha256', str_replace("\r\n", "\n", $text))),
                'unreviewed_suite_release', 503);
            $cache = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        }
        return $cache;
    }

    public static function route(string $id): array
    {
        return self::release()['routes'][$id] ?? throw new SuiteFailure('unknown_route');
    }

    public static function browse(?string $slug = null): array
    {
        $response = ['installEnabled'=>SuiteFlags::install()];
        if (!SuiteFlags::discover()) {
            if ($slug !== null) throw new SuiteFailure('suite_not_found', 404);
            return ['suites'=>[], 'installEnabled'=>false];
        }
        $data = self::release();
        if ($slug === null) return $response + ['suites'=>array_values($data['suites'])];
        $suite = $data['suites'][$slug] ?? throw new SuiteFailure('suite_not_found', 404);
        $suite['availableProposals'] = $slug==='hospitality' && self::pickupTrial() ? ['X002'] : [];
        $selection = self::select([$suite['id'], ...array_column($suite['options'], 'id')]);
        $routes = $selection['routes'];
        $apps = $selection['apps'];
        foreach ($suite['optional_proposals'] as $id) {
            $r = $routes[$id] = self::route($id);
            foreach ([$r['source'], $r['destination']] as $app) $apps[$app] = $data['apps'][$app];
        }
        return $response + ['suite'=>$suite, 'apps'=>array_values($apps), 'routes'=>array_values($routes)];
    }

    private static function pickupTrial(): bool
    {
        return class_exists(\FormLogic\Services\Workspace\PickupReview::class)
            && \FormLogic\Services\Workspace\PickupReview::available();
    }

    private static function presets(): array
    {
        static $presets;
        if (!$presets) {
            foreach (self::release()['suites'] as $slug=>$s) {
                $presets[$s['id']] = $s['core'] + ['kind'=>'core','slug'=>$slug,'name'=>$s['name']];
                foreach ($s['options'] as $item) $presets[$item['id']] = $item + ['slug'=>$slug];
            }
        }
        return $presets;
    }

    public static function ids(mixed $keys): array
    {
        SuiteFailure::check(is_array($keys) && array_is_list($keys) && count($keys) <= 500, 'invalid_selection');
        foreach ($keys as $key) SuiteFailure::check(is_string($key) && strlen($key) <= 100, 'invalid_selection');
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** No implicit core, transitive dependencies or unqualified proposals. */
    public static function select(array $keys, array $exclude = [], bool $existing = false): array
    {
        $keys = self::ids($keys);
        $exclude = self::ids($exclude);
        SuiteFailure::check($keys, 'empty_selection');
        $presets = self::presets();
        if (in_array('X002',$keys,true)) {
            SuiteFailure::check(($existing || self::pickupTrial()) && preg_grep('/^S08(?:-M[0-9]+)?$/D',$keys), 'extension_unqualified');
            $x = self::route('X002');
            $presets['X002'] = ['apps'=>[$x['source'],$x['destination']],'routes'=>['X002'],'kind'=>'review-only',
                'slug'=>'hospitality','name'=>$x['purpose']];
        }
        $data = self::release();
        $apps = $routes = $removed = [];
        foreach ($keys as $k) {
            $preset = $presets[$k] ?? throw new SuiteFailure('invalid_selection');
            foreach ($preset['apps'] as $id) {
                $apps[$id] ??= $data['apps'][$id];
                $apps[$id]['selected_by'][] = $k;
            }
            foreach ($preset['routes'] as $id) {
                if (!isset($routes[$id])) {
                    $routes[$id] = self::route($id);
                    $routes[$id]['requested_by'] = [];
                    $routes[$id]['grantedFields'] = [];
                }
                $routes[$id]['requested_by'][] = $k;
            }
        }
        foreach ($exclude as $id) {
            SuiteFailure::check(isset($apps[$id]), 'invalid_exclusion');
            unset($apps[$id]);
        }
        SuiteFailure::check($apps, 'empty_selection');
        foreach ($routes as $id=>$r) {
            if (!isset($apps[$r['source']], $apps[$r['destination']])) {
                $removed[] = $id;
                unset($routes[$id]);
            }
        }
        ksort($apps);
        ksort($routes);
        sort($removed);
        $first = $presets[$keys[0]];
        $suite = $data['suites'][$first['slug']];
        $home = $first['kind'] === 'core' && isset($apps[$suite['home']]) ? $suite['home'] :
            (array_values(array_intersect($first['apps'],array_keys($apps)))[0] ?? array_key_first($apps));
        $task = $first['kind'] === 'core' && $home === $suite['home'] ? $suite['public']['workflows'][0]
            : 'Open '.$apps[$home]['name'].' and check its setup';
        return ['selections'=>$keys,'exclude'=>$exclude,'apps'=>$apps,'routes'=>$routes,'removed'=>$removed,
            'slug'=>$first['slug'],'name'=>$first['name'],'home'=>$home,'firstTask'=>$task,
            'groups'=>self::groups(array_keys($apps),$routes)];
    }

    private static function groups(array $ids, array $routes): array
    {
        $remaining = array_fill_keys($ids, true);
        $edges = $groups = [];
        foreach ($routes as $r) {
            $edges[$r['source']][] = $r['destination'];
            $edges[$r['destination']][] = $r['source'];
        }
        while ($remaining) {
            $next = [array_key_first($remaining)];
            $component = [];
            while ($next) {
                $id = array_pop($next);
                if (!isset($remaining[$id])) continue;
                unset($remaining[$id]);
                $component[] = $id;
                foreach ($edges[$id] ?? [] as $peer) $next[] = $peer;
            }
            sort($component);
            $groups[] = $component;
        }
        return $groups;
    }
}
