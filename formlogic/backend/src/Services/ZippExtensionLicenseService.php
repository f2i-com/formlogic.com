<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Support\Environment;

/**
 * Commercial entitlement token issuer, verifier, revocation registry, and
 * server-side licence acceptance ledger for proprietary ZIPP Runtime Extensions
 * (`LicenseRef-ZIPP-Runtime-Proprietary`, Version 1.1).
 *
 * Licensor: Website Live Pty Ltd (ABN 71 656 677 280, ACN 656 677 280).
 *
 * Security boundary:
 *  - Uses an independent Ed25519 key pair (`zipp-ext-entitlement-2026-1`), completely
 *    separate from CI release-signing keys (`zipp-ext-release-2026-1`).
 *  - Private key is loaded strictly from environment (`ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY`
 *    or `ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY_FILE`) and NEVER stored on disk, returned
 *    in API responses, or logged.
 *  - Tokens match `f2i-com/zipp-extensions/schemas/entitlement-token.schema.json`
 *    so they verify identically under libsodium (PHP) and Web Crypto Ed25519 (JS).
 */
class ZippExtensionLicenseService
{
    public const LICENSE_IDENTIFIER = 'LicenseRef-ZIPP-Runtime-Proprietary';
    public const LICENSE_VERSION = '1.1';
    public const LICENSE_SHA256 = 'ea2f3a011efb858b90249ef89ada6b54c50c9ab99549ce786df8b4e9af98beec';
    /** Earlier v1.0 licence digest carried by immutable 0.0.x packs (dotnet-v0.0.2, flash-v0.0.3, android-v0.0.2). */
    public const LICENSE_V1_0_SHA256 = '48c84031bcb07bd0036dbc414f8446841a30ebad7028036e807969899ced43f6';
    public const LICENSE_URL = 'https://github.com/f2i-com/zipp-extensions/blob/main/LICENSE-RUNTIMES.txt';
    public const LICENSOR_NAME = 'Website Live Pty Ltd';
    public const LICENSOR_ABN = '71 656 677 280';
    public const LICENSOR_ACN = '656 677 280';
    public const DEFAULT_KEY_ID = 'zipp-ext-entitlement-2026-1';
    public const DEFAULT_PUBLIC_KEY_B64URL = 'JR9MkvH1JY6p7tmOPl-HJVMggPTs7PUuYVvB_2sWOK4';
    public const DEFAULT_ISSUER = 'https://formlogic.com';
    public const MAX_OFFLINE_GRACE_SECONDS = 2592000; // 30 days
    public const MAX_RECORDS = 10000;

    /** @var list<string> */
    public const RUNTIMES = ['zipp-dotnet', 'zipp-flash', 'zipp-android', 'zipp-ios', 'zipp-bi', 'zipp-office'];
    /** @var list<string> */
    public const MODULES = ['vb6', 'zbc', 'access', 'excel'];
    /** @var list<string> */
    public const AUDIENCES = ['formlogic', 'self-hosted', 'softn', 'oaiy', 'oem'];
    /** @var list<string> */
    public const USAGE_CLASSES = [
        'formlogic-hosted',
        'commercial-self-hosted',
        'commercial-dev',
        'enterprise',
        'oem',
    ];

    /** DER header for PKCS#8 Ed25519 PrivateKeyInfo wrapping a 32-byte raw seed. */
    private const PKCS8_ED25519_PREFIX_HEX = '302e020100300506032b657004220420';

    private string $storePath;
    private ?string $privateKeyPemOverride;
    private ?string $keyIdOverride;
    private ?string $issuerOverride;

    public function __construct(
        ?string $storePath = null,
        ?string $privateKeyPemOverride = null,
        ?string $keyIdOverride = null,
        ?string $issuerOverride = null,
    ) {
        $this->storePath = $storePath ?? dirname(__DIR__, 2) . '/storage/zipp-extension-licenses.json';
        $this->privateKeyPemOverride = $privateKeyPemOverride;
        $this->keyIdOverride = $keyIdOverride;
        $this->issuerOverride = $issuerOverride;
    }

    public function keyId(): string
    {
        if ($this->keyIdOverride !== null && trim($this->keyIdOverride) !== '') {
            return trim($this->keyIdOverride);
        }
        $env = $this->readEnv('ZIPP_EXT_ENTITLEMENT_KEY_ID');
        return $env !== '' ? $env : self::DEFAULT_KEY_ID;
    }

    public function issuer(): string
    {
        if ($this->issuerOverride !== null && trim($this->issuerOverride) !== '') {
            return trim($this->issuerOverride);
        }
        $env = $this->readEnv('ZIPP_EXT_ENTITLEMENT_ISSUER');
        return $env !== '' ? $env : self::DEFAULT_ISSUER;
    }

