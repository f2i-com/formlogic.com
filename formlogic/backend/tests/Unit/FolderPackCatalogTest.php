<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Services\{FolderPackCatalog, HostedAppService, SandboxRunner};
use PHPUnit\Framework\TestCase;

final class FolderPackCatalogTest extends TestCase
{
    public function testDownloadedMapsStayObjectsAndListsStayArrays(): void
    {
        $entry = (new FolderPackCatalog(null, '/nonexistent'))->load()['entries']['clinic-appointment-intake'];
        $pack = json_decode(json_encode(\FormLogic\Services\PackService::forJson($entry['pack']), JSON_THROW_ON_ERROR));
        self::assertIsArray($pack->forms);
        self::assertIsArray($pack->apps);
        foreach ($pack->forms as $form) foreach ($form->fields as $field) {
            if (isset($field->properties)) self::assertIsObject($field->properties);
        }
        self::assertIsArray($pack->apps[0]->forms);
    }
    public function testAllPackFeaturesSurviveConversion(): void
    {
        $root = dirname(__DIR__, 2) . '/resources';
        $loaded = (new FolderPackCatalog($root . '/packs', '/nonexistent'))->load();
        self::assertSame([], $loaded['errors']);
        self::assertCount(29, $loaded['entries']);
        foreach ($loaded['entries'] as $id => $entry) {
            $original = json_decode(file_get_contents($root . '/marketplace-packs/' . $id . '.json'), true, 128, JSON_THROW_ON_ERROR)['pack'];
            $actual = $entry['pack'];
            unset($original['signing'], $actual['signing']);
            foreach ($actual['apps'] as $i => &$app) {
                self::assertArrayHasKey('hostedProject', $app, $id);
                self::assertSame(true, $app['settings']['hostedDashboard']);
                unset($app['hostedProject'], $app['settings']['hostedDashboard']);
                if (!isset($original['apps'][$i]['settings'])) unset($app['settings']);
            }
            unset($app);
            self::assertSame($original, $actual, "$id must preserve forms, links, roles, reports, scripts and flows");
        }
    }

    public function testBundledAokieScreensCarryVerifiablePublisherSignatures(): void
    {
        $entry = (new FolderPackCatalog(null, '/nonexistent'))->load()['entries']['aokie-receptionist'];
        $service = (new \ReflectionClass(\FormLogic\Services\PackService::class))->newInstanceWithoutConstructor();
        $checked = 0;
        foreach ($entry['pack']['forms'] as $form) {
            if (empty($form['customScreen'])) continue;
            $result = $service->verifyVendorSignedScreenComponent($entry['pack'], 'form:' . $form['packFormId'], $form['customScreen']);
            self::assertSame('verified', $result['trust']);
            $checked++;
        }
        self::assertSame(10, $checked);
    }

    public function testFolderChangesOverridesAndFailuresAreVisibleWithoutRebuild(): void
    {
        $dir = sys_get_temp_dir() . '/fl-pack-' . bin2hex(random_bytes(8));
        mkdir($dir); mkdir($dir . '/clinic-appointment-intake');
        $folder = $dir . '/clinic-appointment-intake';
        $file = $folder . '/pack.json';
        $catalog = new FolderPackCatalog(null, $dir);
        try {
            file_put_contents($file, json_encode(['id' => 'clinic-appointment-intake', 'formatVersion' => 1, 'disabled' => true]));
            $disabled = $catalog->load();
            self::assertArrayNotHasKey('clinic-appointment-intake', $disabled['entries']);
            $bundled = json_decode(file_get_contents(dirname(__DIR__, 2) . '/resources/packs/clinic-appointment-intake/pack.json'), true);
            $oldSlug = trim(preg_replace('/[\s-]+/', '-', preg_replace('/[^a-z0-9\s-]/', '', strtolower($bundled['name']))), '-');
            self::assertSame('clinic-appointment-intake', FolderPackCatalog::resolveSlug($disabled, $oldSlug));
            self::assertContains(FolderPackCatalog::resolveSlug($disabled, $oldSlug), $disabled['hidden']);
            file_put_contents($file, '{');
            $result = $catalog->load();
            self::assertArrayHasKey('clinic-appointment-intake', $result['entries'], 'Malformed override preserves bundled fallback');
            self::assertCount(1, $result['errors']);
            file_put_contents($file, json_encode(['id' => 'clinic-appointment-intake', 'formatVersion' => 1, 'name' => 'Unrelated broken pack']));
            $result = $catalog->load();
            self::assertNotContains('unrelated-broken-pack', $result['reserved'], 'An invalid override cannot hide another catalogue entry');
            unlink($file);
            self::assertArrayHasKey('clinic-appointment-intake', $catalog->load()['entries']);
        } finally { if (is_file($file)) unlink($file); rmdir($folder); rmdir($dir); }
    }

    public function testEveryServerActionCompilesAndRunsInZipp(): void
    {
        $runner = new SandboxRunner();
        self::assertTrue($runner->isAvailable(), 'Local ZIPP runtime is required for pack validation');
        $dir = sys_get_temp_dir() . '/fl-pack-actions-' . bin2hex(random_bytes(8));
        $hosting = new HostedAppService($runner, $dir);
        try {
            foreach ((new FolderPackCatalog(null, '/nonexistent'))->load()['entries'] as $entry) {
                foreach ($entry['pack']['apps'] as $app) {
                    $id = $entry['id'] . '-' . $app['packAppId'];
                    $id = substr(hash('sha256', $id), 0, 32);
                    $hosting->publish($id, $app['hostedProject'], 0);
                    $guide = $hosting->run($id, 'packGuide', [], 'review-user', false);
                    self::assertSame($app['name'], $guide['name']);
                    // The guide offers the forms in the app's menu; one there only for links to point at is not in it.
                    self::assertCount(count(array_filter($app['forms'], static fn(array $form): bool => ($form['isVisible'] ?? true) !== false)), $guide['forms']);
                    self::assertArrayNotHasKey('actions', $hosting->get($id), 'Private action source must not reach runtime clients');
                    $hosting->remove($id);
                }
            }
        } finally {
            foreach (glob($dir . '/*.sqlite') ?: [] as $file) unlink($file);
            if (is_dir($dir)) rmdir($dir);
        }
    }
}
