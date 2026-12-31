<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\SoftnPackCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An app from the marketplace is found in the owner's list by the icon it was chosen by. */
final class InstalledAppIconTest extends TestCase
{
    #[DataProvider('modes')]
    public function testInstalledAppsKeepTheListingsIcon(string $mode, ?string $target, int $apps): void
    {
        $catalog = new SoftnPackCatalog();
        $slug = 'property-maintenance-softn';
        $icon = $catalog->getMeta($slug)['icon'] ?? null;
        self::assertIsString($icon);

        $installed = $catalog->buildInstallablePack($slug, $mode, $target)['apps'];

        self::assertCount($apps, $installed);
        foreach ($installed as $app) self::assertSame($icon, $app['settings']['icon'] ?? null);
    }

    /** @return array<string, array{string, ?string, int}> */
    public static function modes(): array
    {
        return [
            'the app and its reports' => ['bundle', null, 2],
            'the app alone' => ['softn_only', null, 1],
            'reports for an app already there' => ['link_forms', 'an-app', 1],
        ];
    }
}