    /** Public status summary (never exposes private key material). */
    public function keyStatus(): array
    {
        $sodium = function_exists('sodium_crypto_sign_detached');
        $configured = false;
        $source = 'unconfigured';
        $publicKey = $this->readEnv('ZIPP_EXT_ENTITLEMENT_PUBLIC_KEY');
        if ($publicKey === '') {
            $publicKey = self::DEFAULT_PUBLIC_KEY_B64URL;
        }
        $error = null;

        if ($sodium) {
            $raw = $this->loadPrivateKeyPem($source);
            if ($raw !== null) {
                try {
                    $seed = self::extractEd25519SeedFromPkcs8Pem($raw);
                    $kp = sodium_crypto_sign_seed_keypair($seed);
                    $publicKey = self::b64urlEncode(sodium_crypto_sign_publickey($kp));
                    sodium_memzero($seed);
                    sodium_memzero($kp);
                    $configured = true;
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                } finally {
                    if (function_exists('sodium_memzero')) {
                        try {
                            sodium_memzero($raw);
                        } catch (\Throwable) {
                            // ignore
                        }
                    }
                }
            }
        } else {
            $error = 'PHP libsodium extension is required for Ed25519 signing.';
        }

        return [
            'configured' => $configured,
            'source' => $source,
            'algorithm' => 'Ed25519',
            'keyId' => $this->keyId(),
            'issuer' => $this->issuer(),
            'publicKeyBase64Url' => $publicKey,
            'sodiumAvailable' => $sodium,
            'error' => $error,
            'licenseIdentifier' => self::LICENSE_IDENTIFIER,
            'licenseVersion' => self::LICENSE_VERSION,
            'licenseSha256' => self::LICENSE_SHA256,
            'licenseUrl' => self::LICENSE_URL,
            'licensor' => self::LICENSOR_NAME,
            'abn' => self::LICENSOR_ABN,
            'acn' => self::LICENSOR_ACN,
        ];
    }

    /** Full admin dashboard payload: key status, counts, licences, acceptances, and option lists. */
    public function overview(?int $nowUnix = null): array
    {
        $now = $nowUnix ?? time();
        $state = $this->readState();
        $licenses = [];
        $counts = ['total' => 0, 'active' => 0, 'revoked' => 0, 'expired' => 0];

        foreach ($state['licenses'] as $rec) {
            $status = $this->computeStatus($rec, $now);
            $rec['status'] = $status;
            $licenses[] = $rec;
            $counts['total']++;
            $counts[$status]++;
        }

        usort($licenses, static fn (array $a, array $b): int => strcmp((string) ($b['issuedAt'] ?? ''), (string) ($a['issuedAt'] ?? '')));

        $acceptances = $state['acceptances'];
        usort($acceptances, static fn (array $a, array $b): int => strcmp((string) ($b['acceptedAt'] ?? ''), (string) ($a['acceptedAt'] ?? '')));

        return [
            'key' => $this->keyStatus(),
            'counts' => $counts,
            'licenses' => $licenses,
            'acceptances' => array_slice($acceptances, 0, 200),
            'options' => [
                'runtimes' => self::RUNTIMES,
                'modules' => self::MODULES,
                'audiences' => self::AUDIENCES,
                'usageClasses' => self::USAGE_CLASSES,
                'maxOfflineGraceSeconds' => self::MAX_OFFLINE_GRACE_SECONDS,
            ],
        ];
    }

    /**
     * Issue and Ed25519-sign a new commercial entitlement token conforming to
     * `entitlement-token.schema.json`, persisting it in the locked server ledger.
     */
    public function issue(array $input, string $issuedBy, ?int $nowUnix = null): array
    {
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new \RuntimeException('PHP libsodium extension is required to sign Ed25519 entitlement tokens.');
        }

        $source = 'unconfigured';
        $pem = $this->loadPrivateKeyPem($source);
        if ($pem === null) {
            throw new \RuntimeException(
                'Commercial entitlement signing key is not configured. Set ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY_FILE or ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY in the backend environment.'
            );
        }

        $customerId = self::requireCleanString($input['customerId'] ?? null, 'customerId', 1, 120);
        $licenseeName = self::optionalCleanString($input['licenseeName'] ?? null, 'licenseeName', 160);
        $audience = (string) ($input['audience'] ?? 'formlogic');
        if (!in_array($audience, self::AUDIENCES, true)) {
            throw new \InvalidArgumentException('audience must be one of: ' . implode(', ', self::AUDIENCES));
        }
        $usageClass = (string) ($input['usageClass'] ?? 'formlogic-hosted');
        if (!in_array($usageClass, self::USAGE_CLASSES, true)) {
            throw new \InvalidArgumentException('usageClass must be one of: ' . implode(', ', self::USAGE_CLASSES));
        }

        $rawRuntimes = $input['allowedRuntimes'] ?? null;
        if (!is_array($rawRuntimes) || count($rawRuntimes) === 0) {
            throw new \InvalidArgumentException('Select at least one runtime extension.');
        }
        $allowedRuntimes = [];
        foreach ($rawRuntimes as $rt) {
            if (!is_string($rt) || !in_array($rt, self::RUNTIMES, true)) {
                throw new \InvalidArgumentException('Unsupported runtime in allowedRuntimes.');
            }
            if (!in_array($rt, $allowedRuntimes, true)) {
                $allowedRuntimes[] = $rt;
            }
        }

