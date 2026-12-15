<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\ZippExtensionInstallerService;
use FormLogic\Support\DeploymentLayout;
use PHPUnit\Framework\TestCase;

final class DeploymentLayoutTest extends TestCase
{
    private string $site;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/fl-layout-' . bin2hex(random_bytes(8));
        mkdir($this->site . '/api', 0700, true);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->site);
    }

    private function makeUi(string $dir): string
    {
        $root = $this->site . '/' . $dir;
        if (!is_dir($root)) {
            mkdir($root, 0700, true);
        }
        file_put_contents($root . '/index.html', 'UI');
        return realpath($root);
    }

    public function testPackagedPublicFolderAndExtensionTargetAgree(): void
    {
        $api = $this->site . '/api';
        $public = $this->makeUi('public');
        $layout = DeploymentLayout::detect($api);
        self::assertSame('split', $layout['mode']);
        self::assertSame($public, $layout['webRoot']);
        self::assertTrue($layout['split']);
        $previous = $_ENV['FORMLOGIC_WEB_ROOT'] ?? null;
        $_ENV['FORMLOGIC_WEB_ROOT'] = '';
        try {
            self::assertSame($public . DIRECTORY_SEPARATOR . 'extensions', (new ZippExtensionInstallerService($api))->extensionsDir());
        } finally {
            if ($previous === null) {
                unset($_ENV['FORMLOGIC_WEB_ROOT']);
            } else {
                $_ENV['FORMLOGIC_WEB_ROOT'] = $previous;
            }
        }
        foreach (['api', 'backend'] as $duplicate) {
            mkdir($public . '/' . $duplicate);
            self::assertFalse(DeploymentLayout::detect($api)['supported']);
            self::assertFalse(DeploymentLayout::detect($api, $public)['supported']);
            rmdir($public . '/' . $duplicate);
        }
    }

    public function testOverrideMustIdentifyARealStaticRootOutsideTheBackend(): void
    {
        $api = $this->site . '/api';
        $this->makeUi('public');
        $custom = $this->makeUi('alternate');
        $layout = DeploymentLayout::detect($api, $custom);
        self::assertSame('env-override', $layout['mode']);
        self::assertTrue($layout['split']);
        self::assertSame($custom, $layout['webRoot']);
        foreach ([$this->site . '/missing', $this->makeUi('api/public'), $this->makeUi('api')] as $invalid) {
            self::assertFalse(DeploymentLayout::detect($api, $invalid)['supported']);
        }
    }

    public function testFlatAndSourceLayoutsStillWork(): void
    {
        $flat = $this->makeUi('');
        $layout = DeploymentLayout::detect($this->site . '/api');
        self::assertSame('deployed', $layout['mode']);
        self::assertSame($flat, $layout['webRoot']);
        self::assertFalse($layout['split']);
        mkdir($this->site . '/backend');
        $dev = $this->makeUi('ui/dist');
        $layout = DeploymentLayout::detect($this->site . '/backend');
        self::assertSame('dev', $layout['mode']);
        self::assertSame($dev, $layout['webRoot']);
        self::assertFalse($layout['split']);
    }

    public function testPublicFilesExcludePrivateAndExecutablePaths(): void
    {
        foreach (['index.html', 'assets/a.wasm.br', 'bot/NOTICE', 'app-editors/builder/assets/chunk.js'] as $asset) {
            self::assertTrue(DeploymentLayout::isPublicFile($asset), $asset);
        }
        foreach (['api/.env', 'install.php', 'manifest.json', 'assets/a.php.js', 'assets/.hidden/app.js',
            '../index.html', 'assets/../a.js', 'extensions/pack.js', 'assets\\secret.js', '/assets/a.js'] as $private) {
            self::assertFalse(DeploymentLayout::isPublicFile($private), $private);
        }
    }
}
