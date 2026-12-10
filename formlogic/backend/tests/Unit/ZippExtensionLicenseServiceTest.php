<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\ZippExtensionLicenseService;
use PHPUnit\Framework\TestCase;

final class ZippExtensionLicenseServiceTest extends TestCase
{
    private string $tmpDir;
    private string $storePath;
    private string $pem;

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_sign_seed_keypair')) {
            $this->markTestSkipped('libsodium extension not available');
        }
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fl-zipp-lic-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0750, true);
        $this->storePath = $this->tmpDir . DIRECTORY_SEPARATOR . 'licenses.json';

        // Generate an ephemeral PKCS#8 Ed25519 private key matching Node crypto output.
        $seed = random_bytes(32);
        $der = hex2bin('302e020100300506032b657004220420') . $seed;
        $this->pem = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PRIVATE KEY-----\n";
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
    }

    public function testIssueVerifyRevokeReinstateLifecycle(): void
    {
        $svc = new ZippExtensionLicenseService($this->storePath, $this->pem, 'zipp-ext-entitlement-test-1');
        $status = $svc->keyStatus();
        $this->assertTrue($status['configured']);
        $this->assertSame('Website Live Pty Ltd', $status['licensor']);
        $this->assertSame(43, strlen($status['publicKeyBase64Url']));

        $now = 1800000000;
        $issued = $svc->issue([
            'customerId' => 'CUST-ACME',
            'licenseeName' => 'Acme Holdings Pty Ltd',
            'audience' => 'self-hosted',
            'usageClass' => 'commercial-self-hosted',
            'allowedRuntimes' => ['zipp-dotnet', 'zipp-flash', 'zipp-office', 'zipp-bi'],
            'allowedModules' => ['vb6', 'access', 'excel'],
            'allowedDomains' => ['app.acme.com', '*.staging.acme.com'],
            'validDays' => 30,
            'offlineGraceSeconds' => 86400,
            'notes' => 'Annual self-hosted production licence',
            'recordLicenseAcceptance' => true,
        ], 'admin-1', $now);

        $this->assertSame('active', $issued['status']);
        $this->assertSame('LicenseRef-ZIPP-Runtime-Proprietary', $issued['licenseIdentifier']);
        $this->assertSame('1.1', $issued['licenseVersion']);

        // Valid verification
        $ok = $svc->verify($issued['token'], [
            'runtimeId' => 'zipp-dotnet',
            'audience' => 'self-hosted',
            'hostname' => 'qa.staging.acme.com',
            'optionalModules' => ['vb6'],
            'nowUnixSeconds' => $now + 60,
        ]);
        $this->assertTrue($ok['valid'], $ok['reason']);
        $officeOk = $svc->verify($issued['token'], [
            'runtimeId' => 'zipp-office',
            'audience' => 'self-hosted',
            'hostname' => 'app.acme.com',
            'optionalModules' => ['access', 'excel'],
            'nowUnixSeconds' => $now + 60,
        ]);
        $this->assertTrue($officeOk['valid'], $officeOk['reason']);

        // Wrong domain / runtime / module rejected
        $this->assertFalse($svc->verify($issued['token'], ['hostname' => 'evil.example.org', 'nowUnixSeconds' => $now + 60])['valid']);
        $this->assertFalse($svc->verify($issued['token'], ['runtimeId' => 'zipp-android', 'nowUnixSeconds' => $now + 60])['valid']);
        $this->assertFalse($svc->verify($issued['token'], ['optionalModules' => ['zbc'], 'nowUnixSeconds' => $now + 60])['valid']);

        // Tampered payload rejected
        $tampered = $issued['token'];
        $tampered['payloadBase64Url'] = rtrim(strtr(base64_encode('{"tokenVersion":1}'), '+/', '-_'), '=');
        $this->assertFalse($svc->verify($tampered, ['nowUnixSeconds' => $now + 60])['valid']);

        // Expiry online fails; within offline grace passes offline
        $afterExp = $now + (30 * 86400) + 3600;
        $this->assertFalse($svc->verify($issued['token'], ['nowUnixSeconds' => $afterExp, 'offline' => false])['valid']);
        $graceOk = $svc->verify($issued['token'], ['nowUnixSeconds' => $afterExp, 'offline' => true]);
        $this->assertTrue($graceOk['valid']);
        $this->assertTrue($graceOk['inOfflineGrace']);

        // Revoke rejects, reinstate restores (§9.2)
        $revoked = $svc->revoke($issued['licenseId'], 'Temporary security review', 'admin-1', $now + 120);
        $this->assertSame('revoked', $revoked['status']);
        $revCheck = $svc->verify($issued['token'], ['nowUnixSeconds' => $now + 180]);
        $this->assertFalse($revCheck['valid']);
        $this->assertTrue($revCheck['revoked']);

        $reinstated = $svc->reinstate($issued['licenseId'], 'admin-1', $now + 240);
        $this->assertSame('active', $reinstated['status']);
        $this->assertTrue($svc->verify($issued['token'], ['nowUnixSeconds' => $now + 300])['valid']);

        // Overview captured all automatic acceptance records (dotnet + flash + office + bi)
        $overview = $svc->overview($now + 300);
        $this->assertSame(1, $overview['counts']['active']);
        $this->assertCount(4, $overview['acceptances']);
    }

    public function testRejectsUnsafeWildcardDomainsAndMissingAuthority(): void
    {
        $svc = new ZippExtensionLicenseService($this->storePath, $this->pem);
        try {
            $svc->issue([
                'customerId' => 'CUST-BAD',
                'allowedRuntimes' => ['zipp-dotnet'],
                'allowedDomains' => ['*.com'],
            ], 'admin-1');
            $this->fail('Expected bare TLD wildcard to throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('wildcard', strtolower($e->getMessage()));
        }

        try {
            $svc->recordAcceptance([
                'customerId' => 'CUST-ACME',
                'runtimeId' => 'zipp-dotnet',
                'authorityConfirmed' => false,
            ], 'admin-1');
            $this->fail('Expected authorityConfirmed=false to throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('authority', strtolower($e->getMessage()));
        }
    }
}