        $allowedModules = [];
        if (isset($input['allowedModules'])) {
            if (!is_array($input['allowedModules'])) {
                throw new \InvalidArgumentException('allowedModules must be an array.');
            }
            foreach ($input['allowedModules'] as $mod) {
                if (!is_string($mod) || !in_array($mod, self::MODULES, true)) {
                    throw new \InvalidArgumentException('Unsupported optional module in allowedModules.');
                }
                if (!in_array($mod, $allowedModules, true)) {
                    $allowedModules[] = $mod;
                }
            }
        }

        $allowedDomains = self::parseAndValidateDomains($input['allowedDomains'] ?? []);

        $validDays = $input['validDays'] ?? 365;
        if (is_numeric($validDays) && (string) (int) $validDays === trim((string) $validDays)) {
            $validDays = (int) $validDays;
        }
        if (!is_int($validDays) || $validDays < 1 || $validDays > 3650) {
            throw new \InvalidArgumentException('validDays must be an integer between 1 and 3650.');
        }

        $offlineGrace = $input['offlineGraceSeconds'] ?? 86400;
        if (is_numeric($offlineGrace) && (string) (int) $offlineGrace === trim((string) $offlineGrace)) {
            $offlineGrace = (int) $offlineGrace;
        }
        if (!is_int($offlineGrace) || $offlineGrace < 0 || $offlineGrace > self::MAX_OFFLINE_GRACE_SECONDS) {
            throw new \InvalidArgumentException('offlineGraceSeconds must be between 0 and ' . self::MAX_OFFLINE_GRACE_SECONDS . ' (30 days).');
        }

        $notes = self::optionalCleanString($input['notes'] ?? null, 'notes', 500);
        $now = $nowUnix ?? time();
        $exp = $now + ($validDays * 86400);
        $year = gmdate('Y', $now);
        $licenseId = sprintf('LIC-%s-%s', $year, strtoupper(bin2hex(random_bytes(4))));
        $keyId = $this->keyId();

        $claims = [
            'tokenVersion' => 1,
            'iss' => $this->issuer(),
            'aud' => $audience,
            'licenseId' => $licenseId,
            'customerId' => $customerId,
            'licenseIdentifier' => self::LICENSE_IDENTIFIER,
            'usageClass' => $usageClass,
            'allowedRuntimes' => $allowedRuntimes,
            'nbf' => $now,
            'iat' => $now,
            'exp' => $exp,
        ];
        if ($licenseeName !== null) {
            $claims['licenseeName'] = $licenseeName;
        }
        if ($allowedModules !== []) {
            $claims['allowedModules'] = $allowedModules;
        }
        if ($allowedDomains !== []) {
            $claims['allowedDomains'] = $allowedDomains;
        }
        if ($offlineGrace > 0) {
            $claims['offlineGraceSeconds'] = $offlineGrace;
        }

        $payloadJson = json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $seed = self::extractEd25519SeedFromPkcs8Pem($pem);
        $kp = sodium_crypto_sign_seed_keypair($seed);
        try {
            $sk = sodium_crypto_sign_secretkey($kp);
            $sig = sodium_crypto_sign_detached($payloadJson, $sk);
            sodium_memzero($sk);
        } finally {
            sodium_memzero($seed);
            sodium_memzero($kp);
            try {
                sodium_memzero($pem);
            } catch (\Throwable) {
                // ignore
            }
        }

        $envelope = [
            'tokenVersion' => 1,
            'algorithm' => 'Ed25519',
            'keyId' => $keyId,
            'payloadBase64Url' => self::b64urlEncode($payloadJson),
            'signature' => self::b64urlEncode($sig),
        ];

        $issuedAtIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $expiresAtIso = gmdate('Y-m-d\TH:i:s\Z', $exp);
        $record = [
            'licenseId' => $licenseId,
            'customerId' => $customerId,
            'licenseeName' => $licenseeName,
            'audience' => $audience,
            'usageClass' => $usageClass,
            'allowedRuntimes' => $allowedRuntimes,
            'allowedModules' => $allowedModules,
            'allowedDomains' => $allowedDomains,
            'offlineGraceSeconds' => $offlineGrace,
            'licenseIdentifier' => self::LICENSE_IDENTIFIER,
            'licenseVersion' => self::LICENSE_VERSION,
            'licenseSha256' => self::LICENSE_SHA256,
            'keyId' => $keyId,
            'issuedAt' => $issuedAtIso,
            'expiresAt' => $expiresAtIso,
            'iat' => $now,
            'exp' => $exp,
            'issuedBy' => $issuedBy,
            'notes' => $notes,
            'revokedAt' => null,
            'revokedBy' => null,
            'revocationReason' => null,
            'reinstatedAt' => null,
            'reinstatedBy' => null,
            'token' => $envelope,
        ];

