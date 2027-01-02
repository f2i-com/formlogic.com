<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Support\Environment;

/** Reviewed, server-owned manifest extension. A pack may narrow support, never add host authority. */
final class MiningContract
{
    public const VERSION = 1;

    public static function manifest(): array
    {
        static $manifest;
        return $manifest ??= json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/workspace/mining.v1.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public static function recipes(): array
    {
        return self::manifest()['recipes'] + AssetReference::recipes() + OperationalLookup::recipes()
            + TicketRequest::recipes() + FactoryLookup::recipes() + RequestCatalogue::recipes() + RouteCards::recipes() + HireHost::recipes() + ['C157'=>ShiftAssessment::completion()];
    }

    public static function recipe(string $recipe): array
    {
        $value = self::recipes()[$recipe] ?? null;
        PolicyFailure::check(is_array($value), 'unknown_contract', 422);
        return $value;
    }

    public static function accepts(array $extension): bool
    {
        // Pin all fields and operations, even if a future declaration still parses as v1.
        return self::canonical($extension) === self::canonical(self::manifest());
    }

    public static function canonical(array $input): string
    {
        $normalize = static function (array $v) use (&$normalize): array {
            if (!array_is_list($v)) ksort($v);
            foreach ($v as $k => $value) if (is_array($value)) $v[$k] = $normalize($value);
            return $v;
        };
        return json_encode($normalize($input), JSON_THROW_ON_ERROR);
    }

    public static function identity(array $manifest, ?string $appId=null): ?string
    {
        // An installed app has one family. FL-001 is the kit-hire depot, which also serves the older
        // equipment-hire recipes: see WorkspaceService::recipeFamily.
        foreach (HireHost::PACKS + array_diff_key(AssetReference::PACKS,['hire'=>1]) + AuthorityLookup::PACKS + RouteCards::PACKS + TicketRequest::PACKS as $family=>[$slug,$version,$schema]) {
            // For slug-only packages NativeAppService::runnerFiles stamps the installation ID.
            // A cloned ID or conflicting manifest cannot use the slug as a fallback.
            $declared=$manifest['id']??null;
            if (in_array($family,['pool','av','voice','imports'],true)) {
                $runner=$appId===null ? !array_key_exists('id',$manifest)
                    : $appId!=='' && $declared==='formlogic.app.'.$appId;
                if (!$runner) continue;
                $declared=$manifest['slug']??null;
            }
            if ($declared===$slug && ($manifest['version']??null)===$version
                && ($manifest['databases'][0]['schemaVersion']??null)===$schema
                && ($manifest['backend']['runtime']??null)==='php' && !array_key_exists('workspace',$manifest)) return $family;
        }
        $contract = self::manifest();
        $id = array_search($manifest['id'] ?? null, $contract['apps'], true);
        if ($id === false) return RequestCatalogue::identity($manifest,$appId);
        $code = self::code($id);
        if (($manifest['version'] ?? '') !== ReviewedApps::VERSION[$code]
            || ($manifest['databases'][0]['schemaVersion'] ?? null) !== ReviewedApps::SCHEMA[$code]
            || ($manifest['backend']['runtime'] ?? '') !== 'php') return null;
        if (array_key_exists('workspace', $manifest) &&
            (!is_array($manifest['workspace']) || !self::accepts($manifest['workspace']))) return null;
        return $id;
    }

    /** FL-nnn of a mining family. */
    public static function code(string $family): string
    {
        return strtoupper(substr(self::manifest()['apps'][$family],0,6));
    }

    public static function flags(): array
    {
        $epoch = Environment::nonEmpty('WORKSPACE_CONNECTION_EPOCH');
        $read = Environment::get('WORKSPACE_READ') === '1' && $epoch !== null && strlen($epoch) >= 16;
        $write = $read && Environment::get('WORKSPACE_WRITE') === '1';
        return ['read' => $read, 'write' => $write, 'events' => $write && Environment::get('WORKSPACE_EVENTS') === '1'];
    }

    public static function epoch(): string
    {
        return hash('sha256', (string)Environment::get('WORKSPACE_CONNECTION_EPOCH'));
    }
}
