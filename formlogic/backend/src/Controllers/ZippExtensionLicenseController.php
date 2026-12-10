<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Helpers\IpResolver;
use FormLogic\Services\AuditService;
use FormLogic\Services\ZippExtensionInstallerService;
use FormLogic\Services\ZippExtensionLicenseService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Admin endpoints (/api/admin/runtime-licenses/* and /api/admin/runtime-extensions/*)
 * for managing proprietary ZIPP Runtime Extensions installation, licence acceptance,
 * and commercial entitlements (`LicenseRef-ZIPP-Runtime-Proprietary` v1.1).
 *
 * Protected by the parent `/api/admin` group middleware (Auth + AdminGate + CSRF).
 */
class ZippExtensionLicenseController
{
    use JsonResponseTrait;

    private ZippExtensionInstallerService $installer;

    public function __construct(
        private ZippExtensionLicenseService $service,
        private ?AuditService $auditService = null,
        private ?LoggerInterface $logger = null,
        ?ZippExtensionInstallerService $installer = null,
    ) {
        $this->installer = $installer ?? new ZippExtensionInstallerService(null, null, null, $this->service);
    }

    /** GET /api/admin/runtime-licenses */
    public function overview(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, $this->service->overview());
    }

    /** POST /api/admin/runtime-licenses */
    public function issue(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Request body must be a JSON object.'], 400);
        }
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');
        try {
            $record = $this->service->issue($body, $actor);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 503);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime licence issuance failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not issue runtime licence.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_license_issue',
            'zipp_runtime_license',
            $record['licenseId'],
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            [
                'customerId' => $record['customerId'],
                'usageClass' => $record['usageClass'],
                'audience' => $record['audience'],
                'allowedRuntimes' => $record['allowedRuntimes'],
                'expiresAt' => $record['expiresAt'],
                'keyId' => $record['keyId'],
            ]
        );

        return $this->jsonResponse($response, ['license' => $record], 201);
    }

    /** POST /api/admin/runtime-licenses/{id}/revoke */
    public function revoke(Request $request, Response $response, array $args): Response
    {
        $id = (string) ($args['id'] ?? '');
        $body = $request->getParsedBody();
        $reason = is_array($body) ? (string) ($body['reason'] ?? '') : '';
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');

        try {
            $record = $this->service->revoke($id, $reason, $actor);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\OutOfBoundsException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 404);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime licence revoke failed', ['licenseId' => $id, 'error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not suspend/revoke licence.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_license_revoke',
            'zipp_runtime_license',
            $id,
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            ['reason' => $record['revocationReason']]
        );

        return $this->jsonResponse($response, ['license' => $record]);
    }

    /** POST /api/admin/runtime-licenses/{id}/reinstate */
    public function reinstate(Request $request, Response $response, array $args): Response
    {
        $id = (string) ($args['id'] ?? '');
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');

        try {
            $record = $this->service->reinstate($id, $actor);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\OutOfBoundsException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 404);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime licence reinstate failed', ['licenseId' => $id, 'error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not reinstate licence.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_license_reinstate',
            'zipp_runtime_license',
            $id,
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            []
        );

        return $this->jsonResponse($response, ['license' => $record]);
    }

    /** POST /api/admin/runtime-licenses/verify */
    public function verify(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['token'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'token is required.'], 400);
        }
        $token = $body['token'];
        if (!is_string($token) && !is_array($token)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'token must be a JSON string or object.'], 400);
        }
        $options = [
            'runtimeId' => is_string($body['runtimeId'] ?? null) ? trim($body['runtimeId']) : '',
            'audience' => is_string($body['audience'] ?? null) ? trim($body['audience']) : '',
            'hostname' => is_string($body['hostname'] ?? null) ? trim($body['hostname']) : '',
            'optionalModules' => is_array($body['optionalModules'] ?? null) ? $body['optionalModules'] : [],
            'offline' => ($body['offline'] ?? false) === true,
        ];
        return $this->jsonResponse($response, $this->service->verify($token, $options));
    }

    /** POST /api/admin/runtime-licenses/acceptances */
    public function recordAcceptance(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Request body must be a JSON object.'], 400);
        }
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');
        try {
            $entry = $this->service->recordAcceptance($body, $actor);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime licence acceptance record failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not record licence acceptance.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_license_acceptance',
            'zipp_runtime_license_acceptance',
            $entry['id'],
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            [
                'customerId' => $entry['customerId'],
                'runtimeId' => $entry['runtimeId'],
                'licenseVersion' => $entry['licenseVersion'],
                'licenseSha256' => $entry['licenseSha256'],
            ]
        );

        return $this->jsonResponse($response, ['acceptance' => $entry], 201);
    }

    /** GET /api/admin/runtime-extensions(?check=1) */
    public function extensionsStatus(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $checkRemote = ($query['check'] ?? '') === '1' || ($query['check'] ?? '') === 'true';
        return $this->jsonResponse($response, $this->installer->status($checkRemote));
    }

    /** POST /api/admin/runtime-extensions/install */
    public function installExtensions(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Request body must be a JSON object.'], 400);
        }
        $runtimes = null;
        if (array_key_exists('runtimes', $body) && $body['runtimes'] !== null) {
            if (!is_array($body['runtimes'])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'runtimes must be an array of runtime IDs.'], 400);
            }
            $runtimes = array_values($body['runtimes']);
        }
        $acceptLicense = ($body['acceptLicense'] ?? false) === true;
        $authorityConfirmed = ($body['authorityConfirmed'] ?? $acceptLicense) === true;
        $autoUpdate = array_key_exists('autoUpdateOnUpgrade', $body) ? ($body['autoUpdateOnUpgrade'] === true) : null;
        $allowExperimental = array_key_exists('allowExperimental', $body) ? ($body['allowExperimental'] === true) : null;
        $entitlementToken = $body['entitlementToken'] ?? null;
        $mergeWithInstalled = ($body['replaceAll'] ?? false) !== true;
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');

        try {
            $result = $this->installer->install(
                $runtimes,
                $acceptLicense,
                $authorityConfirmed,
                $actor,
                'admin',
                $autoUpdate,
                $allowExperimental,
                $entitlementToken,
                $mergeWithInstalled
            );
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            $this->logger?->warning('ZIPP runtime extension install failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 502);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime extension install error', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not install ZIPP runtime extensions.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_extensions_install',
            'zipp_runtime_extensions',
            'site',
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            [
                'installed' => $result['installed'],
                'licenseAccepted' => $result['status']['licenseAccepted'] ?? false,
            ]
        );

        return $this->jsonResponse($response, $result);
    }

    /** POST /api/admin/runtime-extensions/remove */
    public function removeExtensions(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $runtimes = null;
        if (is_array($body) && array_key_exists('runtimes', $body) && $body['runtimes'] !== null) {
            if (!is_array($body['runtimes'])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'runtimes must be an array.'], 400);
            }
            $runtimes = array_values($body['runtimes']);
        }
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');

        try {
            $result = $this->installer->remove($runtimes, $actor);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime extension remove failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not remove ZIPP runtime extensions.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_extensions_remove',
            'zipp_runtime_extensions',
            'site',
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            ['removed' => $result['removed']]
        );

        return $this->jsonResponse($response, $result);
    }

    /** PUT /api/admin/runtime-extensions/settings */
    public function updateExtensionSettings(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Request body must be a JSON object.'], 400);
        }
        $actor = (string) ($request->getAttribute('userId') ?? 'admin');

        try {
            $status = $this->installer->updateSettings($body);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger?->error('ZIPP runtime extension settings update failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not update runtime extension settings.'], 500);
        }

        $this->auditService?->log(
            'admin.runtime_extensions_settings',
            'zipp_runtime_extensions',
            'site',
            $actor,
            IpResolver::fromEnvironment()->getClientIp($request),
            [
                'autoUpdateOnUpgrade' => $status['settings']['autoUpdateOnUpgrade'] ?? null,
                'allowExperimental' => $status['settings']['allowExperimental'] ?? null,
                'entitlementConfigured' => $status['settings']['entitlementConfigured'] ?? false,
            ]
        );

        return $this->jsonResponse($response, $status);
    }

    /** GET /api/runtime-extensions/config (public runtime-safe config for sandboxed SoftN frames) */
    public function publicRuntimeConfig(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, $this->installer->runtimeConfig())
            ->withHeader('Cache-Control', 'no-store');
    }
}