        $recordAcceptance = ($input['recordLicenseAcceptance'] ?? false) === true;

        $this->mutateState(function (array $state) use ($record, $recordAcceptance, $issuedBy, $issuedAtIso, $allowedRuntimes, $customerId, $licenseId, $audience, $usageClass): array {
            if (count($state['licenses']) >= self::MAX_RECORDS) {
                throw new \RuntimeException('Runtime licence ledger capacity reached.');
            }
            $state['licenses'][$licenseId] = $record;
            if ($recordAcceptance) {
                foreach ($allowedRuntimes as $rt) {
                    $state['acceptances'][] = [
                        'id' => 'ACC-' . strtoupper(bin2hex(random_bytes(5))),
                        'schemaVersion' => 1,
                        'licenseId' => $licenseId,
                        'customerId' => $customerId,
                        'runtimeId' => $rt,
                        'runtimeVersion' => null,
                        'hostKind' => $audience,
                        'usageMode' => $usageClass === 'commercial-dev' ? 'commercial-dev' : 'commercial-production',
                        'license' => self::LICENSE_IDENTIFIER,
                        'licenseVersion' => self::LICENSE_VERSION,
                        'licenseSha256' => self::LICENSE_SHA256,
                        'acceptedAt' => $issuedAtIso,
                        'acceptedBy' => $issuedBy,
                        'authorityConfirmed' => true,
                    ];
                }
            }
            return $state;
        });

