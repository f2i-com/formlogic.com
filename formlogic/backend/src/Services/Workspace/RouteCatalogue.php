<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** Design limits only. This resource is never a dispatch table or a grant. */
final class RouteCatalogue
{
    private static function baseline(): array
    {
        static $inventory;
        return $inventory ??= json_decode((string)file_get_contents(
            dirname(__DIR__, 3).'/resources/workspace/routes.v1.json'
        ), true, 32, JSON_THROW_ON_ERROR);
    }

    public static function entry(string $id): array
    {
        $row = self::baseline()['routes'][$id] ?? null;
        PolicyFailure::check(is_array($row) && $row['id'] === $id && $row['enabled'] === false
            && $row['verification'] === 'brief-only', 'unknown_contract', 422);
        RoutePolicy::validateDesign($row);
        return $row;
    }

    public static function types(): array
    {
        return self::baseline()['field_types'];
    }
}
