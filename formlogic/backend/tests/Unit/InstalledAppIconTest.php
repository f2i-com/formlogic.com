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

        $reviewed = $catalog->openInstall($slug, $mode, $target, []);
        $installed = $catalog->withListingIcon($reviewed, $slug);

        self::assertCount($apps, $installed['apps']);
        foreach ($installed['apps'] as $i => $app) {
            self::assertSame($icon, $app['settings']['icon'] ?? null);
            // A suite takes the pack as it was reviewed, and refuses a setting it does not know.
            self::assertArrayNotHasKey('icon', $reviewed['apps'][$i]['settings']);
        }
    }

    public function testAnIconTheAppBringsIsKept(): void
    {
        $pack = ['apps' => [['settings' => ['icon' => 'Wrench']], ['settings' => []]]];
        $catalog = new SoftnPackCatalog();
        $icon = $catalog->getMeta('property-maintenance-softn')['icon'];

        $apps = $catalog->withListingIcon($pack, 'property-maintenance-softn')['apps'];

        self::assertSame(['Wrench', $icon], array_column(array_column($apps, 'settings'), 'icon'));
        self::assertSame($pack, $catalog->withListingIcon($pack, 'no-such-listing'));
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