        $record['status'] = $this->computeStatus($record, $now);
        return $record;
    }

    /**
     * Sign a short-lived rolling host entitlement token using the mounted
     * server signing key (without creating a customer ledger entry).
     * Returns null when the private key is not mounted on this server.
     *
     * @param list<string> $allowedRuntimes
     * @param list<string> $allowedModules
     */
    public function signEphemeralHostToken(
        array $allowedRuntimes,
        array $allowedModules = self::MODULES,
        int $validSeconds = 86400,
        ?int $nowUnix = null,
    ): ?array {
        if (!function_exists('sodium_crypto_sign_detached') || $allowedRuntimes === []) {
            return null;
        }
        $source = 'unconfigured';
        $pem = $this->loadPrivateKeyPem($source);
        if ($pem === null) {
            return null;
        }
        $now = $nowUnix ?? time();
        $exp = $now + max(300, min(7 * 86400, $validSeconds));
        $runtimes = array_values(array_intersect(self::RUNTIMES, $allowedRuntimes));
        if ($runtimes === []) {
            return null;
        }
        $modules = array_values(array_intersect(self::MODULES, $allowedModules));
        $keyId = $this->keyId();
        $claims = [
            'tokenVersion' => 1,
            'licenseId' => 'HOST-AUTO-' . strtoupper(substr(hash('sha256', $keyId . '|' . implode(',', $runtimes)), 0, 8)),
            'customerId' => 'formlogic-host',
            'iss' => $this->issuer(),
            'aud' => 'formlogic',
            'usageClass' => 'formlogic-hosted',
            'licenseIdentifier' => self::LICENSE_IDENTIFIER,
            'licenseVersion' => self::LICENSE_VERSION,
            'licenseSha256' => self::LICENSE_SHA256,
            'allowedRuntimes' => $runtimes,
            'allowedModules' => $modules,
            'iat' => $now,
            'nbf' => $now - 60,
            'exp' => $exp,
            'offlineGraceSeconds' => 3600,
        ];
        $payloadJson = json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $seed = self::extractEd25519SeedFromPkcs8Pem($pem);
        $kp = sodium_crypto_sign_seed_keypair($seed);
        try {
            $sk = sodium_crypto_sign_secretkey($kp);
            $sig = sodium_crypto_sign_detached($payloadJson, $sk);
            sodium_memzero($sk);
        } finally {
            sodium_memzero($seed);
            sodium_memzero($kp);
            try {
                sodium_memzero($pem);
            } catch (\Throwable) {
                // ignore
            }
        }
        return [
            'tokenVersion' => 1,
            'algorithm' => 'Ed25519',
            'keyId' => $keyId,
            'payloadBase64Url' => self::b64urlEncode($payloadJson),
            'signature' => self::b64urlEncode($sig),
        ];
    }

    /** Proportionately suspend or revoke a commercial entitlement (Licence §9.1 / §9.2). */
    public function revoke(string $licenseId, string $reason, string $actor, ?int $nowUnix = null): array
    {
        $cleanId = self::requireCleanString($licenseId, 'licenseId', 4, 64);
        $cleanReason = self::requireCleanString($reason, 'reason', 3, 400);
        $now = $nowUnix ?? time();
        $updated = null;

        $this->mutateState(function (array $state) use ($cleanId, $cleanReason, $actor, $now, &$updated): array {
            if (!isset($state['licenses'][$cleanId])) {
                throw new \OutOfBoundsException("Licence {$cleanId} not found.");
            }
            $rec = $state['licenses'][$cleanId];
            $rec['revokedAt'] = gmdate('Y-m-d\TH:i:s\Z', $now);
            $rec['revokedBy'] = $actor;
            $rec['revocationReason'] = $cleanReason;
            $state['licenses'][$cleanId] = $rec;
            $updated = $rec;
            return $state;
        });

        $updated['status'] = 'revoked';
        return $updated;
    }

    /** Lift a prior suspension and reinstate a commercial entitlement (Licence §9.2). */
    public function reinstate(string $licenseId, string $actor, ?int $nowUnix = null): array
    {
        $cleanId = self::requireCleanString($licenseId, 'licenseId', 4, 64);
        $now = $nowUnix ?? time();
        $updated = null;

        $this->mutateState(function (array $state) use ($cleanId, $actor, $now, &$updated): array {
            if (!isset($state['licenses'][$cleanId])) {
                throw new \OutOfBoundsException("Licence {$cleanId} not found.");
            }
            $rec = $state['licenses'][$cleanId];
            $rec['revokedAt'] = null;
            $rec['revokedBy'] = null;
            $rec['revocationReason'] = null;
            $rec['reinstatedAt'] = gmdate('Y-m-d\TH:i:s\Z', $now);
            $rec['reinstatedBy'] = $actor;
            $state['licenses'][$cleanId] = $rec;
            $updated = $rec;
            return $state;
        });

        $updated['status'] = $this->computeStatus($updated, $now);
        return $updated;
    }

    /** Record a server-side commercial licence acceptance entry (Licence §16). */
    public function recordAcceptance(array $input, string $actor, ?int $nowUnix = null): array
    {
        $runtimeId = (string) ($input['runtimeId'] ?? '');
        if (!in_array($runtimeId, self::RUNTIMES, true)) {
            throw new \InvalidArgumentException('runtimeId must be one of: ' . implode(', ', self::RUNTIMES));
        }
        $customerId = self::requireCleanString($input['customerId'] ?? null, 'customerId', 1, 120);
        $licenseId = self::optionalCleanString($input['licenseId'] ?? null, 'licenseId', 64);
        $runtimeVersion = self::optionalCleanString($input['runtimeVersion'] ?? null, 'runtimeVersion', 40);
        $licenseVersion = self::optionalCleanString($input['licenseVersion'] ?? null, 'licenseVersion', 32) ?? self::LICENSE_VERSION;
        $licenseSha256 = self::optionalCleanString($input['licenseSha256'] ?? null, 'licenseSha256', 64) ?? self::LICENSE_SHA256;
        if (preg_match('/^[0-9a-f]{64}$/', strtolower($licenseSha256)) !== 1) {
            throw new \InvalidArgumentException('licenseSha256 must be a 64-character lowercase hex SHA-256 digest.');
        }
        $hostKind = (string) ($input['hostKind'] ?? 'formlogic');
        if (!in_array($hostKind, self::AUDIENCES, true)) {
            throw new \InvalidArgumentException('hostKind must be one of: ' . implode(', ', self::AUDIENCES));
        }
        $authorityConfirmed = ($input['authorityConfirmed'] ?? false) === true;
        if (!$authorityConfirmed) {
            throw new \InvalidArgumentException('Authority to bind the organisation must be confirmed (Licence §16).');
        }

        $now = $nowUnix ?? time();
        $entry = [
            'id' => 'ACC-' . strtoupper(bin2hex(random_bytes(5))),
            'schemaVersion' => 1,
            'licenseId' => $licenseId,
            'customerId' => $customerId,
            'runtimeId' => $runtimeId,
            'runtimeVersion' => $runtimeVersion,
            'hostKind' => $hostKind,
            'usageMode' => self::optionalCleanString($input['usageMode'] ?? null, 'usageMode', 40) ?? 'commercial-production',
            'license' => self::LICENSE_IDENTIFIER,
            'licenseVersion' => $licenseVersion,
            'licenseSha256' => strtolower($licenseSha256),
            'acceptedAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'acceptedBy' => $actor,
            'authorityConfirmed' => true,
        ];

        $this->mutateState(function (array $state) use ($entry): array {
            $state['acceptances'][] = $entry;
            if (count($state['acceptances']) > self::MAX_RECORDS) {
                $state['acceptances'] = array_slice($state['acceptances'], -self::MAX_RECORDS);
            }
            return $state;
        });

        return $entry;
    }

    /**
     * Verify a signed Ed25519 entitlement token envelope against the active
     * public key, claims rules, optional runtime/module/hostname/audience checks,
     * and the server's revocation list.
     */
    public function verify(string|array $token, array $options = []): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            return ['valid' => false, 'reason' => 'PHP libsodium extension is unavailable.'];
        }
        $envelope = $token;
        if (is_string($token)) {
            $decoded = json_decode($token, true);
            if (!is_array($decoded)) {
                return ['valid' => false, 'reason' => 'Entitlement token is not valid JSON.'];
            }
            $envelope = $decoded;
        }
        if (($envelope['tokenVersion'] ?? null) !== 1 || ($envelope['algorithm'] ?? null) !== 'Ed25519') {
            return ['valid' => false, 'reason' => 'Unsupported entitlement token version or algorithm.'];
        }
        $keyId = trim((string) ($envelope['keyId'] ?? ''));
        $status = $this->keyStatus();
        if ($keyId === '' || $keyId !== $status['keyId']) {
            return ['valid' => false, 'reason' => "Unknown or mismatched entitlement keyId \"{$keyId}\"."];
        }

        $payloadBytes = self::b64urlDecode((string) ($envelope['payloadBase64Url'] ?? ''));
        $sigBytes = self::b64urlDecode((string) ($envelope['signature'] ?? ''));
        $pubBytes = self::b64urlDecode((string) ($status['publicKeyBase64Url'] ?? ''));
        if ($payloadBytes === null || $sigBytes === null || $pubBytes === null || strlen($sigBytes) !== 64 || strlen($pubBytes) !== 32) {
            return ['valid' => false, 'reason' => 'Malformed base64url encoding or key/signature length.'];
        }
        if (!sodium_crypto_sign_verify_detached($sigBytes, $payloadBytes, $pubBytes)) {
            return ['valid' => false, 'reason' => 'Ed25519 signature verification failed.'];
        }

        $claims = json_decode($payloadBytes, true);
        if (!is_array($claims) || ($claims['tokenVersion'] ?? null) !== 1) {
            return ['valid' => false, 'reason' => 'Invalid entitlement claims payload.'];
        }
        if (($claims['licenseIdentifier'] ?? null) !== self::LICENSE_IDENTIFIER) {
            return ['valid' => false, 'reason' => 'Unexpected licenseIdentifier claim.'];
        }
        $licenseId = (string) ($claims['licenseId'] ?? '');
        if ($licenseId === '' || trim((string) ($claims['customerId'] ?? '')) === '') {
            return ['valid' => false, 'reason' => 'Missing licenseId or customerId claim.'];
        }

        // Check server-side revocation list.
        $state = $this->readState();
        $stored = $state['licenses'][$licenseId] ?? null;
        if (is_array($stored) && is_string($stored['revokedAt'] ?? null) && $stored['revokedAt'] !== '') {
            return [
                'valid' => false,
                'revoked' => true,
                'reason' => 'Entitlement has been suspended/revoked: ' . ($stored['revocationReason'] ?? 'no reason provided'),
                'claims' => $claims,
            ];
        }

        $now = isset($options['nowUnixSeconds']) && is_int($options['nowUnixSeconds']) ? $options['nowUnixSeconds'] : time();
        if (isset($claims['nbf']) && is_int($claims['nbf']) && $now < $claims['nbf']) {
            return ['valid' => false, 'reason' => 'Entitlement token is not yet valid (nbf).', 'claims' => $claims];
        }
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        if (!is_int($iat) || !is_int($exp) || $exp <= $iat) {
            return ['valid' => false, 'reason' => 'Invalid iat/exp timestamps.', 'claims' => $claims];
        }

        $inOfflineGrace = false;
        if ($now > $exp) {
            $grace = (($options['offline'] ?? false) === true && is_int($claims['offlineGraceSeconds'] ?? null))
                ? max(0, min(self::MAX_OFFLINE_GRACE_SECONDS, $claims['offlineGraceSeconds']))
                : 0;
            if ($grace > 0 && $now <= $exp + $grace) {
                $inOfflineGrace = true;
            } else {
                return ['valid' => false, 'reason' => 'Entitlement token has expired.', 'claims' => $claims];
            }
        }

        if (isset($options['audience']) && is_string($options['audience']) && $options['audience'] !== '') {
            if (($claims['aud'] ?? null) !== $options['audience']) {
                return ['valid' => false, 'reason' => "Audience mismatch (expected {$options['audience']}).", 'claims' => $claims];
            }
        }
        if (isset($options['runtimeId']) && is_string($options['runtimeId']) && $options['runtimeId'] !== '') {
            if (!is_array($claims['allowedRuntimes'] ?? null) || !in_array($options['runtimeId'], $claims['allowedRuntimes'], true)) {
                return ['valid' => false, 'reason' => "Entitlement does not authorize runtime \"{$options['runtimeId']}\".", 'claims' => $claims];
            }
        }
        if (isset($options['optionalModules']) && is_array($options['optionalModules']) && $options['optionalModules'] !== []) {
            $allowedMods = is_array($claims['allowedModules'] ?? null) ? $claims['allowedModules'] : [];
            $missing = array_values(array_diff($options['optionalModules'], $allowedMods));
            if ($missing !== []) {
                return ['valid' => false, 'reason' => 'Entitlement does not authorize module(s): ' . implode(', ', $missing), 'claims' => $claims];
            }
        }
        if (is_array($claims['allowedDomains'] ?? null) && $claims['allowedDomains'] !== [] && isset($options['hostname']) && trim((string) $options['hostname']) !== '') {
            $host = self::normalizeHostname((string) $options['hostname']);
            $matched = false;
            foreach ($claims['allowedDomains'] as $rule) {
                if (is_string($rule) && self::hostnameMatchesRule($host, $rule)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return ['valid' => false, 'reason' => "Hostname \"{$host}\" is not authorized by allowedDomains.", 'claims' => $claims];
            }
        }

        return [
            'valid' => true,
            'revoked' => false,
            'inOfflineGrace' => $inOfflineGrace,
            'reason' => $inOfflineGrace ? 'Verified (within offline grace period).' : 'Signature and claims verified.',
            'claims' => $claims,
        ];
    }

    public static function extractEd25519SeedFromPkcs8Pem(string $pem): string
    {
        $normalized = str_contains($pem, '\\n') && !str_contains($pem, "\n")
            ? str_replace('\\n', "\n", $pem)
            : $pem;
        if (preg_match('/-----BEGIN PRIVATE KEY-----(.*?)-----END PRIVATE KEY-----/s', $normalized, $m) !== 1) {
            throw new \InvalidArgumentException('Entitlement private key must be a PKCS#8 PEM ("BEGIN PRIVATE KEY").');
        }
        $der = base64_decode((string) preg_replace('/\s+/', '', $m[1]), true);
        $prefix = hex2bin(self::PKCS8_ED25519_PREFIX_HEX);
        if ($der === false || $prefix === false || strlen($der) !== 48 || !str_starts_with($der, $prefix)) {
            throw new \InvalidArgumentException('Unsupported PKCS#8 Ed25519 private key encoding.');
        }
        return substr($der, 16, 32);
    }

    public static function normalizeHostname(string $host): string
    {
        $value = strtolower(trim($host));
        if ($value === '') {
            return '';
        }
        if (str_contains($value, '://')) {
            $parsed = parse_url($value, PHP_URL_HOST);
            if (!is_string($parsed)) {
                return '';
            }
            $value = strtolower(trim($parsed, '[]'));
        } else {
            $slash = strpos($value, '/');
            if ($slash !== false) {
                $value = substr($value, 0, $slash);
            }
            if (str_starts_with($value, '[')) {
                $end = strpos($value, ']');
                if ($end === false) {
                    return '';
                }
                $value = substr($value, 1, $end - 1);
            } elseif (substr_count($value, ':') === 1) {
                $value = substr($value, 0, (int) strpos($value, ':'));
            }
        }
        return rtrim($value, '.');
    }

    public static function hostnameMatchesRule(string $hostname, string $rule): bool
    {
        $normHost = self::normalizeHostname($hostname);
        $normRule = self::normalizeHostname($rule);
        if ($normHost === '' || $normRule === '' || $normRule === '*') {
            return false;
        }
        if (str_starts_with($normRule, '*.')) {
            $base = substr($normRule, 2);
            if (!str_contains($base, '.')) {
                return false;
            }
            if (!str_ends_with($normHost, '.' . $base)) {
                return false;
            }
            $prefix = substr($normHost, 0, strlen($normHost) - strlen($base) - 1);
            return $prefix !== '' && !str_contains($prefix, '.');
        }
        return $normHost === $normRule;
    }

    /** @return list<string> */
    private static function parseAndValidateDomains(mixed $raw): array
    {
        if (is_string($raw)) {
            $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];
            $raw = array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('allowedDomains must be an array or comma-separated hostnames.');
        }
        $out = [];
        foreach ($raw as $entry) {
            if (!is_string($entry)) {
                throw new \InvalidArgumentException('Each domain rule must be a string.');
            }
            $rule = strtolower(trim($entry));
            if ($rule === '') {
                continue;
            }
            if ($rule === '*' || str_contains($rule, '://') || str_contains($rule, '/') || str_contains($rule, ':')) {
                throw new \InvalidArgumentException("Invalid domain rule \"{$entry}\". Use exact hostnames (app.example.com) or single-label wildcards (*.example.com).");
            }
            if (str_starts_with($rule, '*.')) {
                $base = substr($rule, 2);
                if (!str_contains($base, '.') || str_contains($base, '*') || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $base) !== 1) {
                    throw new \InvalidArgumentException("Invalid wildcard domain rule \"{$entry}\". Bare TLD wildcards (e.g. *.com) are rejected.");
                }
            } elseif (preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $rule) !== 1) {
                throw new \InvalidArgumentException("Invalid hostname rule \"{$entry}\".");
            }
            if (!in_array($rule, $out, true)) {
                $out[] = $rule;
            }
        }
        return $out;
    }

    private function computeStatus(array $rec, int $now): string
    {
        if (is_string($rec['revokedAt'] ?? null) && $rec['revokedAt'] !== '') {
            return 'revoked';
        }
        if (is_int($rec['exp'] ?? null) && $now > $rec['exp']) {
            return 'expired';
        }
        return 'active';
    }

    private function loadPrivateKeyPem(string &$source): ?string
    {
        if ($this->privateKeyPemOverride !== null && trim($this->privateKeyPemOverride) !== '') {
            $source = 'override';
            return $this->privateKeyPemOverride;
        }
        $inline = $this->readEnv('ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY');
        if ($inline !== '') {
            $source = 'env';
            return $inline;
        }
        $file = $this->readEnv('ZIPP_EXT_ENTITLEMENT_PRIVATE_KEY_FILE');
        if ($file !== '' && is_file($file) && is_readable($file)) {
            $bytes = @file_get_contents($file);
            if (is_string($bytes) && trim($bytes) !== '') {
                $source = 'file';
                return $bytes;
            }
        }
        $source = 'unconfigured';
        return null;
    }

    private function readEnv(string $name): string
    {
        if (class_exists(Environment::class)) {
            $v = Environment::get($name, '');
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        $g = getenv($name);
        if (is_string($g) && trim($g) !== '') {
            return trim($g);
        }
        $e = $_ENV[$name] ?? '';
        return is_string($e) ? trim($e) : '';
    }

    /** @return array{schemaVersion:int, licenses:array<string,array>, acceptances:list<array>} */
    private function readState(): array
    {
        $empty = ['schemaVersion' => 1, 'licenses' => [], 'acceptances' => []];
        if (!is_file($this->storePath)) {
            return $empty;
        }
        $raw = @file_get_contents($this->storePath);
        if (!is_string($raw) || trim($raw) === '') {
            return $empty;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $empty;
        }
        return [
            'schemaVersion' => 1,
            'licenses' => is_array($decoded['licenses'] ?? null) ? $decoded['licenses'] : [],
            'acceptances' => array_values(is_array($decoded['acceptances'] ?? null) ? $decoded['acceptances'] : []),
        ];
    }

    /** @param callable(array):array $mutator */
    private function mutateState(callable $mutator): void
    {
        $dir = dirname($this->storePath);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Runtime licence ledger directory is unavailable.');
        }
        $lockPath = $this->storePath . '.lock';
        $lockFp = @fopen($lockPath, 'c+');
        if ($lockFp === false) {
            throw new \RuntimeException('Could not open runtime licence ledger lock.');
        }
        try {
            if (!flock($lockFp, LOCK_EX)) {
                throw new \RuntimeException('Could not acquire runtime licence ledger lock.');
            }
            $current = $this->readState();
            $next = $mutator($current);
            $encoded = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $tmp = tempnam($dir, '.zipp-lic-');
            if ($tmp === false) {
                throw new \RuntimeException('Could not allocate temporary ledger file.');
            }
            try {
                if (file_put_contents($tmp, $encoded, LOCK_EX) === false) {
                    throw new \RuntimeException('Could not write temporary ledger file.');
                }
                self::renameWithRetry($tmp, $this->storePath);
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
        } finally {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }

    private static function renameWithRetry(string $src, string $dest): void
    {
        $attempts = PHP_OS_FAMILY === 'Windows' ? 8 : 1;
        for ($i = 0; $i < $attempts; $i++) {
            if (@rename($src, $dest)) {
                return;
            }
            if ($i < $attempts - 1) {
                usleep(25000 * ($i + 1));
            }
        }
        throw new \RuntimeException('Could not replace runtime licence ledger file.');
    }

    private static function requireCleanString(mixed $val, string $field, int $min, int $max): string
    {
        if (!is_string($val)) {
            throw new \InvalidArgumentException("{$field} must be a string.");
        }
        $trimmed = trim($val);
        $len = mb_strlen($trimmed);
        if ($len < $min || $len > $max) {
            throw new \InvalidArgumentException("{$field} must contain {$min}-{$max} characters.");
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new \InvalidArgumentException("{$field} must not contain control characters.");
        }
        return $trimmed;
    }

    private static function optionalCleanString(mixed $val, string $field, int $max): ?string
    {
        if ($val === null || $val === '') {
            return null;
        }
        if (!is_string($val)) {
            throw new \InvalidArgumentException("{$field} must be a string.");
        }
        $trimmed = trim($val);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed) > $max) {
            throw new \InvalidArgumentException("{$field} must be at most {$max} characters.");
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $trimmed) === 1) {
            throw new \InvalidArgumentException("{$field} contains invalid control characters.");
        }
        return $trimmed;
    }

    private static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $input): ?string
    {
        if ($input === '' || preg_match('/^[A-Za-z0-9_-]+$/', $input) !== 1) {
            return null;
        }
        $pad = (4 - (strlen($input) % 4)) % 4;
        $decoded = base64_decode(strtr($input, '-_', '+/') . str_repeat('=', $pad), true);
        return $decoded === false ? null : $decoded;
    }
}
