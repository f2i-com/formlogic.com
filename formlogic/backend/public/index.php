<?php

declare(strict_types=1);

use DI\Container;
use DI\Bridge\Slim\Bridge as SlimBridge;
use Slim\Routing\RouteCollectorProxy;
use Monolog\Logger;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Formatter\LineFormatter;
use Psr\Log\LoggerInterface;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\AuthService;
use FormLogic\Services\FormService;
use FormLogic\Services\ResponseService;
use FormLogic\Services\FormLogicRuntime;
use FormLogic\Controllers\AuthController;
use FormLogic\Controllers\FormController;
use FormLogic\Controllers\ResponseController;
use FormLogic\Controllers\AIController;
use FormLogic\Middleware\CorsMiddleware;
use FormLogic\Middleware\CsrfMiddleware;
use FormLogic\Middleware\AuthMiddleware;
use FormLogic\Middleware\SecurityHeadersMiddleware;
use FormLogic\Middleware\RateLimitMiddleware;
use FormLogic\Middleware\BodySizeLimitMiddleware;
use FormLogic\Services\AIService;
use FormLogic\Services\DocumentConverter;
use FormLogic\Services\AppService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\AppResponseService;
use FormLogic\Services\WebhookService;
use FormLogic\Services\FormVersionService;
use FormLogic\Services\AuditService;
use FormLogic\Controllers\AppController;
use FormLogic\Controllers\AppUserController;
use FormLogic\Controllers\AppPublicController;
use FormLogic\Controllers\WebhookController;
use FormLogic\Services\PackService;
use FormLogic\Services\PackCatalogService;
use FormLogic\Services\PackFileService;
use FormLogic\Services\PackRatingService;
use FormLogic\Controllers\PackController;
use FormLogic\Controllers\PackCatalogController;
use FormLogic\Controllers\PackRatingController;
use FormLogic\Services\ApiKeyService;
use FormLogic\Services\FileStorageService;
use FormLogic\Controllers\ApiKeyController;
use FormLogic\Controllers\ExternalApiController;
use FormLogic\Controllers\FileController;
use FormLogic\Middleware\ApiKeyMiddleware;

require __DIR__ . '/../vendor/autoload.php';

\FormLogic\Support\StartupFailure::install();

// Pin PHP's timezone to UTC so date()/strtotime() output matches the pinned
// MySQL session (SET time_zone='+00:00') and SQLite's datetime('now'). A non-UTC
// php.ini would otherwise skew PHP-written timestamps against DB-written ones.
date_default_timezone_set('UTC');

// Load environment variables
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();
\FormLogic\Support\Environment::bootstrap();
if (\FormLogic\Support\Environment::get('APP_ENV', 'production') === 'development') {
    \FormLogic\Support\StartupFailure::showPhpErrors();
}

// Load settings
$settings = require __DIR__ . '/../config/settings.php';

\FormLogic\Support\StorageAccess::closeToOthers(__DIR__ . '/../storage', __DIR__ . '/../logs');

// Create Container
$container = new Container();

// Register settings
$container->set('settings', $settings['settings']);

// Register Monolog logger
$container->set(LoggerInterface::class, function (Container $c) {
    $logSettings = $c->get('settings')['logger'];
    $logger = new Logger($logSettings['name']);

    // Rotating file handler — one file per day, keep 30 days
    $fileHandler = new RotatingFileHandler(
        $logSettings['path'],
        30,
        $logSettings['level']
    );
    $fileHandler->setFormatter(new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        'Y-m-d H:i:s'
    ));
    $logger->pushHandler($fileHandler);

    // Also log errors to stderr in development for immediate visibility
    $isProduction = $c->get('settings')['isProduction'] ?? false;
    if (!$isProduction) {
        $stderrHandler = new StreamHandler('php://stderr', Logger::ERROR);
        $logger->pushHandler($stderrHandler);
    }

    return $logger;
});

// Register database connections
$container->set(MySQLConnection::class, function (Container $c) {
    $mysql = new MySQLConnection($c->get('settings')['mysql']);
    // Audit FL-DB-001: the request path runs ONE stamp SELECT, not the full
    // DDL sweep; a stale stamp migrates once under a named MySQL lock (see
    // MySQLConnection::ensureSchemaCurrent).
    static $schemaChecked = false;
    if (!$schemaChecked) {
        $mysql->ensureSchemaCurrent();
        $schemaChecked = true;
    }
    return $mysql;
});

$container->set(SQLiteConnection::class, function (Container $c) {
    return new SQLiteConnection($c->get('settings')['sqlite']['storage_path']);
});

// Register services
$container->set(\FormLogic\Services\EmailService::class, function (Container $c) {
    // A failed mail goes in the audit log. Fetched when one fails: /api/health builds this service
    // and has to answer while the database is down.
    return new \FormLogic\Services\EmailService($c->get(LoggerInterface::class), null, static fn () => $c->get(AuditService::class));
});

$container->set(AuthService::class, function (Container $c) {
    $settings = $c->get('settings');
    return new AuthService(
        $c->get(MySQLConnection::class),
        $settings['jwt'],
        $settings['rateLimit']['login'] ?? [],
        $c->get(\FormLogic\Services\EmailService::class),
        (int) ($settings['cloud']['signupFreeDays'] ?? 30),
        $settings['adminEmails'] ?? []
    );
});

// Admin panel services: maintenance flag (file-based), platform oversight queries,
// and the in-place upgrade machinery.
$container->set(\FormLogic\Services\MaintenanceService::class, function () {
    return new \FormLogic\Services\MaintenanceService(\FormLogic\Services\MaintenanceService::defaultPath());
});
$container->set(\FormLogic\Services\AdminService::class, function (Container $c) {
    return new \FormLogic\Services\AdminService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Services\UpgradeService::class, function (Container $c) {
    return new \FormLogic\Services\UpgradeService(
        \FormLogic\Services\UpgradeService::defaultApiRoot(),
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\MaintenanceService::class)
    );
});
$container->set(\FormLogic\Controllers\AdminController::class, function (Container $c) {
    return new \FormLogic\Controllers\AdminController(
        $c->get(\FormLogic\Services\AdminService::class),
        $c->get(AuthService::class),
        $c->get(\FormLogic\Services\MaintenanceService::class),
        $c->get(\FormLogic\Services\UpgradeService::class),
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(ResponseService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class),
        $c->get(\FormLogic\Services\AccountBackupService::class),
        $c->get(\FormLogic\Services\ScheduledBackupService::class),
        $c->get(\FormLogic\Services\MfaService::class),
        new \FormLogic\Services\AccountErasureService(
            $c->get(AuthService::class),
            $c->get(FormService::class),
            $c->get(AppService::class),
            $c->get(\FormLogic\Services\TrashService::class),
            $c->get(LoggerInterface::class),
            $c->get(MySQLConnection::class)->getConnection()
        ),
        $c->get(\FormLogic\Services\EmailService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\RuntimeEngineService::class),
        $c->get(\FormLogic\Services\AdminSupportActivity::class),
        $c->get(\FormLogic\Services\SiteAiDesktopSettings::class),
        $c->get(\FormLogic\Services\AppUserService::class),
        $c->get(\FormLogic\Services\NativeAppService::class)
    );
});

// Which client engine an embedded Softn app runs on: the site policy, the owner's code-trust
// verification and what the installed hosted runtime advertises. Fails closed to zipp-web-python.
$container->set(\FormLogic\Services\RuntimeEngineService::class, function (Container $c) {
    return new \FormLogic\Services\RuntimeEngineService($c->get(MySQLConnection::class));
});

// Scheduled nightly site backups (bin/backup-accounts.php + the admin panel's
// Platform card): dated folders of per-account zips + a whole-site MySQL dump.
$container->set(\FormLogic\Services\ScheduledBackupService::class, function (Container $c) use ($settings) {
    return new \FormLogic\Services\ScheduledBackupService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\AccountBackupService::class),
        $c->get(\FormLogic\Services\UpgradeService::class),
        ($settings['settings']['backups'] ?? []) + [
            'privateForms' => (bool) ($settings['settings']['cloud']['privateForms'] ?? false),
            'uploads' => $settings['settings']['uploads'] ?? [],
        ],
        $c->get(LoggerInterface::class)
    );
});

// Account backups: owner full-workspace export/import zips + the admin
// structure-only backup manifest (paths + schema, never record data).
$container->set(\FormLogic\Services\AccountBackupService::class, function (Container $c) use ($settings) {
    return new \FormLogic\Services\AccountBackupService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(\FormLogic\Services\AppUserService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(ResponseService::class),
        ($settings['settings']['backups'] ?? []) + [
            'privateForms' => (bool) ($settings['settings']['cloud']['privateForms'] ?? false),
            'uploads' => $settings['settings']['uploads'] ?? [],
        ],
        $settings['settings']['sqlite']['storage_path'],
        $settings['settings']['uploads']['storagePath'] ?? __DIR__ . '/../storage/uploads',
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(LoggerInterface::class),
        new \FormLogic\Database\SqliteSnapshot(),
        $c->get(\FormLogic\Services\NativeAppService::class)
    );
});
$container->set(\FormLogic\Controllers\AccountBackupController::class, function (Container $c) {
    return new \FormLogic\Controllers\AccountBackupController(
        $c->get(\FormLogic\Services\AccountBackupService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class)
    );
});

// Recycle bin: deletes snapshot first (AccountBackupService::exportScoped) and
// restore is a preserve-ids re-import — see TrashService for the full contract.
$container->set(\FormLogic\Services\TrashService::class, function (Container $c) use ($settings) {
    return new \FormLogic\Services\TrashService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(\FormLogic\Services\AccountBackupService::class),
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $settings['settings']['trash'] ?? [],
        $c->get(LoggerInterface::class)
    );
});
$container->set(\FormLogic\Controllers\TrashController::class, function (Container $c) {
    return new \FormLogic\Controllers\TrashController(
        $c->get(\FormLogic\Services\TrashService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class)
    );
});

// Register webhook service (early, used by FormService and ResponseService)
$container->set(WebhookService::class, function (Container $c) {
    return new WebhookService(
        $c->get(MySQLConnection::class),
        $c->get(LoggerInterface::class)
    );
});

// Register audit service
$container->set(AuditService::class, function (Container $c) use ($settings) {
    // Use explicit AUDIT_HMAC_KEY if set, otherwise derive from JWT secret
    $auditHmacKey = \FormLogic\Support\Environment::get('AUDIT_HMAC_KEY');
    if (empty($auditHmacKey)) {
        $jwtSecret = $settings['settings']['jwt']['secret'] ?? '';
        $auditHmacKey = hash('sha256', 'formlogic-audit:' . $jwtSecret);
    }
    return new AuditService(
        $c->get(MySQLConnection::class),
        $c->get(LoggerInterface::class),
        $auditHmacKey
    );
});

$container->set(FormService::class, function (Container $c) {
    return new FormService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(WebhookService::class),
        $c->get(FileStorageService::class)
    );
});

// Register form version service
$container->set(FormVersionService::class, function (Container $c) {
    return new FormVersionService(
        $c->get(MySQLConnection::class),
        $c->get(FormService::class)
    );
});

// Register FormLogic runtime with execution limits
$container->set(FormLogicRuntime::class, function (Container $c) {
    return new FormLogicRuntime([
        'maxInstructions' => 50000,
        'maxWallTimeMs' => 2000,
        'maxCallDepth' => 100,
    ]);
});

$container->set(ResponseService::class, function (Container $c) {
    $service = new ResponseService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(FormLogicRuntime::class),
        $c->get(LoggerInterface::class),
        $c->get(WebhookService::class),
        $c->get(FileStorageService::class),
        $c->get(\FormLogic\Services\FlowService::class)
    );
    // N3b signed op log (docs/FORMLOGIC_DATA_NODES.md §12): injection-only so
    // the Cloud signing key resolves through ONE configured path.
    $service->setDataOperationLog($c->get(\FormLogic\Services\DataOperationLogService::class));
    // Bridge for FormLogic forms bound directly to hosted SoftN app SQLite tables.
    $service->setNativeTableBridge(new \FormLogic\Services\NativeTableFormBridge(
        $c->get(MySQLConnection::class)->getConnection(),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        null,
        static fn () => $c->get(\FormLogic\Services\NativeRecordEventRouter::class)
    ));
    return $service;
});
$container->set(\FormLogic\Services\DataOperationLogService::class, function (Container $c) {
    return new \FormLogic\Services\DataOperationLogService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\DataCloudSigner::class)
    );
});

// Register controllers
$container->set(AuthController::class, function (Container $c) {
    $settings = $c->get('settings');
    // Same derivation as the CsrfMiddleware wiring, so issued + validated tokens match.
    $csrfSecret = CsrfMiddleware::secretForJwt((string) ($settings['jwt']['secret'] ?? ''));
    return new AuthController(
        $c->get(AuthService::class),
        $settings['cookie'] ?? [],
        $settings['jwt']['expiry'] ?? 86400,
        $c->get(LoggerInterface::class),
        $c->get(AuditService::class),
        $csrfSecret,
        $c->get(FormService::class),
        $c->get(AppService::class),
        $c->get(ApiKeyService::class),
        $c->get(MySQLConnection::class),
        // Erasure wipes the user's recycle bin (fail-closed) — it never trashes.
        $c->get(\FormLogic\Services\TrashService::class),
        $c->get(\FormLogic\Services\MfaService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\AppDomainService::class),
        $c->get(\FormLogic\Services\AppDomainSignInService::class),
        $c->get(\FormLogic\Services\AdminSupportActivity::class)
    );
});
$container->set(\FormLogic\Services\AdminSupportActivity::class, function (Container $c) {
    return new \FormLogic\Services\AdminSupportActivity(
        $c->get(MySQLConnection::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\EmailService::class)
    );
});

$container->set(\FormLogic\Services\MfaService::class, function (Container $c) {
    return new \FormLogic\Services\MfaService(
        $c->get(MySQLConnection::class),
        new \FormLogic\Services\TotpService(),
        // Switching two-factor auth off revokes code trust; that revocation must be recorded.
        $c->get(AuditService::class)
    );
});

$container->set(FormController::class, function (Container $c) {
    $controller = new FormController(
        $c->get(FormService::class),
        $c->get(LoggerInterface::class),
        $c->get(FormVersionService::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\AppReportService::class),
        $c->get(\FormLogic\Services\TrashService::class),
        $c->get(\FormLogic\Services\FormEncryptionService::class)
    );
    $controller->setFormSqliteDatabase($c->get(\FormLogic\Services\FormSqliteDatabaseService::class));
    return $controller;
});

// E2EE Private Forms (docs/E2EE_PRIVATE_FORMS_PLAN.md): per-form encryption state +
// the per-user vault. Byte fields cross the API as base64; rows store raw bytes.
$container->set(\FormLogic\Services\FormEncryptionService::class, function (Container $c) {
    $settings = $c->get('settings');
    return new \FormLogic\Services\FormEncryptionService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $settings['uploads']['storagePath'] ?? __DIR__ . '/../storage/uploads'
    );
});
$container->set(\FormLogic\Services\VaultService::class, function (Container $c) {
    return new \FormLogic\Services\VaultService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\VaultController::class, function (Container $c) {
    return new \FormLogic\Controllers\VaultController(
        $c->get(\FormLogic\Services\VaultService::class),
        (bool) ($c->get('settings')['cloud']['privateForms'] ?? false)
    );
});
$container->set(\FormLogic\Controllers\FormEncryptionController::class, function (Container $c) {
    return new \FormLogic\Controllers\FormEncryptionController(
        $c->get(\FormLogic\Services\FormEncryptionService::class),
        $c->get(FormService::class),
        $c->get(LoggerInterface::class),
        (bool) ($c->get('settings')['cloud']['privateForms'] ?? false)
    );
});

// Encrypted data nodes — N2 Cloud snapshots (docs/FORMLOGIC_DATA_NODES.md §9).
$container->set(\FormLogic\Services\DataCloudSigner::class, function (Container $c) {
    $settings = $c->get('settings');
    $uploads = $settings['uploads']['storagePath'] ?? __DIR__ . '/../storage/uploads';
    return new \FormLogic\Services\DataCloudSigner(
        dirname($uploads) . '/keys/data-cloud-signing.key',
        \FormLogic\Support\Environment::get('DATA_CLOUD_SIGNING_SEED', '') ?: null
    );
});
$container->set(\FormLogic\Services\DataSnapshotService::class, function (Container $c) {
    $settings = $c->get('settings');
    $uploads = $settings['uploads']['storagePath'] ?? __DIR__ . '/../storage/uploads';
    return new \FormLogic\Services\DataSnapshotService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(\FormLogic\Services\DataCloudSigner::class),
        dirname($uploads) . '/data-snapshots'
    );
});
$container->set(\FormLogic\Services\DataAccountBackupService::class, function (Container $c) {
    $settings = $c->get('settings');
    $uploads = $settings['uploads']['storagePath'] ?? __DIR__ . '/../storage/uploads';
    return new \FormLogic\Services\DataAccountBackupService(
        $c->get(\FormLogic\Services\AccountBackupService::class),
        $c->get(\FormLogic\Services\DataCloudSigner::class),
        dirname($uploads) . '/data-snapshots',
        $c->get(MySQLConnection::class)
    );
});
$container->set(\FormLogic\Services\DataNodeService::class, function (Container $c) {
    return new \FormLogic\Services\DataNodeService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Services\DataPlacementService::class, function (Container $c) {
    return new \FormLogic\Services\DataPlacementService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\DataCloudSigner::class)
    );
});
$container->set(\FormLogic\Controllers\DataNodeController::class, function (Container $c) {
    return new \FormLogic\Controllers\DataNodeController(
        $c->get(\FormLogic\Services\DataSnapshotService::class),
        $c->get(\FormLogic\Services\DataCloudSigner::class),
        $c->get(\FormLogic\Services\DataAccountBackupService::class),
        $c->get(\FormLogic\Services\DataNodeService::class),
        (bool) ($c->get('settings')['cloud']['dataNodes'] ?? false),
        $c->get(\FormLogic\Services\AccountBackupService::class),
        $c->get(\FormLogic\Services\AuditService::class)
    );
});
$container->set(\FormLogic\Services\BackupLinkService::class, function (Container $c) {
    return new \FormLogic\Services\BackupLinkService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\DesktopCommandService::class),
        $c->get(ApiKeyService::class),
    );
});
// Linking an OAIY server with a one-time code (App AI contract §2): the same issuer as the browser link.
$container->set(\FormLogic\Services\DesktopLinkIssuer::class, function (Container $c) {
    return new \FormLogic\Services\DesktopLinkIssuer($c->get(ApiKeyService::class), $c->get(\FormLogic\Services\FlowService::class), $c->get(LoggerInterface::class));
});
$container->set(\FormLogic\Services\DesktopLinkCodeService::class, function (Container $c) {
    return new \FormLogic\Services\DesktopLinkCodeService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\DesktopLinkIssuer::class),
        $c->get(ApiKeyService::class),
        // The codes' hashes are keyed with a secret of their own, derived from the JWT secret as the CSRF one is.
        hash('sha256', 'formlogic-desktop-link-codes:' . (string) ($c->get('settings')['jwt']['secret'] ?? ''))
    );
});
$container->set(\FormLogic\Controllers\DesktopLinkController::class, function (Container $c) {
    return new \FormLogic\Controllers\DesktopLinkController($c->get(\FormLogic\Services\DesktopLinkCodeService::class), $c->get(AuditService::class));
});

$container->set(\FormLogic\Controllers\BackupLinkController::class, function (Container $c) {
    return new \FormLogic\Controllers\BackupLinkController(
        $c->get(\FormLogic\Services\BackupLinkService::class),
        (bool) ($c->get('settings')['cloud']['dataNodes'] ?? false),
        $c->get(AuditService::class),
    );
});

$container->set(\FormLogic\Controllers\DataPlacementController::class, function (Container $c) {
    return new \FormLogic\Controllers\DataPlacementController(
        $c->get(\FormLogic\Services\DataNodeService::class),
        $c->get(\FormLogic\Services\DataPlacementService::class),
        $c->get(\FormLogic\Services\VaultService::class),
        (bool) ($c->get('settings')['cloud']['dataNodes'] ?? false)
    );
});

$container->set(WebhookController::class, function (Container $c) {
    return new WebhookController(
        $c->get(WebhookService::class),
        $c->get(FormService::class)
    );
});

$container->set(ResponseController::class, function (Container $c) {
    return new ResponseController(
        $c->get(ResponseService::class),
        $c->get(FormService::class),
        $c->get(SQLiteConnection::class),
        $c->get(LoggerInterface::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\EmailService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(MySQLConnection::class)
    );
});

// Register AI services
$container->set(AIService::class, function (Container $c) {
    $ai = new AIService();
    // The site's AI on the administrator's OAIY, when they have chosen one (SiteDesktopAi).
    $ai->useSiteDesktop($c->get(\FormLogic\Services\SiteDesktopAi::class));
    return $ai;
});
$container->set(\FormLogic\Services\SiteAiDesktopSettings::class, function (Container $c) {
    return new \FormLogic\Services\SiteAiDesktopSettings($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Services\SiteDesktopAi::class, function (Container $c) {
    return new \FormLogic\Services\SiteDesktopAi(
        $c->get(\FormLogic\Services\DesktopAiRelayService::class),
        $c->get(\FormLogic\Services\SiteAiDesktopSettings::class),
        // A computer's listings are asked for and read back in two requests, their turn's key
        // derived from a secret of their own, made from the JWT secret as the link codes' is. No
        // JWT secret, or one too short to be one, gives none (a hash of nothing is anyone's to make),
        // and listings then say they need it (SiteDesktopAi::listingKeys).
        secret: (static fn (string $jwt): ?string => strlen($jwt) >= 16 ? hash('sha256', 'formlogic-oaiy-listings:' . $jwt) : null)((string) ($c->get('settings')['jwt']['secret'] ?? ''))
    );
});

$container->set(DocumentConverter::class, function () {
    return new DocumentConverter();
});

$container->set(AIController::class, function (Container $c) {
    return new AIController(
        $c->get(AIService::class),
        $c->get(DocumentConverter::class),
        $c->get('settings')['uploads'] ?? [],
        $c->get(LoggerInterface::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\UserAiSettingsService::class),
        $c->get(ApiKeyService::class),
        // Plan Phase 6: shared chat tool handlers + audit sink for the hosted tool loop.
        $c->get(\FormLogic\Services\ChatToolsService::class),
        $c->get(AuditService::class)
    );
});

// Register Pack service
$container->set(PackService::class, function (Container $c) {
    return new PackService(
        $c->get(MySQLConnection::class),
        $c->get(FormService::class),
        $c->get(AppService::class),
        $c->get(AppUserService::class)
    );
});

$container->set(\FormLogic\Services\Packages\PackageV2InstallService::class, function (Container $c) {
    return new \FormLogic\Services\Packages\PackageV2InstallService($c->get(MySQLConnection::class));
});

$container->set(\FormLogic\Controllers\BundledExtensionController::class, function () {
    return new \FormLogic\Controllers\BundledExtensionController();
});

// SRV-404: flow artifacts — opaque handles to binary content produced/consumed by nodes, so
// large binaries never travel inside a flow's IR, node payloads, or run logs.
$container->set(\FormLogic\Services\Flows\ArtifactService::class, function (Container $c) {
    return new \FormLogic\Services\Flows\ArtifactService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\ArtifactController::class, function (Container $c) {
    return new \FormLogic\Controllers\ArtifactController(
        $c->get(\FormLogic\Services\Flows\ArtifactService::class),
        $c->get(MySQLConnection::class)
    );
});

// SRV-403: what a website may invoke on the owner's Desktop, derived from live installed
// state (host built-in, or a service the owner bound to an installed package's slot).
$container->set(\FormLogic\Services\Packages\ServiceAuthorizationService::class, function (Container $c) {
    return new \FormLogic\Services\Packages\ServiceAuthorizationService($c->get(MySQLConnection::class));
});

// Service binding slots (ADR-010 / SRV-405): the owner's answer to "which service, on which
// connection, fills this package's declared slot" — the compiler's input for lowering
// contributed service-action nodes.
$container->set(\FormLogic\Services\Packages\ServiceBindingService::class, function (Container $c) {
    return new \FormLogic\Services\Packages\ServiceBindingService($c->get(MySQLConnection::class));
});

// DESK-502: the durable install-job coordinator + its authenticated progress API.
$container->set(\FormLogic\Services\Packages\InstallJobService::class, function (Container $c) {
    return new \FormLogic\Services\Packages\InstallJobService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\PackageJobController::class, function (Container $c) {
    return new \FormLogic\Controllers\PackageJobController($c->get(\FormLogic\Services\Packages\InstallJobService::class));
});

// Package install plans (ADR-010 / PKG-106): owner-bound, expiring, single-use, digest-bound
// review units for the v2 lane — propose stores the exact reviewed bytes; confirm installs them.
$container->set(\FormLogic\Services\Packages\InstallPlanService::class, function (Container $c) {
    return new \FormLogic\Services\Packages\InstallPlanService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\Packages\PackageV2InstallService::class)
    );
});
$container->set(\FormLogic\Controllers\PackageInstallPlanController::class, function (Container $c) {
    return new \FormLogic\Controllers\PackageInstallPlanController(
        $c->get(\FormLogic\Services\Packages\InstallPlanService::class),
        $c->get(\FormLogic\Services\SigningService::class),
        // ADR-010 archive lane: propose accepts a multipart .formlogic upload too.
        $c->get(PackService::class),
        // OBS-702: the v2 install/update lane joins the audit trail.
        $c->get(AuditService::class)
    );
});

$container->set(PackController::class, function (Container $c) {
    return new PackController(
        $c->get(PackService::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\SigningService::class),
        // Uninstall pre-captures record-bearing pack forms into the recycle bin.
        $c->get(\FormLogic\Services\TrashService::class),
        // Application Package v2 (ADR-010): node-only aggregate install lane.
        $c->get(\FormLogic\Services\Packages\PackageV2InstallService::class),
        // SRV-405: service binding slots (which service fills a package's declared slot).
        $c->get(\FormLogic\Services\Packages\ServiceBindingService::class)
    );
});

// Pack marketplace services
$container->set(PackCatalogService::class, function (Container $c) {
    return new PackCatalogService($c->get(MySQLConnection::class));
});

$container->set(PackFileService::class, function (Container $c) {
    return new PackFileService($c->get('settings')['packs'] ?? []);
});

$container->set(PackRatingService::class, function (Container $c) {
    return new PackRatingService($c->get(MySQLConnection::class));
});

$container->set(PackCatalogController::class, function (Container $c) {
    return new PackCatalogController(
        $c->get(PackCatalogService::class),
        $c->get(PackFileService::class),
        $c->get(AuditService::class)
    );
});

$container->set(PackRatingController::class, function (Container $c) {
    return new PackRatingController(
        $c->get(PackRatingService::class),
        $c->get(PackCatalogService::class),
        $c->get(AuditService::class)
    );
});

$container->set(\FormLogic\Services\MarketplaceSandboxService::class, function (Container $c) use ($settings) {
    // A separately provisioned demo runtime must never change the engine
    // used by existing customer installations. The default is the shipped one.
    $demoRuntime = \FormLogic\Support\Environment::nonEmpty('MARKETPLACE_DEMO_RUNTIME_DIR');
    return new \FormLogic\Services\MarketplaceSandboxService(
        $demoRuntime === null
            ? $c->get(\FormLogic\Services\NativeAppService::class)
            : new \FormLogic\Services\NativeAppService(runtimePath: $demoRuntime),
        null,
        (string) ($settings['settings']['jwt']['secret'] ?? '')
    );
});
$container->set(\FormLogic\Services\MemberPluginService::class, function (Container $c) {
    return new \FormLogic\Services\MemberPluginService(
        $c->get(MySQLConnection::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class)
    );
});
$container->set(\FormLogic\Services\MarketplaceCommerceService::class, function (Container $c) use ($settings) {
    return new \FormLogic\Services\MarketplaceCommerceService(
        $c->get(MySQLConnection::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\MarketplaceSandboxService::class),
        $c->get(\FormLogic\Services\MemberPluginService::class),
        $c->get(PackCatalogService::class),
        !($settings['settings']['isProduction'] ?? false)
    );
});
$container->set(\FormLogic\Services\SoftnPackCatalog::class, function () {
    return new \FormLogic\Services\SoftnPackCatalog();
});
$container->set(\FormLogic\Services\FormSqliteDatabaseService::class, function (Container $c) {
    return new \FormLogic\Services\FormSqliteDatabaseService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(AppService::class),
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\PlanService::class)
    );
});
$container->set(\FormLogic\Controllers\AppDatabaseController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppDatabaseController(
        $c->get(\FormLogic\Services\FormSqliteDatabaseService::class)
    );
});
$container->set(\FormLogic\Controllers\MarketplaceController::class, function (Container $c) {
    return new \FormLogic\Controllers\MarketplaceController(
        $c->get(PackCatalogService::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\MarketplaceSandboxService::class),
        $c->get(\FormLogic\Services\MarketplaceCommerceService::class),
        $c->get(\FormLogic\Services\MemberPluginService::class),
        $c->get(AuditService::class),
        $c->get(PackService::class),
        $c->get(\FormLogic\Services\SoftnPackCatalog::class)
    );
});

// File storage service
$container->set(FileStorageService::class, function (Container $c) {
    $uploadsConfig = $c->get('settings')['uploads'] ?? [];
    $uploadsConfig['storagePath'] = $uploadsConfig['storagePath'] ?? __DIR__ . '/../storage/uploads';
    // Purpose-derived HMAC key for short-lived file receipt tokens (FILE-PRIV-001) —
    // same derivation pattern as the CSRF/audit keys.
    $uploadsConfig['receiptSecret'] = hash('sha256', 'formlogic-file-receipt:' . ($c->get('settings')['jwt']['secret'] ?? ''));
    return new FileStorageService($uploadsConfig);
});

$container->set(\FormLogic\Services\PlatformPlansService::class, fn () => new \FormLogic\Services\PlatformPlansService());

// Hosted-cloud plan limits (form count + storage) + cloud-access status.
$container->set(\FormLogic\Services\PlanService::class, function (Container $c) {
    return new \FormLogic\Services\PlanService(
        $c->get(MySQLConnection::class),
        $c->get(FileStorageService::class),
        array_replace($c->get('settings')['cloud'] ?? [], ['planEnforced' => false])
    );
});

$container->set(FileController::class, function (Container $c) {
    return new FileController(
        $c->get(FileStorageService::class),
        $c->get(FormService::class),
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(ResponseService::class),
        $c->get(\FormLogic\Services\AccessGateService::class)
    );
});

// Register API Key services
$container->set(ApiKeyService::class, function (Container $c) {
    return new ApiKeyService(
        $c->get(MySQLConnection::class)
    );
});

$container->set(ApiKeyController::class, function (Container $c) {
    return new ApiKeyController(
        $c->get(ApiKeyService::class),
        $c->get(FormService::class),
        $c->get(AuditService::class)
    );
});

// MCP: ephemeral tokens + the Model Context Protocol server (external AI drives the API).
$container->set(\FormLogic\Services\McpTokenService::class, function (Container $c) {
    return new \FormLogic\Services\McpTokenService($c->get(MySQLConnection::class));
});
// Shared, persistent rate-limit store (same one every RateLimitMiddleware wraps) — registered here so
// it can be injected straight into McpController for the connector_command tool (see below), not just
// used at route-middleware level.
$container->set(\FormLogic\Services\RateLimiter::class, function (Container $c) {
    return new \FormLogic\Services\RateLimiter($c->get(MySQLConnection::class)->getConnection());
});
$container->set(\FormLogic\Services\PublicFormDraftService::class, function (Container $c) {
    return new \FormLogic\Services\PublicFormDraftService(
        $c->get(MySQLConnection::class),
        $c->get(ResponseService::class),
    );
});
$container->set(\FormLogic\Services\McpDeviceAuthService::class, function (Container $c) {
    return new \FormLogic\Services\McpDeviceAuthService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\McpTokenService::class),
    );
});
$container->set(\FormLogic\Services\PublicFormMcpService::class, function (Container $c) {
    return new \FormLogic\Services\PublicFormMcpService(
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(ResponseService::class),
        $c->get(\FormLogic\Services\PublicFormDraftService::class),
        $c->get(\FormLogic\Services\McpDeviceAuthService::class),
        $c->get(ResponseController::class),
        $c->get(\FormLogic\Services\FormEncryptionService::class),
    );
});
$container->set(\FormLogic\Controllers\McpController::class, function (Container $c) {
    return new \FormLogic\Controllers\McpController(
        $c->get(\FormLogic\Services\McpTokenService::class),
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(ResponseService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class),
        $c->get(\FormLogic\Services\AppReportService::class),
        $c->get(\FormLogic\Services\DesktopCommandService::class),
        // connector_command is gated by the SAME per-user 30-per-60s budget as the web enqueue path
        // (POST /api/app/{slug}/connector-commands), since it calls DesktopCommandService directly and
        // so never passes through that route's RateLimitMiddleware.
        $c->get(\FormLogic\Services\RateLimiter::class),
        null,
        // Same account form-count quota FormController enforces on the web create path — MCP calls
        // FormService directly and would otherwise let an AI create forms past the plan limit.
        $c->get(\FormLogic\Services\PlanService::class),
        // Flows: the same owner CRUD surface the /flows workspace uses (create_flow,
        // create_flow_binding, … — lets an AI automate the apps it builds).
        $c->get(\FormLogic\Services\FlowService::class),
        // Recycle bin: MCP flow deletes snapshot first, like the web surface.
        $c->get(\FormLogic\Services\TrashService::class),
        // Blueprints (diagrams) over MCP: sketch via blueprint_propose_elements, read via
        // list/get_blueprint, and materialize_blueprint turns the diagram into a real app.
        $c->get(\FormLogic\Services\BlueprintService::class),
        $c->get(\FormLogic\Services\BlueprintMaterializeService::class),
        $c->get(\FormLogic\Services\HostedAppService::class),
        $c->get(\FormLogic\Services\AppCompositionService::class),
        $c->get(\FormLogic\Services\PackService::class),
        $c->get(\FormLogic\Services\AppUserService::class),
        $c->get(\FormLogic\Services\RuntimeEngineService::class),
        softnDirectory: $c->get(\FormLogic\Services\SoftnDirectoryService::class),
        recordEvents: $c->get(\FormLogic\Services\NativeRecordEventRouter::class),
        publicFormMcp: $c->get(\FormLogic\Services\PublicFormMcpService::class),
    );
});
// MCP OAuth 2.1: discovery metadata + client registration (DCR/CIMD) + code/refresh grants, so
// Claude ("Settings → Connectors") / ChatGPT / Claude Code can connect by URL with no manual token.
$container->set(\FormLogic\Services\McpOAuthService::class, function (Container $c) {
    return new \FormLogic\Services\McpOAuthService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\McpTokenService::class),
        $c->get(LoggerInterface::class)
    );
});
$container->set(\FormLogic\Controllers\McpOAuthController::class, function (Container $c) {
    return new \FormLogic\Controllers\McpOAuthController(
        $c->get(\FormLogic\Services\McpOAuthService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class),
        // Desktop device-link: token exchange mints a scoped flk_ key tied to a desktop connection.
        $c->get(ApiKeyService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\McpDeviceAuthService::class),
    );
});
$container->set(\FormLogic\Services\AokieCompanionAdmissionSigner::class, function () {
    return \FormLogic\Services\AokieCompanionAdmissionSigner::fromEnvironment();
});
$container->set(\FormLogic\Services\AokieCompanionDeviceService::class, function (Container $c) {
    return new \FormLogic\Services\AokieCompanionDeviceService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\AccessGateService::class)
    );
});
$container->set(\FormLogic\Services\AokieCompanionPushService::class, function (Container $c) {
    return new \FormLogic\Services\AokieCompanionPushService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\AokieCompanionController::class, function (Container $c) {
    return new \FormLogic\Controllers\AokieCompanionController(
        $c->get(\FormLogic\Services\McpTokenService::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AokieCompanionDeviceService::class),
        $c->get(\FormLogic\Services\AokieCompanionAdmissionSigner::class),
        $c->get(\FormLogic\Services\SigningService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\AokieCompanionPushService::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\ResponseService::class),
    );
});
$container->set(\FormLogic\Services\AokieCompanionRelayService::class, function (Container $c) {
    return new \FormLogic\Services\AokieCompanionRelayService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\AokieCompanionRelayController::class, function (Container $c) {
    return new \FormLogic\Controllers\AokieCompanionRelayController(
        $c->get(\FormLogic\Services\AokieCompanionAdmissionSigner::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AokieCompanionRelayService::class),
        $c->get(\FormLogic\Services\AokieCompanionDeviceService::class),
    );
});

// Billing: pay-as-you-go cloud months via PayPal (one-time captures, no subscription).
$container->set(\FormLogic\Services\PayPalService::class, function () {
    return new \FormLogic\Services\PayPalService();
});
$container->set(\FormLogic\Controllers\BillingController::class, function (Container $c) {
    return new \FormLogic\Controllers\BillingController(
        $c->get(\FormLogic\Services\PayPalService::class),
        $c->get(MySQLConnection::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class),
        $c->get(\FormLogic\Services\PlanService::class),
        (bool) ($c->get('settings')['cloud']['betaMode'] ?? false),
        $c->get(\FormLogic\Services\PlatformPlansService::class),
        $c->get(\FormLogic\Services\AppWalletService::class)
    );
});

$container->set(ExternalApiController::class, function (Container $c) {
    return new ExternalApiController(
        $c->get(FormService::class),
        $c->get(ResponseService::class),
        $c->get(WebhookService::class),
        $c->get(\FormLogic\Services\EmailService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class),
        $c->get(\FormLogic\Database\MySQLConnection::class)
    );
});

// Register App services
// Plugins, and the passes they issue that apps require (PluginService, AccessGateService).
$container->set(\FormLogic\Services\PluginService::class, function (Container $c) {
    return new \FormLogic\Services\PluginService(
        $c->get(MySQLConnection::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class)
    );
});
$container->set(\FormLogic\Services\AccessGateService::class, function (Container $c) {
    return new \FormLogic\Services\AccessGateService($c->get(MySQLConnection::class), $c->get(\FormLogic\Services\PluginService::class));
});
$container->set(\FormLogic\Controllers\PluginController::class, function (Container $c) {
    return new \FormLogic\Controllers\PluginController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AccessGateService::class),
        $c->get(\FormLogic\Services\PluginService::class),
        $c->get(\FormLogic\Services\AppDomainService::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\CameraCheckService::class)
    );
});
// The camera check plugins use, read by the administrator's OAIY (CameraCheckService).
// Publishing hosted SoftN apps to a public SoftN directory: off until the administrator names one.
$container->set(\FormLogic\Services\SoftnDirectoryService::class, function (Container $c) {
    return new \FormLogic\Services\SoftnDirectoryService($c->get(MySQLConnection::class), $c->get(\FormLogic\Services\AppService::class), $c->get(\FormLogic\Services\NativeAppService::class));
});
$container->set(\FormLogic\Services\CameraCheckSettings::class, function (Container $c) {
    return new \FormLogic\Services\CameraCheckSettings($c->get(\FormLogic\Services\SiteAiDesktopSettings::class));
});
$container->set(\FormLogic\Services\CameraCheckService::class, function (Container $c) {
    return new \FormLogic\Services\CameraCheckService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\CameraCheckSettings::class),
        $c->get(\FormLogic\Services\SiteDesktopAi::class),
        $c->get(\FormLogic\Services\AccessGateService::class),
        $c->get(\FormLogic\Services\PluginService::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class)
    );
});
$container->set(\FormLogic\Controllers\OaiyComputerController::class, function (Container $c) {
    return new \FormLogic\Controllers\OaiyComputerController($c->get(\FormLogic\Services\SiteAiDesktopSettings::class), $c->get(\FormLogic\Services\SiteDesktopAi::class));
});
$container->set(\FormLogic\Controllers\CameraCheckController::class, function (Container $c) {
    return new \FormLogic\Controllers\CameraCheckController(
        $c->get(\FormLogic\Services\CameraCheckService::class),
        $c->get(\FormLogic\Services\CameraCheckSettings::class),
        $c->get(\FormLogic\Services\SiteDesktopAi::class),
        $c->get(AuditService::class)
    );
});
$container->set(\FormLogic\Controllers\NativeAppController::class, function (Container $c) {
    $controller = new \FormLogic\Controllers\NativeAppController(
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\RuntimeEngineService::class),
        $c->get(\FormLogic\Services\PluginService::class),
        $c->get(\FormLogic\Services\AccessGateService::class),
        $c->get(\FormLogic\Services\AppLookService::class),
        $c->get(\FormLogic\Services\NativePhoneVerification::class),
        $c->get(\FormLogic\Services\NativeRecordEventRouter::class),
        $c->get(\FormLogic\Services\AppVisitors::class),
        $c->get(\FormLogic\Services\AppAiService::class),
        $c->get(\FormLogic\Services\AppWalletService::class),
        $c->get(\FormLogic\Services\NativeAppCharges::class),
        $c->get(\FormLogic\Services\NativeAppCalls::class),
        $c->get(\FormLogic\Services\AppListening::class)
    );
    $controller->setFormService($c->get(FormService::class));
    return $controller;
});
// Listening for a hosted app (AppListening): FormLogic's page records the person and the site's
// speech server (AI_SPEECH_BASE_URL) puts it into words, where the app's owner allowed it.
$container->set(\FormLogic\Services\AppListening::class, function (Container $c) {
    return new \FormLogic\Services\AppListening($c->get(\FormLogic\Services\AppAiService::class), $c->get(AIService::class));
});
// Sandboxed per-app file uploads for SoftN and hosted JavaScript apps.
$container->set(\FormLogic\Services\NativeAppUploadsService::class, function (Container $c) {
    return new \FormLogic\Services\NativeAppUploadsService(
        $c->get(MySQLConnection::class)->getConnection(),
        $c->get(\FormLogic\Services\PlanService::class),
    );
});
$container->set(\FormLogic\Controllers\NativeAppUploadsController::class, function (Container $c) {
    return new \FormLogic\Controllers\NativeAppUploadsController(
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\NativeAppUploadsService::class),
    );
});
// App AI, visitors and payments (docs/HOSTED_APPS.md, "App AI, visitors and payments").
$container->set(\FormLogic\Services\AppAiSiteSettings::class, fn () => new \FormLogic\Services\AppAiSiteSettings());
$container->set(\FormLogic\Services\AppVisitors::class, function (Container $c) {
    // The origins a visitor's request may come from: the site's own (as for its sessions), or the
    // app's domain reached directly (SessionOriginPolicy::sameHostOrigin, checked per request).
    $origins = \FormLogic\Support\Environment::nonEmpty('CORS_ALLOWED_ORIGINS') ?? \FormLogic\Support\Environment::nonEmpty('CORS_ORIGIN');
    return new \FormLogic\Services\AppVisitors(
        $c->get(MySQLConnection::class),
        $c->get('settings')['cookie'] ?? [],
        new \FormLogic\Support\SessionOriginPolicy($origins === null ? [] : array_map('trim', explode(',', $origins)))
    );
});
$container->set(\FormLogic\Services\AppAiService::class, function (Container $c) {
    return new \FormLogic\Services\AppAiService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\AppAiSiteSettings::class),
        $c->get(\FormLogic\Services\AppVisitors::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\SiteAiDesktopSettings::class),
        $c->get(AIService::class),
        $c->get(\FormLogic\Services\PlanService::class)
    );
});
$container->set(\FormLogic\Services\NativeRecordEventRouter::class, function (Container $c) {
    $cloudRunner = $c->get(\FormLogic\Services\CloudFlowRunner::class);
    $router = new \FormLogic\Services\NativeRecordEventRouter(
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\AppAiService::class),
        $cloudRunner
    );
    $cloudRunner->setRecordEventRouter($router);
    return $router;
});
// App payments (AppWalletService): visitors' and members' prepaid balances with an app, topped up
// through the site's own PayPal, for administrators' apps only in this version.
$container->set(\FormLogic\Services\AppPaymentsSiteSettings::class, fn () => new \FormLogic\Services\AppPaymentsSiteSettings());
$container->set(\FormLogic\Services\AppWalletService::class, function (Container $c) {
    return new \FormLogic\Services\AppWalletService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\AppPaymentsSiteSettings::class),
        $c->get(\FormLogic\Services\PayPalService::class),
        $c->get(\FormLogic\Services\PlatformPlansService::class),
        $c->get(\FormLogic\Services\AppVisitors::class),
        (bool) ($c->get('settings')['cloud']['betaMode'] ?? false),
        $c->get(\FormLogic\Services\EmailService::class),
        $c->get(LoggerInterface::class)
    );
});
$container->set(\FormLogic\Services\NativeAppCharges::class, fn (Container $c) => new \FormLogic\Services\NativeAppCharges($c->get(\FormLogic\Services\AppWalletService::class)));
$container->set(\FormLogic\Controllers\AppPaymentsController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppPaymentsController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\AppWalletService::class),
        $c->get(\FormLogic\Services\AppPaymentsSiteSettings::class),
        $c->get(AuditService::class)
    );
});
$container->set(\FormLogic\Controllers\AppAiController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppAiController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AppAiService::class),
        $c->get(\FormLogic\Services\AppAiSiteSettings::class),
        $c->get(AuditService::class),
        null,
        $c->get(\FormLogic\Controllers\OaiyComputerController::class)
    );
});
// A hosted app's phone sign-in codes, sent and checked by the plugin that provides them
// (NativePhoneVerification): what each app's owner set for a plugin (PluginAppSettings), and the
// requests the site makes for a plugin within the hosts it was granted (PluginNetwork).
$container->set(\FormLogic\Services\PluginAppSettings::class, function (Container $c) {
    return new \FormLogic\Services\PluginAppSettings($c->get(\FormLogic\Services\NativeAppService::class));
});
$container->set(\FormLogic\Services\PluginNetwork::class, function (Container $c) {
    return new \FormLogic\Services\PluginNetwork($c->get(\FormLogic\Services\NativeAppService::class));
});
$container->set(\FormLogic\Services\NativePhoneVerification::class, function (Container $c) {
    $native = $c->get(\FormLogic\Services\NativeAppService::class);
    $plugins = $c->get(\FormLogic\Services\PluginService::class);
    $settings = $c->get(\FormLogic\Services\PluginAppSettings::class);
    return new \FormLogic\Services\NativePhoneVerification($native, $plugins, $settings, $c->get(\FormLogic\Services\PluginNetwork::class),
        // The one place that moves what apps kept before sign-in codes were a plugin's.
        new \FormLogic\Services\LegacyPhoneVerification($native, $plugins, $settings));
});

// A hosted SoftN app's icon, share image and loading colours (AppLookService), and the page a link
// preview is given for it (AppLookController).
$container->set(\FormLogic\Services\AppLookService::class, function (Container $c) {
    return new \FormLogic\Services\AppLookService($c->get(\FormLogic\Services\NativeAppService::class));
});
$container->set(\FormLogic\Services\SoftnSeoService::class, function (Container $c) {
    return new \FormLogic\Services\SoftnSeoService(
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\AppLookService::class),
    );
});
$container->set(\FormLogic\Controllers\AppLookController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppLookController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AppLookService::class),
        $c->get(\FormLogic\Services\AppDomainService::class),
        $c->get(\FormLogic\Services\SoftnSeoService::class),
    );
});

$container->set(AppService::class, function (Container $c) {
    return new AppService(
        $c->get(MySQLConnection::class),
        $c->get(FormService::class)
    );
});

$container->set(AppUserService::class, function (Container $c) {
    $users = new AppUserService(
        $c->get(MySQLConnection::class)
    );
    // An app's age gate holds for every permission, whatever path asks (AccessGateService::admitsMember).
    $users->useAccessGate($c->get(\FormLogic\Services\AccessGateService::class));
    return $users;
});

// Validates/sanitizes saved report definitions against an app (used on every reports save path).
$container->set(\FormLogic\Services\AppReportService::class, function (Container $c) {
    return new \FormLogic\Services\AppReportService(
        $c->get(AppService::class),
        $c->get(FormService::class)
    );
});

$container->set(AppResponseService::class, function (Container $c) {
    return new AppResponseService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(ResponseService::class),
        $c->get(FormLogicRuntime::class),
        $c->get(FormService::class)
    );
});

// Register App controllers
$container->set(AppController::class, function (Container $c) {
    $controller = new AppController(
        $c->get(AppService::class),
        $c->get(LoggerInterface::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\AppReportService::class),
        $c->get(\FormLogic\Services\TrashService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\AppLookService::class)
    );
    $controller->setFormSqliteDatabase($c->get(\FormLogic\Services\FormSqliteDatabaseService::class));
    return $controller;
});

$container->set(\FormLogic\Services\AppDataExportService::class, function (Container $c) use ($settings) {
    return new \FormLogic\Services\AppDataExportService(
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(FormService::class),
        $c->get(\FormLogic\Services\AppService::class),
        $settings['settings']['uploads']['storagePath'] ?? __DIR__ . '/../storage/uploads',
        $c->get(LoggerInterface::class)
    );
});
$container->set(\FormLogic\Controllers\AppDataExportController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppDataExportController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AppDataExportService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class)
    );
});

$container->set(AppUserController::class, function (Container $c) {
    return new AppUserController(
        $c->get(AppUserService::class),
        $c->get(AppService::class),
        $c->get(AuditService::class),
        $c->get(\FormLogic\Services\EmailService::class),
        // What the invitation mail limits count with (EmailService); without it every invitation is sent.
        $c->get(\FormLogic\Services\RateLimiter::class)
    );
});

// Custom domains: owner-gated CRUD + the public host→launch resolver.
$container->set(\FormLogic\Services\AppDomainService::class, function (Container $c) {
    return new \FormLogic\Services\AppDomainService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\AppDomainController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppDomainController(
        $c->get(\FormLogic\Services\AppDomainService::class),
        $c->get(AppService::class),
        $c->get(LoggerInterface::class)
    );
});

// FormLogic Flows: flow library + bindings + run log + desktop-connection registry.
$container->set(\FormLogic\Services\FlowService::class, function (Container $c) {
    return new \FormLogic\Services\FlowService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\FlowController::class, function (Container $c) {
    return new \FormLogic\Controllers\FlowController(
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        // Deleting an OAuth-linked desktop connection revokes its scoped flk_ key.
        $c->get(ApiKeyService::class),
        // Recycle bin: flow deletes snapshot first.
        $c->get(\FormLogic\Services\TrashService::class)
    );
});
// Remote command relay: web member → paired desktop runtime (connector commands).
$container->set(\FormLogic\Services\DesktopCommandService::class, function (Container $c) {
    return new \FormLogic\Services\DesktopCommandService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\ConnectorCommandController::class, function (Container $c) {
    return new \FormLogic\Controllers\ConnectorCommandController(
        $c->get(\FormLogic\Services\DesktopCommandService::class),
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Database\MySQLConnection::class),
        $c->get(\FormLogic\Services\Packages\ServiceAuthorizationService::class)
    );
});
// E2E AI relay (docs/SITE_AI_CHAT_DESKTOP_TUNNEL_PLAN.md Phase 1): sealed AI requests
// web members enqueue for their linked desktop; single-flight FIFO per target.
$container->set(\FormLogic\Services\DesktopAiRelayService::class, function (Container $c) {
    return new \FormLogic\Services\DesktopAiRelayService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\DesktopAiRelayController::class, function (Container $c) {
    return new \FormLogic\Controllers\DesktopAiRelayController(
        $c->get(\FormLogic\Services\DesktopAiRelayService::class),
        $c->get(\FormLogic\Services\DesktopCommandService::class)
    );
});
// Flow execution location (plan Phase 5 section 5.7): the E2E desktop flow lane — sealed
// runs web members enqueue for their linked desktop; single-flight FIFO per target.
$container->set(\FormLogic\Services\DesktopFlowRelayService::class, function (Container $c) {
    return new \FormLogic\Services\DesktopFlowRelayService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\DesktopFlowRelayController::class, function (Container $c) {
    return new \FormLogic\Controllers\DesktopFlowRelayController(
        $c->get(\FormLogic\Services\DesktopFlowRelayService::class),
        $c->get(\FormLogic\Services\DesktopCommandService::class),
        $c->get(\FormLogic\Services\FlowService::class)
    );
});
// Cloud flow runner (plan section 5.7): the bounded server-side flow executor for
// execution_location='cloud' — credit-metered; llm_chat also meters ai_messages.
$container->set(\FormLogic\Services\CloudFlowRunner::class, function (Container $c) {
    $appUrl = rtrim((string) ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/');
    if ($appUrl === '') {
        $appUrl = rtrim((string) ($_ENV['CORS_ORIGIN'] ?? getenv('CORS_ORIGIN') ?: ''), '/');
    }
    return new \FormLogic\Services\CloudFlowRunner(
        $c->get(MySQLConnection::class),
        $c->get(ResponseService::class),
        $c->get(AIService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\DesktopCommandService::class),
        $appUrl,
        null,
        \FormLogic\Services\CloudFlowRunner::MAX_WALL_CLOCK_SECONDS,
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class)
    );
});
// Run dispatcher (plan section 5.7): POST /api/flows/{id}/run honors execution_location.
$container->set(\FormLogic\Controllers\FlowRunController::class, function (Container $c) {
    // Ensure CloudFlowRunner <-> NativeRecordEventRouter bidirectional link is wired.
    $c->get(\FormLogic\Services\NativeRecordEventRouter::class);
    return new \FormLogic\Controllers\FlowRunController(
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\CloudFlowRunner::class),
        $c->get(\FormLogic\Controllers\DesktopFlowRelayController::class)
    );
});
// External API-key invocation of SoftN / container app backends and programmatic flow runs.
$container->set(\FormLogic\Controllers\ExternalAppApiController::class, function (Container $c) {
    return new \FormLogic\Controllers\ExternalAppApiController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\NativeAppService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\CloudFlowRunner::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\NativeRecordEventRouter::class),
        $c->get(\FormLogic\Services\NativeAppCalls::class),
        $c->get(\FormLogic\Services\RateLimiter::class),
        $c->get(MySQLConnection::class)
    );
});
// Flow compilation (RUN-301 first slice, ADR-010): server-authoritative lowering of
// contributed nodes to canonical IR — read-only diagnostics/locks preview.
$container->set(\FormLogic\Controllers\FlowCompileController::class, function (Container $c) {
    return new \FormLogic\Controllers\FlowCompileController(
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\Packages\PackageV2InstallService::class),
        $c->get(\FormLogic\Services\Packages\ServiceBindingService::class)
    );
});
// Per-user AI preferences (plan Phase 2): AI source + desktop provider/model + tool mode.
$container->set(\FormLogic\Services\UserAiSettingsService::class, function (Container $c) {
    return new \FormLogic\Services\UserAiSettingsService($c->get(MySQLConnection::class));
});
// Chat tools (plan Phase 6 section 5.4): the shared build/read tool handlers extracted from
// McpController — MCP delegates to the same service, so the two surfaces can never drift.
$container->set(\FormLogic\Services\ChatToolsService::class, function (Container $c) {
    return new \FormLogic\Services\ChatToolsService(
        $c->get(FormService::class),
        $c->get(AppService::class),
        $c->get(ResponseService::class),
        $c->get(\FormLogic\Services\AppReportService::class),
        $c->get(\FormLogic\Services\PlanService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\TrashService::class),
        // Blueprints (diagrams): list/get/propose ride the shared handlers, and
        // materialize_blueprint turns a diagram into a real app (canvas-identical).
        // These were MISSING here — the chat surface's blueprint tools refused with
        // 'unavailable in this context' despite being in the catalog.
        $c->get(\FormLogic\Services\BlueprintService::class),
        $c->get(\FormLogic\Services\BlueprintMaterializeService::class),
        $c->get(\FormLogic\Services\HostedAppService::class),
        $c->get(\FormLogic\Services\AppCompositionService::class),
        $c->get(\FormLogic\Services\PackService::class),
        $c->get(\FormLogic\Services\AppUserService::class),
        engines: $c->get(\FormLogic\Services\RuntimeEngineService::class),
        // A record the chat adds or corrects in a SoftN app runs the automations bound to its table.
        recordEvents: $c->get(\FormLogic\Services\NativeRecordEventRouter::class)
    );
});
// Chat tool grants (plan Phase 6 section 6): per-turn hashed tokens bound to user + desktop
// instance + the ai:chat-tools scope; the desktop presents them to the execute route.
$container->set(\FormLogic\Services\ChatToolGrantService::class, function (Container $c) {
    return new \FormLogic\Services\ChatToolGrantService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\ChatToolsController::class, function (Container $c) {
    return new \FormLogic\Controllers\ChatToolsController(
        $c->get(\FormLogic\Services\ChatToolGrantService::class),
        $c->get(\FormLogic\Services\ChatToolsService::class),
        $c->get(\FormLogic\Services\DesktopCommandService::class),
        $c->get(ApiKeyService::class),
        $c->get(AuditService::class),
        $c->get(LoggerInterface::class),
        $c->get(\FormLogic\Services\UserAiSettingsService::class)
    );
});
// Desktop ops relay (plan Phase 3 section 5.3): account-scoped service/plugin lifecycle
// commands enqueued under the reserved connector id 'desktop'.
$container->set(\FormLogic\Controllers\DesktopOpsController::class, function (Container $c) {
    return new \FormLogic\Controllers\DesktopOpsController(
        $c->get(\FormLogic\Services\DesktopCommandService::class)
    );
});
// Typed service.invoke for pack-owned sandboxed screens (plan §8.3, APP-503):
// server-registered read-only operations only, never a generic passthrough.
$container->set(\FormLogic\Controllers\ServiceInvokeController::class, function (Container $c) {
    return new \FormLogic\Controllers\ServiceInvokeController(
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(\FormLogic\Services\AokieCompanionDeviceService::class),
        $c->get(AuditService::class)
    );
});
// Flow KV storage: small persistent key/value state for flows (owner + runtime surfaces).
$container->set(\FormLogic\Services\FlowKvService::class, function (Container $c) {
    return new \FormLogic\Services\FlowKvService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\FlowKvController::class, function (Container $c) {
    return new \FormLogic\Controllers\FlowKvController(
        $c->get(\FormLogic\Services\FlowKvService::class),
        $c->get(AppService::class),
        $c->get(AppUserService::class)
    );
});

// Signed manifests + package signing (shared Ed25519/HMAC signer).
$container->set(\FormLogic\Services\SigningService::class, function (Container $c) {
    return new \FormLogic\Services\SigningService($c->get(MySQLConnection::class));
});
$container->set(\FormLogic\Controllers\AppManifestController::class, function (Container $c) {
    return new \FormLogic\Controllers\AppManifestController(
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\SigningService::class),
        $c->get(\FormLogic\Services\AppDomainService::class)
    );
});

$container->set(AppPublicController::class, function (Container $c) {
    return new AppPublicController(
        $c->get(AppService::class),
        $c->get(AppUserService::class),
        $c->get(AppResponseService::class),
        $c->get(FormService::class),
        $c->get(ResponseService::class),
        $c->get(MySQLConnection::class),
        $c->get(SQLiteConnection::class),
        $c->get(\FormLogic\Services\AppDomainService::class),
        $c->get(\FormLogic\Services\RateLimiter::class),
        $c->get(\FormLogic\Services\AccessGateService::class),
        $c->get(\FormLogic\Services\AppLookService::class)
    );
});

// Form-scoped report execution (section-screen widget dashboards outside the app runtime).
$container->set(\FormLogic\Controllers\FormReportController::class, function (Container $c) {
    return new \FormLogic\Controllers\FormReportController(
        $c->get(FormService::class),
        $c->get(SQLiteConnection::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\AppReportService::class),
        $c->get(MySQLConnection::class)
    );
});

// Diagram materialisation (explicit factory so PlanService is always injected alongside required services).
$container->set(\FormLogic\Services\BlueprintMaterializeService::class, function (Container $c) {
    return new \FormLogic\Services\BlueprintMaterializeService(
        $c->get(MySQLConnection::class),
        $c->get(\FormLogic\Services\BlueprintService::class),
        $c->get(FormService::class),
        $c->get(AppService::class),
        $c->get(\FormLogic\Services\FlowService::class),
        $c->get(AppUserService::class),
        $c->get(\FormLogic\Services\PlanService::class)
    );
});

// Workers must use the same install dependencies and permissions as the web entry point.
if (PHP_SAPI === 'cli' && defined('FORMLOGIC_SUITE_WORKER')) return $container;

// Create app
$app = SlimBridge::create($container);

// Add body parsing middleware
$app->addBodyParsingMiddleware();

// Add error middleware with JSON error handler
$errorMiddleware = $app->addErrorMiddleware(
    $settings['settings']['displayErrorDetails'],
    $settings['settings']['logErrors'],
    $settings['settings']['logErrorDetails']
);

// Custom JSON error handler
$errorHandler = $errorMiddleware->getDefaultErrorHandler();
$appLogger = $container->get(LoggerInterface::class);
$errorMiddleware->setDefaultErrorHandler(function (
    \Psr\Http\Message\ServerRequestInterface $request,
    \Throwable $exception,
    bool $displayErrorDetails,
    bool $logErrors,
    bool $logErrorDetails
) use ($app, $appLogger) {
    // Log unhandled exceptions through Monolog. Routine routing errors (404/405
    // and other 4xx HttpExceptions) are logged at info WITHOUT a stack trace, so
    // bot/scanner traffic to nonexistent paths can't flood the error log with
    // multi-KB traces; genuine 5xx faults keep the full trace for debugging.
    if ($logErrors) {
        $httpCode = $exception instanceof \Slim\Exception\HttpException ? (int) $exception->getCode() : 0;
        if ($httpCode >= 400 && $httpCode < 500) {
            $appLogger->info('HTTP client error: ' . $exception->getMessage(), [
                'exception' => get_class($exception),
                'status' => $httpCode,
                'uri' => (string) $request->getUri(),
                'method' => $request->getMethod(),
            ]);
        } else {
            $appLogger->error('Unhandled exception: ' . $exception->getMessage(), [
                'exception' => get_class($exception),
                'file' => $exception->getFile() . ':' . $exception->getLine(),
                'uri' => (string) $request->getUri(),
                'method' => $request->getMethod(),
                // Trace goes to the server log only — never to the HTTP response.
                'trace' => $exception->getTraceAsString(),
            ]);
        }
    }
    // The catch-all OPTIONS route matches every path, so a path nothing answers arrives as a 405.
    // With "Internal Server Error" on it, a mistyped or removed route read as a crash.
    $nothingHere = $exception instanceof \Slim\Exception\HttpNotFoundException
        || ($exception instanceof \Slim\Exception\HttpMethodNotAllowedException && $exception->getAllowedMethods() === ['OPTIONS']);
    $payload = [
        'error' => true,
        'message' => $nothingHere ? 'There is nothing at this address.'
            : ($exception instanceof \Slim\Exception\HttpMethodNotAllowedException ? 'This address does not take that method.'
            : ($displayErrorDetails ? $exception->getMessage() : 'Internal Server Error')),
    ];
    if ($nothingHere) {
        $payload['code'] = 'route_not_found';
    }

    $response = $app->getResponseFactory()->createResponse();
    $response->getBody()->write(json_encode($payload));

    $statusCode = 500;
    if ($exception instanceof \Slim\Exception\HttpException) {
        $statusCode = $exception->getCode() ?: 500;
        // Slim's HttpException uses getCode() for HTTP status, but it might be 0
        // HttpNotFoundException, HttpMethodNotAllowedException, etc. set the code properly
        // For extra safety, also check if there's a getStatusCode method
        if (method_exists($exception, 'getStatusCode')) {
            $statusCode = $exception->getStatusCode();
        }
    }
    if ($nothingHere) {
        $statusCode = 404;
    }

    return $response
        ->withStatus($statusCode)
        ->withHeader('Content-Type', 'application/json');
});

// Auth cookie name used by CSRF and Auth middleware
$cookieName = $settings['settings']['cookie']['name'] ?? 'formlogic_auth';

// Secret used to bind CSRF tokens to the auth session (HMAC). Derived from the
// JWT secret so it's stable and needs no extra config. Must match the value the
// AuthController uses when issuing the CSRF cookie.
$csrfSecret = CsrfMiddleware::secretForJwt((string) ($settings['settings']['jwt']['secret'] ?? ''));

// Session creation requires explicit exact frontend origins. Do not turn the
// development CORS default into implicit credential-minting permission. Like
// CorsMiddleware, a configured multi-origin list takes precedence over single
// origin configuration. Wildcard/malformed lists fail closed for sessions.
$sessionOriginConfig = \FormLogic\Support\Environment::nonEmpty('CORS_ALLOWED_ORIGINS')
    ?? \FormLogic\Support\Environment::nonEmpty('CORS_ORIGIN');
$sessionOrigins = $sessionOriginConfig === null ? [] : array_map('trim', explode(',', $sessionOriginConfig));

// The live app of a connected domain. Only a domain's code exchange, and the session it opens,
// ever run this query.
$connectedApp = static fn (string $host): ?array => $container->get(\FormLogic\Services\AppDomainService::class)->resolveAppSlugByHost($host);

// Add CSRF middleware (validates tokens on state-changing requests).
$app->add(new CsrfMiddleware($settings['settings']['cookie']['csrfName'], 'X-CSRF-Token', $cookieName, $csrfSecret, $sessionOrigins,
    static function (string $host) use ($connectedApp): ?array {
        $app = $connectedApp($host);
        return $app === null ? null : ['appId' => $app['id'], 'host' => $host];
    },
    $settings['settings']['isProduction'] ?? true,
    static fn (string $host): bool => $container->get(\FormLogic\Services\AppDomainService::class)->provenByAnOwner($host)
));

// Make the shared public "Demo" account read-only on the server (its visitors' data lives in their
// browser via the client overlay, or inside an HMAC-verified ephemeral SoftN sandbox SQLite copy).
$app->add(new \FormLogic\Middleware\DemoReadOnlyMiddleware(
    $container->get(AuthService::class),
    \FormLogic\Support\Environment::get('DEMO_EMAIL', 'demo@formlogic.local'),
    $cookieName
));

// Live Demo Sandbox SQLite bridge (runs BEFORE DemoReadOnlyMiddleware in Slim's LIFO stack):
// when a visitor opens a Demo Form App linked to a companion SoftN App and sends their HMAC-signed
// X-Demo-Sandbox-Token, route NativeAppService reads/writes/reports for that request straight into
// the visitor's own isolated ephemeral sandbox SQLite copy so both apps share live data!
$app->add(function (\Psr\Http\Message\ServerRequestInterface $request, \Psr\Http\Server\RequestHandlerInterface $handler) use ($container) {
    \FormLogic\Services\NativeAppService::clearSandboxRootOverrides();
    $token = trim($request->getHeaderLine('X-Demo-Sandbox-Token'));
    $path = $request->getUri()->getPath();
    try {
        if ($token !== '' && preg_match('#^/api/app/([^/]+)(?:/|$)#', $path, $m) === 1) {
            $slug = rawurldecode($m[1]);
            try {
                $appService = $container->get(AppService::class);
                $appRow = $appService->getAppBySlug($slug);
                if (is_array($appRow)) {
                    $demoEmail = \FormLogic\Support\Environment::get('DEMO_EMAIL', 'demo@formlogic.local');
                    $demoOwnerStmt = $container->get(MySQLConnection::class)->getConnection()->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
                    $demoOwnerStmt->execute(['email' => $demoEmail]);
                    $demoOwnerId = $demoOwnerStmt->fetchColumn();
                    $appSettings = is_array($appRow['settings'] ?? null) ? $appRow['settings'] : [];
                    $packSlug = is_string($appSettings['companionSoftnPackSlug'] ?? null)
                        ? trim((string) $appSettings['companionSoftnPackSlug'])
                        : '';
                    $linkedSoftnId = is_string($appSettings['linkedSoftnAppId'] ?? null)
                        ? trim((string) $appSettings['linkedSoftnAppId'])
                        : '';
                    if (is_string($demoOwnerId) && $demoOwnerId !== '' && (string) ($appRow['ownerId'] ?? '') === $demoOwnerId && $packSlug !== '' && $linkedSoftnId !== '') {
                        $sandbox = $container->get(\FormLogic\Services\MarketplaceSandboxService::class);
                        $catalogRow = $container->get(PackCatalogService::class)->getCatalogBySlug($packSlug);
                        if (!is_array($catalogRow) || empty($catalogRow['demo_app_id'])) {
                            $softnCat = new \FormLogic\Services\SoftnPackCatalog();
                            $meta = $softnCat->getMeta($packSlug);
                            if (is_array($meta) && is_string($meta['_archivePath'] ?? null) && is_file((string) $meta['_archivePath'])) {
                                $demoAppId = $sandbox->ensureBundledDemoInstalled($packSlug, (string) $meta['_archivePath'], (string) ($meta['shortName'] ?? $packSlug), \FormLogic\Services\McpOAuthService::publicOrigin($request));
                                $catalogRow = [
                                    'slug' => $packSlug,
                                    'demo_enabled' => 1,
                                    'demo_app_id' => $demoAppId,
                                ];
                            }
                        }
                        if (is_array($catalogRow)) {
                            $sandboxDir = $sandbox->resolveVerifiedSandboxDir($catalogRow, $token);
                            if ($sandboxDir !== null) {
                                \FormLogic\Services\NativeAppService::setSandboxRootOverride($linkedSoftnId, $sandboxDir);
                                $request = $request
                                    ->withAttribute('demoSandboxVerified', true)
                                    ->withAttribute('demoSandboxAppId', $linkedSoftnId);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Invalid/expired token falls back gracefully to normal read-only demo behavior
            }
        }
        return $handler->handle($request);
    } finally {
        \FormLogic\Services\NativeAppService::clearSandboxRootOverrides();
    }
});

// Maintenance mode (admin panel): while the FILE flag (storage/maintenance.json)
// is on, every API route 503s except the health/auth/admin allowlist and any
// request bearing a valid platform-admin token. Added BEFORE CorsMiddleware so
// CORS stays outermost and even 503s carry CORS headers.
$app->add(new \FormLogic\Middleware\MaintenanceMiddleware(
    $container->get(\FormLogic\Services\MaintenanceService::class),
    $container->get(AuthService::class),
    $cookieName
));

// Add CORS middleware with allowlist support
$corsSettings = $settings['settings']['cors'];
$corsMiddleware = new CorsMiddleware(
    $corsSettings['origin'],
    $corsSettings['allowedOrigins'] ?? null
);
// SSE routes that take over the connection (echo + exit) bypass the PSR response
// pipeline — they re-emit the allowlisted CORS headers through this shared instance.
CorsMiddleware::setActive($corsMiddleware);
$app->add($corsMiddleware);

// Add security headers middleware
$app->add(new SecurityHeadersMiddleware($settings['settings']['isProduction'] ?? false));

$appDomainSessions = new \FormLogic\Support\AppDomainSession(
    $connectedApp,
    static fn (string $id): bool => $container->get(\FormLogic\Services\AppDomainSignInService::class)->isLive($id),
    static fn (string $appId, string $formId): bool => $container->get(\FormLogic\Services\AppService::class)->formBelongsToApp($appId, $formId)
);

// The unauthenticated default is deliberately small. Exact routes may opt into a
// larger content-type-specific cap; authenticated policies verify a bearer/cookie
// token before the stream is consumed. Handler-level file/pack limits still apply.
$uploadMax = $settings['settings']['uploads']['maxFileSize'] ?? (10 * 1024 * 1024);
$packMax = $settings['settings']['packs']['maxZipSize'] ?? (50 * 1024 * 1024);
$backupMax = $settings['settings']['backups']['maxZipSize'] ?? (200 * 1024 * 1024);
$multipart = ['multipart/form-data'];
$app->add(new BodySizeLimitMiddleware(
    2 * 1024 * 1024,
    [
        // Native projects include base64 media; the service separately caps decoded content at
        // NativeAppService::MAX_PROJECT_BYTES (64 MB), which base64 makes about 86 MB of JSON.
        ['path' => '#^/api/apps/[a-zA-Z0-9_-]+/native$#', 'method' => 'PUT', 'maxBytes' => 96 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => true],
        // An app's database brought from where it ran before (NativeAppController, operation import).
        ['path' => '#^/api/apps/[a-zA-Z0-9_-]+/native/import$#', 'method' => 'POST', 'maxBytes' => $backupMax + (1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        // A request from an app's page: a photo upload route takes up to 5.6 MB (SoftN's limit), which
        // the controller holds each route to (NativeAppService::visitorRequest); any other, 2 MB as before.
        ['path' => '#^/api/app/[^/]+/native/request$#', 'method' => 'POST', 'maxBytes' => 6 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => false],
        // A recording FormLogic's page made for an app, to be put into words (NativeAppController::listen):
        // a WAV of a minute at most in base64, which the service holds to 2.2 MB decoded (AppListening).
        ['path' => '#^/api/app/[^/]+/native/listen$#', 'method' => 'POST', 'maxBytes' => 3 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => false],
        // Sandboxed per-app uploads (up to 25 MB decoded; 36 MB covers multipart or base64 JSON envelope).
        ['path' => '#^/api/apps/[a-zA-Z0-9_-]+/native/uploads$#', 'method' => 'POST', 'maxBytes' => 36 * 1024 * 1024, 'contentTypes' => array_merge($multipart, ['application/json']), 'auth' => true],
        ['path' => '#^/api/app/[^/]+/native/uploads$#', 'method' => 'POST', 'maxBytes' => 36 * 1024 * 1024, 'contentTypes' => array_merge($multipart, ['application/json']), 'auth' => false],

        ['path' => '#^/api/account/backup/import$#', 'maxBytes' => $backupMax + (16 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        ['path' => '#^/api/v1/data-node/restores$#', 'maxBytes' => $backupMax + (16 * 1024 * 1024), 'contentTypes' => ['application/zip'], 'auth' => true, 'apiKey' => true],
        ['path' => '#^/api/admin/upgrade/upload$#', 'maxBytes' => $backupMax + (16 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        ['path' => '#^/api/(application-packages/import|packs/catalog/upload|packs/catalog/publish-softn)$#', 'maxBytes' => $packMax + (4 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        ['path' => '#^/api/packs/catalog/publish-softn$#', 'maxBytes' => 16 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => true],
        // SAFE-001: describe also accepts a multipart .formlogic archive (pre-install review of a
        // binary archive), so it needs the same cap as the archive import lane.
        ['path' => '#^/api/packs/describe$#', 'maxBytes' => $packMax + (4 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        ['path' => '#^/api/packs/(import|describe)$#', 'maxBytes' => 8 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => true],
        // ADR-010 archive lane: propose also accepts a multipart .formlogic upload (entry-path
        // contributions), so it needs the archive cap. Listed BEFORE the JSON rule — first match wins.
        ['path' => '#^/api/packages/install-plans$#', 'maxBytes' => $packMax + (4 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        // PKG-106: install-plan propose carries the whole v2 aggregate (same cap as /packs/import).
        ['path' => '#^/api/packages/install-plans$#', 'maxBytes' => 8 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => true],
        ['path' => '#^/api/ai/generate-form-from-file$#', 'maxBytes' => $uploadMax + (2 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        ['path' => '#^/api/app/[^/]+/forms/[^/]+/upload$#', 'maxBytes' => $uploadMax + (2 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => true],
        ['path' => '#^/api/forms(?:/[^/]+)?$#', 'method' => 'POST', 'maxBytes' => 4 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => true],
        ['path' => '#^/api/forms(?:/[^/]+)?$#', 'method' => 'PUT', 'maxBytes' => 4 * 1024 * 1024, 'contentTypes' => ['application/json'], 'auth' => true],
        ['path' => '#^/api/forms/[^/]+/upload$#', 'maxBytes' => $uploadMax + (2 * 1024 * 1024), 'contentTypes' => $multipart, 'auth' => false],
    ],
    $container->get(AuthService::class),
    $cookieName,
    $appDomainSessions,
    $container->get(ApiKeyService::class)
));

// A native project's upload holds several copies of itself while it is read, checked and written
// (a game's art and sound run to tens of megabytes). PHP is asked for room before the body is read
// (NativeAppService::raiseMemoryFor), and an upload the host will not make room for is refused here,
// saying what to change, rather than dying half-way through. Added after the size limit, so it runs first.
$app->add(function ($request, $handler) {
    if (strtoupper($request->getMethod()) === 'PUT' && preg_match('#^/api/apps/[a-zA-Z0-9_-]+/native$#', $request->getUri()->getPath())) {
        $length = (int) $request->getHeaderLine('Content-Length');
        // A body over the route's limit is the size limit's to refuse, with its own message. One sent
        // in chunks says no length: room is asked for the largest the route takes, and the size limit counts it.
        if ($length <= 0 && $request->getHeaderLine('Transfer-Encoding') !== '') \FormLogic\Services\NativeAppService::raiseMemoryFor(96 * 1024 * 1024);
        if ($length > 8 * 1024 * 1024 && $length <= 96 * 1024 * 1024 && !\FormLogic\Services\NativeAppService::raiseMemoryFor($length)) {
            $response = new \Slim\Psr7\Response(413);
            $response->getBody()->write(json_encode(['error' => true, 'code' => 'memory_limit', 'message' => \FormLogic\Services\NativeAppService::memoryRefusal($length)]));
            return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
        }
    }
    return $handler->handle($request);
});
// Public MCP-OAuth endpoints (RFC 9728/8414 discovery + token + register) must be readable from ANY
// origin (Access-Control-Allow-Origin: *) — browser-based MCP clients fetch them cross-origin and
// they carry no cookie auth (bearer/PKCE only, so a wildcard is safe). Added AFTER the global
// CorsMiddleware so it runs OUTERMOST: it answers OPTIONS itself and force-overrides the allowlist
// header on responses. The consent endpoints (authorize-info/approve) are NOT here — they stay under
// the same-origin cookie+CSRF regime like every other authed route.
$oauthPublicPaths = [
    '/.well-known/oauth-protected-resource',
    '/.well-known/oauth-protected-resource/api/mcp',
    '/.well-known/oauth-authorization-server',
    '/.well-known/openid-configuration',
    '/api/oauth/token',
    '/api/oauth/register',
    '/api/oauth/device',
    '/api/oauth/device/token',
    '/api/mcp',
    '/api/mcp/public',
];
$app->add(function ($request, $handler) use ($oauthPublicPaths) {
    $reqPath = $request->getUri()->getPath();
    $isMarketplaceSandbox = preg_match('#^/api/packs/catalog/[^/]+/demo/(?:ui-event|request|reset|frame(?:/.*)?)$#', $reqPath) === 1;
    $isPublicMcpOrWellKnown = in_array($reqPath, $oauthPublicPaths, true)
        || preg_match('#^/api/mcp/forms/[^/]+$#', $reqPath) === 1
        || str_starts_with($reqPath, '/.well-known/oauth-authorization-server/');
    if (!$isPublicMcpOrWellKnown && !$isMarketplaceSandbox) {
        return $handler->handle($request);
    }
    $response = strtoupper($request->getMethod()) === 'OPTIONS'
        ? new \Slim\Psr7\Response(204)
        : $handler->handle($request);
    return $response
        ->withHeader('Access-Control-Allow-Origin', '*')
        ->withHeader('Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS')
        ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, Accept, Origin, X-Requested-With, MCP-Protocol-Version, Mcp-Session-Id, Last-Event-ID, X-CSRF-Token, Idempotency-Key')
        ->withHeader('Access-Control-Expose-Headers', 'WWW-Authenticate, Mcp-Session-Id, MCP-Protocol-Version, X-FormLogic-Release, X-FormLogic-Chat-Tools')
        ->withHeader('Access-Control-Max-Age', '3600')
        ->withoutHeader('Access-Control-Allow-Credentials'); // '*' + credentials is an invalid CORS combo
});

// Outside maintenance mode, so a tab left open across an update learns of it from the 503s too.
$app->add(new \FormLogic\Middleware\ReleaseHeaderMiddleware(\FormLogic\Services\UpgradeService::defaultApiRoot() . '/VERSION'));

// Added last, so outermost: it sees every answer, and keeps the headers those above have set.
$app->add(new \FormLogic\Middleware\SqlErrorGuardMiddleware($appLogger));

// Outside that one, because it has to measure the answer as it will be sent.
$app->add(new \FormLogic\Middleware\AfterResponseMiddleware());

// Create auth middleware instances (reusing $appDomainSessions built above for BodySizeLimitMiddleware)
$authRequired = new AuthMiddleware($container->get(AuthService::class), false, $cookieName, $appDomainSessions);
$authOptional = new AuthMiddleware($container->get(AuthService::class), true, $cookieName, $appDomainSessions);
// An app's age gate, on every route that names an app by slug (RouteGateWiringTest holds this file to it).
$appAccessGate = new \FormLogic\Middleware\AppAccessGateMiddleware(
    $container->get(AppService::class),
    $container->get(\FormLogic\Services\AccessGateService::class),
    $authOptional
);

// Routes
$app->options('/{routes:.+}', function ($request, $response) use ($container) {
    $path = $request->getUri()->getPath();
    if (preg_match('#^/api/(?:v1|public)/apps/([^/]+)/(?:invoke|routes(?:/|$))#', $path, $m) === 1) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->preflight($request, $response, ['appId' => rawurldecode($m[1])]);
    }
    return $response;
});

// Health check. Also advertises public-beta mode so the SPA (signup/landing/billing) can show the
// "free during beta" messaging pre-auth — this is the endpoint useBetaMode() reads.
$app->get('/api/health', function ($request, $response) use ($container) {
    $settings = $container->get('settings');
    // Whether transactional email can actually be sent. When false, the SPA points users to the
    // support address for manual password-reset / account help instead of "we emailed you a link".
    $emailConfigured = false;
    try {
        $emailConfigured = $container->get(\FormLogic\Services\EmailService::class)->isConfigured();
    } catch (\Throwable $e) {
        // Never let a mailer misconfig break the health probe.
    }
    // Maintenance flags ride the pre-auth config channel so the SPA + embedded
    // forms can show the admin's message. FILE-based — no MySQL dependency here.
    $maintenance = $container->get(\FormLogic\Services\MaintenanceService::class)->status();
    $response->getBody()->write(json_encode([
        'status' => 'ok',
        'timestamp' => date('c'),
        'plans' => array_replace($container->get(\FormLogic\Services\PlatformPlansService::class)->status(), ['paymentsEnabled' => !(bool) ($settings['cloud']['betaMode'] ?? false) && $container->get(\FormLogic\Services\PlatformPlansService::class)->status()['paymentsEnabled']]),
        'betaMode' => (bool) ($settings['cloud']['betaMode'] ?? false),
        'demoEnabled' => AuthController::demoEnabled(),
        // E2EE Private Forms beta flag (plan D9) — the SPA shows/hides the feature on this.
        'privateForms' => (bool) ($settings['cloud']['privateForms'] ?? false),
        // Encrypted data nodes flag (docs/FORMLOGIC_DATA_NODES.md §7).
        'dataNodes' => (bool) ($settings['cloud']['dataNodes'] ?? false),
        // Application Package v2 extensions (ADR-010 / REL-705 kill switch; default on).
        'applicationPackagesV2' => \FormLogic\Services\Packages\PackagesFeature::v2Enabled(),
        'emailConfigured' => $emailConfigured,
        'supportEmail' => (string) ($settings['supportEmail'] ?? 'hello@formlogic.com'),
        'maintenanceMode' => $maintenance['enabled'],
        'maintenanceMessage' => $maintenance['enabled'] ? $maintenance['message'] : null,
    ]));
    return $response->withHeader('Content-Type', 'application/json');
});

// Public runtime-safe ZIPP Runtime Extension configuration for sandboxed SoftN container frames
// (reports whether `/extensions/catalogue.json` is installed plus any public Ed25519 entitlement
// envelope; never exposes private keys, internal paths, or admin notes).
$app->get('/api/runtime-extensions/config', function ($request, $response) {
    $installer = new \FormLogic\Services\ZippExtensionInstallerService();
    $response->getBody()->write((string) json_encode($installer->runtimeConfig()));
    return $response
        ->withHeader('Content-Type', 'application/json')
        ->withHeader('Cache-Control', 'no-store');
});

// Deep diagnostics ("Doctor") — platform admins only. Infrastructure internals (filesystem
// paths, worker staleness, store drift, billing config) are operator concerns; the Doctor
// page now lives inside the admin panel. AdminGateMiddleware also subsumes the old
// demo-session refusal (the shared demo account can never be a platform admin).
$adminGate = new \FormLogic\Middleware\AdminGateMiddleware($container->get(AuthService::class), AuthService::adminMfaRequired());
$container->set(\FormLogic\Controllers\HealthController::class, function (Container $c) {
    // DocumentConverter's constructor can throw on a misconfigured temp dir; the Doctor
    // endpoint must degrade gracefully, so pass null on failure (deep() rebuilds defensively).
    $docs = null;
    try { $docs = $c->get(DocumentConverter::class); } catch (\Throwable $e) { $docs = null; }
    return new \FormLogic\Controllers\HealthController(
        $c->get(MySQLConnection::class),
        $c->get('settings'),
        $c->get(\FormLogic\Services\PayPalService::class),
        $docs
    );
});
$app->get('/api/health/deep', function ($request, $response) use ($container) {
    $response = $container->get(\FormLogic\Controllers\HealthController::class)->deep($request, $response);
    // Client addresses (TRUSTED_PROXIES / TRUSTED_PROXY_HEADER): a value that cannot be used is
    // read as unset rather than failing requests, so this report is where the operator learns of
    // it. Never critical, so the status and its HTTP code stand as the controller computed them.
    $report = json_decode((string) $response->getBody(), true);
    if (is_array($report) && is_array($report['checks'] ?? null)) {
        $report['checks']['client_addresses'] = \FormLogic\Helpers\IpResolver::healthCheck();
        $response = $response->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream((string) json_encode($report, JSON_PRETTY_PRINT)));
    }
    return $response;
})->add($adminGate)->add($authRequired);

// Broadcast notices for signed-in dashboards: the SPA polls this (cheap, indexed)
// and toasts anything it hasn't shown yet. Admins compose them in /api/admin/notices.
$app->get('/api/notices', function ($request, $response) use ($container) {
    $response->getBody()->write((string) json_encode([
        'notices' => $container->get(\FormLogic\Services\AdminService::class)->activeNotices(),
    ]));
    return $response->withHeader('Content-Type', 'application/json');
})->add($authRequired);

// ── Admin panel (platform administrators only) ─────────────────────────────────
// Gate order (Slim route middleware is LIFO — last add() runs first): AuthMiddleware
// authenticates and sets the user attribute, THEN AdminGateMiddleware requires the
// platform-admin flag ($adminGate is constructed above, next to /api/health/deep).
// Everything here is audited as admin.*; none of it returns user response DATA
// (structure + counts only).
$adminRateLimiter = new RateLimitMiddleware($container->get(\FormLogic\Services\RateLimiter::class), 240, 60, 'admin_api', true);
// The one admin route that verifies the acting admin's OWN password (MFA reset
// step-up) is a password oracle for a hijacked admin tab; 240/min was ~240
// guesses a minute. Same 10/min, per user, fail-closed posture as /api/auth/me.
$adminStepUpRateLimiter = new RateLimitMiddleware($container->get(\FormLogic\Services\RateLimiter::class), 10, 60, 'admin_step_up', true, true);
// Route args helper (same as $getArgs below, which is defined later in the file).
// NOTE: route closures here MUST name their params $request/$response — the DI
// bridge injects by parameter name, so e.g. fn ($rq, $rs) fails to invoke.
$adminArgs = function ($request) {
    return \Slim\Routing\RouteContext::fromRequest($request)->getRoute()->getArguments();
};
$adminConfirmation = new \FormLogic\Middleware\AdminConfirmationMiddleware($container->get(AuthService::class));
$adminWritesConfirmed = new \FormLogic\Middleware\AdminConfirmationMiddleware($container->get(AuthService::class), true);
// The administrator's test of the site's AI (App AI's setup checklist): 20 an hour, per administrator.
$adminAppAiTestLimiter = new RateLimitMiddleware($container->get(\FormLogic\Services\RateLimiter::class), 20, 3600, 'admin_app_ai_tests', true, true);
$app->group('/api/admin', function (RouteCollectorProxy $group) use ($container, $adminArgs, $adminStepUpRateLimiter, $adminConfirmation, $adminAppAiTestLimiter) {
    $ctrl = fn () => $container->get(\FormLogic\Controllers\AdminController::class);

    // Proves who the administrator is, for every write below and for acting as an account.
    $group->post('/confirm', function ($request, $response) use ($ctrl) {
        return $ctrl()->confirm($request, $response);
    })->add($adminStepUpRateLimiter);

    $group->get('/overview', function ($request, $response) use ($ctrl) {
        return $ctrl()->overview($request, $response);
    });
    $group->get('/users', function ($request, $response) use ($ctrl) {
        return $ctrl()->listUsers($request, $response);
    });
    $group->get('/audit', function ($request, $response) use ($ctrl) {
        return $ctrl()->auditLog($request, $response);
    });
    $group->get('/users/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->getUser($request, $response, $adminArgs($request));
    });
    $group->post('/users/{id}/admin', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->setAdmin($request, $response, $adminArgs($request));
    });
    // Lockout recovery: reset a user's two-factor auth (secret + recovery codes
    // + remembered browsers wiped) so they can sign in and re-enroll. Audited.
    $group->post('/users/{id}/mfa/reset', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->resetMfa($request, $response, $adminArgs($request));
    })->add($adminStepUpRateLimiter);
    // Code trust: whether this account's apps may run on the host-JavaScript engine. Same
    // step-up + limiter as the MFA reset — it is the other password oracle in this group.
    $group->post('/users/{id}/code-trust', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->setCodeTrust($request, $response, $adminArgs($request));
    })->add($adminStepUpRateLimiter);
    // Account tools (support operations, all audited): set/generate a password
    // (sessions revoked), change the email, view the payment ledger, toggle
    // complimentary access, and — heavily gated — erase the whole account.
    $group->post('/users/{id}/password', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->resetPassword($request, $response, $adminArgs($request));
    });
    $group->put('/users/{id}/email', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->updateEmail($request, $response, $adminArgs($request));
    });
    $group->post('/users/{id}/sign-out', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->signOutUser($request, $response, $adminArgs($request));
    });
    $group->get('/users/{id}/payments', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->listPayments($request, $response, $adminArgs($request));
    });
    $group->post('/users/{id}/complimentary', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->setComplimentary($request, $response, $adminArgs($request));
    });
    $group->post('/users/{id}/delete', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->deleteUser($request, $response, $adminArgs($request));
    });
    // Structure-only backup manifest: the user's schema + per-form sqlite/uploads
    // PATHS and sizes — never record data (the admin panel lists, it never exports).
    $group->get('/users/{id}/backup-manifest', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->backupManifest($request, $response, $adminArgs($request));
    });

    // Scheduled nightly backups: list the retained days, run a pass on demand,
    // and restore ONE account from a day's zip (new copies — never overwrites).
    $group->get('/backups', function ($request, $response) use ($ctrl) {
        return $ctrl()->listScheduledBackups($request, $response);
    });
    $group->post('/backups/run', function ($request, $response) use ($ctrl) {
        return $ctrl()->runScheduledBackup($request, $response);
    });
    $group->post('/backups/restore', function ($request, $response) use ($ctrl) {
        return $ctrl()->restoreScheduledBackup($request, $response);
    });

    // Structure views + on-behalf-of-the-owner structural edits.
    // These show what the acting mirror shows, so they ask for what it asks for.
    $group->get('/forms/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->getFormStructure($request, $response, $adminArgs($request));
    })->add($adminConfirmation);
    $group->put('/forms/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->updateForm($request, $response, $adminArgs($request));
    });
    $group->get('/apps/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->getAppStructure($request, $response, $adminArgs($request));
    })->add($adminConfirmation);
    $group->put('/apps/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->updateApp($request, $response, $adminArgs($request));
    });
    $group->get('/flows/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->getFlowStructure($request, $response, $adminArgs($request));
    })->add($adminConfirmation);
    $group->put('/flows/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->updateFlow($request, $response, $adminArgs($request));
    });

    // Maintenance window + global session boot + broadcast notices.
    $group->get('/maintenance', function ($request, $response) use ($ctrl) {
        return $ctrl()->getMaintenance($request, $response);
    });
    $group->put('/maintenance', function ($request, $response) use ($ctrl) {
        return $ctrl()->setMaintenance($request, $response);
    });
    $group->post('/boot-sessions', function ($request, $response) use ($ctrl) {
        return $ctrl()->bootSessions($request, $response);
    });
    $group->get('/notices', function ($request, $response) use ($ctrl) {
        return $ctrl()->listNotices($request, $response);
    });
    $group->post('/notices', function ($request, $response) use ($ctrl) {
        return $ctrl()->createNotice($request, $response);
    });
    $group->delete('/notices/{id}', function ($request, $response) use ($ctrl, $adminArgs) {
        return $ctrl()->revokeNotice($request, $response, $adminArgs($request));
    });

    // Plan allowances (Site AI + cloud credits): list/update the per-plan monthly caps
    // (plan Phase 2; updates audited as admin.allowance_update).
    $group->get('/plans', function ($request, $response) use ($ctrl) { return $ctrl()->getPlans($request, $response); });
    $group->put('/plans', function ($request, $response) use ($ctrl) { return $ctrl()->putPlans($request, $response); });
    // The site's AI on this administrator's OAIY (SiteDesktopAi; audited as admin.site_ai_desktop).
    $group->get('/site-ai-desktop', function ($request, $response) use ($ctrl) { return $ctrl()->getSiteAiDesktop($request, $response); });
    $group->put('/site-ai-desktop', function ($request, $response) use ($ctrl) { return $ctrl()->putSiteAiDesktop($request, $response); });
    $group->delete('/site-ai-desktop', function ($request, $response) use ($ctrl) { return $ctrl()->deleteSiteAiDesktop($request, $response); });
    // Site client-engine policy: the default engine and the engines owners may choose from
    // (audited as admin.engine_policy_update, which commits with the policy or not at all).
    $group->get('/engine-policy', function ($request, $response) use ($ctrl) { return $ctrl()->getEnginePolicy($request, $response); });
    $group->put('/engine-policy', function ($request, $response) use ($ctrl) { return $ctrl()->putEnginePolicy($request, $response); });

    // Proprietary ZIPP Runtime Extensions installer & commercial licences
    // (LicenseRef-ZIPP-Runtime-Proprietary v1.1; Website Live Pty Ltd ABN 71 656 677 280).
    $licCtrl = fn () => new \FormLogic\Controllers\ZippExtensionLicenseController(
        new \FormLogic\Services\ZippExtensionLicenseService(),
        $container->get(AuditService::class),
        $container->get(LoggerInterface::class),
    );
    $group->get('/runtime-extensions', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->extensionsStatus($request, $response);
    });
    $group->post('/runtime-extensions/install', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->installExtensions($request, $response);
    });
    $group->post('/runtime-extensions/remove', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->removeExtensions($request, $response);
    });
    $group->put('/runtime-extensions/settings', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->updateExtensionSettings($request, $response);
    });
    $group->get('/runtime-licenses', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->overview($request, $response);
    });
    $group->post('/runtime-licenses', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->issue($request, $response);
    });
    $group->post('/runtime-licenses/verify', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->verify($request, $response);
    });
    $group->post('/runtime-licenses/acceptances', function ($request, $response) use ($licCtrl) {
        return $licCtrl()->recordAcceptance($request, $response);
    });
    $group->post('/runtime-licenses/{id}/revoke', function ($request, $response) use ($licCtrl, $adminArgs) {
        return $licCtrl()->revoke($request, $response, $adminArgs($request));
    });
    $group->post('/runtime-licenses/{id}/reinstate', function ($request, $response) use ($licCtrl, $adminArgs) {
        return $licCtrl()->reinstate($request, $response, $adminArgs($request));
    });
    $group->get('/allowances', function ($request, $response) use ($ctrl) {
        return $ctrl()->listAllowances($request, $response);
    });
    $group->put('/allowances', function ($request, $response) use ($ctrl) {
        return $ctrl()->putAllowance($request, $response);
    });

    // In-place upgrades: upload → validate/stage → apply (auto DB export + code
    // snapshot + maintenance window) → rollback / restore-db from the backup.
    $group->get('/upgrade/status', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeStatus($request, $response);
    });
    $group->get('/upgrade/latest', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeLatest($request, $response);
    });
    $group->post('/upgrade/download', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeDownload($request, $response);
    });
    $group->post('/upgrade/upload', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeUpload($request, $response);
    });
    $group->post('/upgrade/apply', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeApply($request, $response);
    });
    $group->post('/upgrade/rollback', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeRollback($request, $response);
    });
    $group->post('/upgrade/restore-db', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeRestoreDb($request, $response);
    });
    $group->post('/upgrade/export-db', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeExportDb($request, $response);
    });
    $group->delete('/upgrade/package', function ($request, $response) use ($ctrl) {
        return $ctrl()->upgradeDiscard($request, $response);
    });

    // Plugins (PluginService): install one that ships with FormLogic, turn it on or off, remove it.
    $plugins = fn () => $container->get(\FormLogic\Controllers\PluginController::class);
    $group->get('/plugins', function ($request, $response) use ($plugins) {
        return $plugins()->adminList($request, $response);
    });
    $group->post('/plugins/{plugin:[a-z0-9][a-z0-9.-]{2,63}}/install', function ($request, $response) use ($plugins, $adminArgs) {
        return $plugins()->adminInstall($request, $response, $adminArgs($request));
    });
    $group->post('/plugins/{plugin:[a-z0-9][a-z0-9.-]{2,63}}/update', function ($request, $response) use ($plugins, $adminArgs) {
        return $plugins()->adminUpdatePlugin($request, $response, $adminArgs($request));
    });
    // An administrator's own plugin: read what it asks first, then install it (or its new version).
    $group->post('/plugin-uploads/inspect', function ($request, $response) use ($plugins) {
        return $plugins()->adminInspect($request, $response);
    });
    $group->post('/plugin-uploads', function ($request, $response) use ($plugins) {
        return $plugins()->adminUpload($request, $response);
    });
    $group->put('/plugins/{plugin:[a-z0-9][a-z0-9.-]{2,63}}/settings', function ($request, $response) use ($plugins, $adminArgs) {
        return $plugins()->adminSettings($request, $response, $adminArgs($request));
    });
    $group->put('/plugins/{plugin:[a-z0-9][a-z0-9.-]{2,63}}', function ($request, $response) use ($plugins, $adminArgs) {
        return $plugins()->adminUpdate($request, $response, $adminArgs($request));
    });
    $group->delete('/plugins/{plugin:[a-z0-9][a-z0-9.-]{2,63}}', function ($request, $response) use ($plugins, $adminArgs) {
        return $plugins()->adminRemove($request, $response, $adminArgs($request));
    });
    // The camera check's setup (CameraCheckController): which OAIY computer, provider and model read the pictures.
    $cameraChecks = fn () => $container->get(\FormLogic\Controllers\CameraCheckController::class);
    $group->get('/camera-check', function ($request, $response) use ($cameraChecks) {
        return $cameraChecks()->adminGet($request, $response);
    });
    // What one of the administrator's OAIY computers offers, asked of it now (OaiyComputerController).
    $group->get('/oaiy/providers', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\OaiyComputerController::class)->providers($request, $response);
    });
    $group->get('/oaiy/models', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\OaiyComputerController::class)->models($request, $response);
    });
    $group->put('/camera-check', function ($request, $response) use ($cameraChecks) {
        return $cameraChecks()->adminPut($request, $response);
    });
    $group->delete('/camera-check', function ($request, $response) use ($cameraChecks) {
        return $cameraChecks()->adminDelete($request, $response);
    });
    // Publishing hosted SoftN apps to a public SoftN directory: which one, or none (SoftnDirectoryController).
    $softnDirectory = fn () => $container->get(\FormLogic\Controllers\SoftnDirectoryController::class);
    $group->get('/softn-directory', function ($request, $response) use ($softnDirectory) {
        return $softnDirectory()->adminGet($request, $response);
    });
    $group->put('/softn-directory', function ($request, $response) use ($softnDirectory) {
        return $softnDirectory()->adminPut($request, $response);
    });
    $group->post('/camera-check/probe', function ($request, $response) use ($cameraChecks) {
        return $cameraChecks()->adminProbe($request, $response);
    });
    $group->post('/camera-check/trial', function ($request, $response) use ($cameraChecks) {
        return $cameraChecks()->adminTrial($request, $response);
    });
    // AI for apps (AppAiController): whether apps may use the site's AI, its models and limits, every
    // app's use of it, and a stop for one app.
    $appAi = fn () => $container->get(\FormLogic\Controllers\AppAiController::class);
    $group->get('/app-ai', function ($request, $response) use ($appAi) {
        return $appAi()->adminGet($request, $response);
    });
    $group->put('/app-ai', function ($request, $response) use ($appAi) {
        return $appAi()->adminPut($request, $response);
    });
    $group->put('/app-ai/apps/{id}', function ($request, $response) use ($appAi, $adminArgs) {
        return $appAi()->adminBlock($request, $response, $adminArgs($request));
    });
    // The setup checklist's test: a real small job on the site's AI, so it has a small budget of its
    // own, as an owner's test has.
    $group->post('/app-ai/test', function ($request, $response) use ($appAi) {
        return $appAi()->adminTest($request, $response);
    })->add($adminAppAiTestLimiter);
    $group->get('/app-ai/test/{job:[a-f0-9]{32}}', function ($request, $response) use ($appAi, $adminArgs) {
        return $appAi()->adminTestResult($request, $response, $adminArgs($request));
    });
    // App payments (AppPaymentsController): the switch, the top-ups offered and the limits; the latest
    // top-ups with PayPal's ids; a correction to one wallet, on its ledger.
    $appPayments = fn () => $container->get(\FormLogic\Controllers\AppPaymentsController::class);
    $group->get('/app-payments', function ($request, $response) use ($appPayments) {
        return $appPayments()->adminGet($request, $response);
    });
    $group->put('/app-payments', function ($request, $response) use ($appPayments) {
        return $appPayments()->adminPut($request, $response);
    });
    $group->post('/app-payments/wallets/{id:[a-f0-9]{32}}/adjust', function ($request, $response) use ($appPayments, $adminArgs) {
        return $appPayments()->adminAdjust($request, $response, $adminArgs($request));
    });
})->add(new \FormLogic\Middleware\PluginAccountGuardMiddleware($container->get(AppService::class)))
  ->add($adminWritesConfirmed)->add($adminRateLimiter)->add($adminGate)->add($authRequired);

// ── Admin acting-as mirror (platform administrators only) ──────────────────────
// Owner-parity management of ANOTHER user's apps/forms/flows through the SAME
// owner controllers: AdminActAsMiddleware resolves {ownerId}, refuses mutations
// on the shared demo account, swaps the effective user to the owner (so every
// owner-path check/validator/quota binds unchanged), and audits every mutation
// as admin.on_behalf. The route ALLOWLIST lives in AdminActingAsRoutes — record
// data endpoints are deliberately absent (structure + counters only), and
// flow-run payloads are redacted to metadata. LIFO order: authRequired →
// adminGate → adminRateLimiter (keys on the ADMIN, pre-swap) → adminActAs.
// $cloudWriteGate is deliberately NOT attached: an admin fixing a broken app
// must not be blocked by the owner's lapsed cloud plan (fully audited instead).
$adminActAs = new \FormLogic\Middleware\AdminActAsMiddleware(
    $container->get(AuthService::class),
    $container->get(AuditService::class),
    $container->get(\FormLogic\Services\AdminSupportActivity::class)
);
$app->group('/api/admin/users/{ownerId}', function (RouteCollectorProxy $group) use ($container) {
    \FormLogic\Http\AdminActingAsRoutes::register($group, $container);
})->add($adminActAs)->add($adminConfirmation)->add($adminRateLimiter)->add($adminGate)->add($authRequired);

// Landing hero headlines (public, no auth): the landing page displays the first valid entry.
// Content lives in resources/landing-hero.json so copy edits never need a frontend build. Slides
// are validated to PLAIN STRINGS (the frontend renders text nodes, never HTML) and capped; a
// missing/broken file falls back to the shipped default headline.
$app->get('/api/landing/hero', function ($request, $response) {
    $default = ['intervalMs' => 6000, 'slides' => [['pre' => 'Turn forms into ', 'em' => 'business apps.', 'post' => '']]];
    $payload = $default;
    $file = dirname(__DIR__) . '/resources/landing-hero.json';
    if (is_file($file)) {
        $raw = json_decode((string) file_get_contents($file), true);
        if (is_array($raw)) {
            $slides = [];
            foreach ((array) ($raw['slides'] ?? []) as $s) {
                if (!is_array($s)) { continue; }
                $clean = [];
                foreach (['pre', 'em', 'post'] as $k) {
                    $v = $s[$k] ?? '';
                    $clean[$k] = is_string($v) ? mb_substr($v, 0, 140) : '';
                }
                if (trim($clean['pre'] . $clean['em'] . $clean['post']) === '') { continue; }
                $slides[] = $clean;
                if (count($slides) >= 12) { break; }
            }
            if ($slides !== []) {
                $interval = (int) ($raw['intervalMs'] ?? 6000);
                $payload = ['intervalMs' => max(2500, min($interval ?: 6000, 20000)), 'slides' => $slides];
            }
        }
    }
    $response->getBody()->write((string) json_encode($payload));
    return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'public, max-age=300');
});

// Auth routes (public, rate limited)
// Shared persistent rate-limit store so every limit below holds across requests
// and worker processes (not just within a single PHP process).
$rateLimiter = new \FormLogic\Services\RateLimiter($container->get(MySQLConnection::class)->getConnection());

// Split from the old single shared 'auth' bucket: register/login and forgot/reset-password
// used to share one 10/60s IP counter, so a user who fumbled login a few times could find
// their password-reset attempt already throttled by budget login spent. Two independent
// buckets (distinct keyPrefixes) fix that while keeping the same IP-keyed 10/60s strictness.
// AUTH_LOGIN_RATE_LIMIT raises the per-IP login/register budget for environments where
// one address stands for many clients — the e2e suite logs in dozens of times a minute
// from a single runner and was tripping this fail-closed limiter mid-run. Production
// leaves it unset (10/min).
$authLoginLimit = max(1, min(10000, (int) ((getenv('AUTH_LOGIN_RATE_LIMIT') ?: ($_ENV['AUTH_LOGIN_RATE_LIMIT'] ?? 0)) ?: 10)));
$authRateLimiter = new RateLimitMiddleware($rateLimiter, $authLoginLimit, 60, 'auth_login', false, true); // fail closed: login is high-risk (RATE-001)
$app->group('/api/auth', function (RouteCollectorProxy $group) {
    $group->post('/register', [AuthController::class, 'register']);
    $group->post('/login', [AuthController::class, 'login']);
    $group->post('/app-domain/exchange', [AuthController::class, 'appDomainExchange']);
})->add($authRateLimiter);

$passwordResetRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'auth_password_reset', false, true); // fail closed (RATE-001)
$app->group('/api/auth', function (RouteCollectorProxy $group) {
    $group->post('/forgot-password', [AuthController::class, 'forgotPassword']);
    $group->post('/reset-password', [AuthController::class, 'resetPassword']);
})->add($passwordResetRateLimiter);

// Auth routes (protected)
$app->group('/api/auth', function (RouteCollectorProxy $group) {
    $group->get('/me', [AuthController::class, 'me']);
    $group->get('/me/export', [AuthController::class, 'exportData']);
    $group->post('/logout', [AuthController::class, 'logout']);
    $group->get('/support-access', [AuthController::class, 'supportAccess']);
    $group->put('/support-access', [AuthController::class, 'setSupportAccess']);
})->add($authRequired);

// PUT/DELETE /me both re-verify the caller's real password via password_verify() with a
// clean success/failure oracle - anyone holding a live session (stolen cookie, unattended
// device, XSS that can fire authenticated fetches) could otherwise brute-force the real
// password with zero throttling. Deliberately NOT applied to GET /me (hit on every page
// load), GET /me/export, or POST /logout. Keyed by user (not IP) so an attacker holding one
// stolen session can't bypass it by rotating IPs.
$accountMutationRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'auth_me_mutation', true, true); // fail closed: password-oracle mutations (RATE-001)
$app->group('/api/auth', function (RouteCollectorProxy $group) {
    $group->put('/me', [AuthController::class, 'updateProfile']);
    $group->delete('/me', [AuthController::class, 'deleteAccount']);
    $group->post('/app-domain/code', [AuthController::class, 'appDomainCode']);
})->add($accountMutationRateLimiter)->add($authRequired);

// MFA challenge completion (public — it FINISHES a login, so no session yet; the
// pending token proves the password step). Tightly rate-limited per IP: 6-digit
// codes must never be brute-forceable, and the pending token dies after 5 min.
// Listed in CsrfMiddleware's cookie-setting routes (JSON content-type guard).
$mfaVerifyRateLimiter = new RateLimitMiddleware($rateLimiter, 15, 300, 'auth_mfa_verify', false, true); // fail closed: 6-digit codes (RATE-001)
$app->post('/api/auth/mfa/verify', [AuthController::class, 'mfaVerify'])->add($mfaVerifyRateLimiter);

// MFA management (protected; demo-blocked in the controller). Enrollment,
// recovery codes and trusted-browser revocation are sensitive-account
// mutations — same user-keyed throttle as PUT/DELETE /me.
$app->group('/api/auth/mfa', function (RouteCollectorProxy $group) {
    $group->get('', [AuthController::class, 'mfaStatus']);
    $group->post('/setup', [AuthController::class, 'mfaSetup']);
    $group->post('/enable', [AuthController::class, 'mfaEnable']);
    $group->post('/disable', [AuthController::class, 'mfaDisable']);
    $group->post('/recovery-codes', [AuthController::class, 'mfaRegenerateRecoveryCodes']);
    $group->delete('/trusted-browsers/{id}', [AuthController::class, 'mfaRevokeTrustedBrowser']);
})->add($accountMutationRateLimiter)->add($authRequired);

// Public no-signup demo: start a shared "Demo" session (mints a cookie, no password)
// and list the demoable apps for the landing page. Rate-limited to deter abuse.
$demoRateLimiter = new RateLimitMiddleware($rateLimiter, 20, 60, 'demo');
$app->post('/api/demo/start', [AuthController::class, 'demoStart'])->add($demoRateLimiter);
$app->get('/api/demo/apps', [AuthController::class, 'demoApps']);
$app->get('/api/demo/forms', [AuthController::class, 'demoForms']);

// AI routes - status is public, everything else requires auth
$app->get('/api/ai/status', function ($request, $response) use ($container) {
    return $container->get(AIController::class)->status($request, $response);
});

// AI endpoints are expensive (paid OpenAI calls + document-conversion subprocesses),
// so they get a strict PER-USER rate limit on top of auth. The file-conversion
// route shells out to libreoffice/gs/pdftoppm and is throttled harder.
// keyByUser is safe here because $authRequired runs first and sets userId.
$aiRateLimiter = new RateLimitMiddleware($rateLimiter, 15, 60, 'ai', true);
$aiFileRateLimiter = new RateLimitMiddleware($rateLimiter, 5, 60, 'ai_file', true);
// Hosted chat rides its own 30/min per-user budget (plan section 7) — chattier than the generators.
// The route takes an flk_ key too (the controller authenticates it, so no middleware sets userId):
// given the key service, the limiter counts a valid key against its owner's account like a session.
$aiChatRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'ai_chat', true, false, $container->get(ApiKeyService::class));

// Protected AI routes (require authentication to prevent abuse)
// Cloud entitlement gate (audit FL-003/C-10): ONE policy — content-creating writes
// (POST/PUT/PATCH) require an ACTIVE cloud account; reads, exports and DELETEs always
// pass; no-op unless CLOUD_PLAN_ENFORCED. Applied to every cloud write surface below.
$cloudWriteGate = new \FormLogic\Middleware\CloudWriteGateMiddleware($container->get(\FormLogic\Services\PlanService::class));

// ── Account backup (owner-only; NEVER admin-actable) ───────────────────────────
// The export zip CONTAINS record data (per-form SQLite + uploads), so these
// endpoints must never gain an /api/admin mirror; the SPA's acting mode
// default-denies /account/* too. Expensive endpoints → tight per-user limit.
// NOTE: route closures MUST name their params $request/$response (PHP-DI
// injects by parameter name).
$backupRateLimiter = new RateLimitMiddleware($rateLimiter, 3, 60, 'account_backup', true);
$app->get('/api/account/backup/export', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AccountBackupController::class)->export($request, $response);
})->add($backupRateLimiter)->add($authRequired);
$app->post('/api/account/backup/export', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AccountBackupController::class)->export($request, $response);
})->add($backupRateLimiter)->add($authRequired);
$app->post('/api/account/backup/import', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AccountBackupController::class)->import($request, $response);
})->add($cloudWriteGate)->add($backupRateLimiter)->add($authRequired);

// ── Recycle bin (owner; also mirrored for acting admins via AdminActingAsRoutes,
// which returns names/counts only — snapshot CONTENTS are never downloadable).
// Restore re-imports a snapshot (expensive) → its own tight per-user limit.
$trashRestoreRateLimiter = new RateLimitMiddleware($rateLimiter, 5, 60, 'trash_restore', true);
$app->get('/api/trash', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\TrashController::class)->index($request, $response);
})->add($authRequired);
$app->post('/api/trash/{id}/restore', function ($request, $response) use ($container) {
    $args = \Slim\Routing\RouteContext::fromRequest($request)->getRoute()->getArguments();
    return $container->get(\FormLogic\Controllers\TrashController::class)->restore($request, $response, $args);
})->add($trashRestoreRateLimiter)->add($authRequired);
$app->delete('/api/trash/{id}', function ($request, $response) use ($container) {
    $args = \Slim\Routing\RouteContext::fromRequest($request)->getRoute()->getArguments();
    return $container->get(\FormLogic\Controllers\TrashController::class)->purge($request, $response, $args);
})->add($authRequired);

$app->group('/api/ai', function (RouteCollectorProxy $group) use ($container, $aiFileRateLimiter) {
    // Form generation from text prompt
    $group->post('/generate-form', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->generateForm($request, $response);
    });

    // Form generation from file upload (PDF, Word, image) — extra-throttled (subprocesses)
    $group->post('/generate-form-from-file', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->generateFormFromFile($request, $response);
    })->add($aiFileRateLimiter);

    // Script generation
    $group->post('/generate-script', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->generateScript($request, $response);
    });

    // Script improvement
    $group->post('/improve-script', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->improveScript($request, $response);
    });

    // App plan generation (AI App Builder) — turns a prompt into a multi-form app plan.
    $group->post('/generate-app-plan', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->generateAppPlan($request, $response);
    });

    // Custom screen generation — a sandboxed HTML/CSS/JS UI over a form, targeting the FormLogic SDK.
    $group->post('/generate-screen', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->generateScreen($request, $response);
    });
})->add($cloudWriteGate)->add($aiRateLimiter)->add($authRequired);

// Hosted Site AI chat + per-user AI preferences (plan Phase 2). Deliberately OUTSIDE the
// /api/ai group: that group carries $cloudWriteGate, while hosted inference is gated by the
// plan allowance (typed ai_allowance_exceeded) — and a lapsed account must still be able to
// switch its AI source to 'desktop', so preferences stay ungated as well. The chat route is
// authOptional: a session JWT wins, otherwise the controller authenticates a scoped flk_ key
// itself (plan §5.6 — the desktop flow runner calls this route, metered to the owner).
$app->post('/api/ai/chat', function ($request, $response) use ($container) {
    return $container->get(AIController::class)->chat($request, $response);
})->add($aiChatRateLimiter)->add($authOptional);
$app->get('/api/ai/preferences', function ($request, $response) use ($container) {
    return $container->get(AIController::class)->getPreferences($request, $response);
})->add($authRequired);
$app->put('/api/ai/preferences', function ($request, $response) use ($container) {
    return $container->get(AIController::class)->putPreferences($request, $response);
})->add($authRequired);

// Chat tool grants + catalog + execute (plan Phase 6 section 5.4). The grant mint is
// session-authed (demo -> 403 in the controller); the catalog serves BOTH the browser
// (session) and the desktop chat agent (flk_ carrying ai:relay, connector:relay
// grandfathered -- checked in the controller like /api/ai/chat); execute is flk_-ONLY
// (ApiKeyMiddleware authenticates, the controller does the either-scope check like
// preferencesV1, then verifies the per-turn grant + instance binding and runs the tool
// as the GRANTING user, audited).
$chatToolsRateLimiter = new RateLimitMiddleware($rateLimiter, 60, 60, 'chat_tools', true);
$chatToolsExecuteAuth = new ApiKeyMiddleware($container->get(ApiKeyService::class), [], $rateLimiter);
$app->post('/api/ai/chat-tool-grant', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ChatToolsController::class)->mintGrant($request, $response);
})->add($chatToolsRateLimiter)->add($authRequired);
$app->get('/api/ai/chat-tools/catalog', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ChatToolsController::class)->catalog($request, $response);
})->add($authOptional);
$app->post('/api/ai/chat-tools/execute', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ChatToolsController::class)->execute($request, $response);
})->add($chatToolsExecuteAuth);
$app->post('/api/ai/chat-tools/custom', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ChatToolsController::class)->executeCustom($request, $response);
})->add($chatToolsRateLimiter)->add($authRequired);

// Helper function to get route args
$getArgs = function ($request) {
    $routeContext = \Slim\Routing\RouteContext::fromRequest($request);
    return $routeContext->getRoute()->getArguments();
};

// Rate limiter for form creation/duplication (20 per minute per IP)
$formMutationRateLimiter = new RateLimitMiddleware($rateLimiter, 20, 60, 'form_mutation');

// Blocks content-creating writes when the owning account's cloud access has lapsed
// (no-op unless CLOUD_PLAN_ENFORCED=true). Reads/exports/deletes always pass.
// (gate defined above the /api/ai group — audit FL-003/C-10 coverage widening)

// Form routes (protected for management)
$app->group('/api/forms', function (RouteCollectorProxy $group) use ($container, $getArgs, $formMutationRateLimiter) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(FormController::class)->index($request, $response);
    });
    $group->post('', function ($request, $response) use ($container) {
        return $container->get(FormController::class)->create($request, $response);
    })->add($formMutationRateLimiter);
    $group->get('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->show($request, $response, $getArgs($request));
    });
    $group->put('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->update($request, $response, $getArgs($request));
    });
    $group->delete('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->delete($request, $response, $getArgs($request));
    });
    $group->post('/{id}/duplicate', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->duplicate($request, $response, $getArgs($request));
    })->add($formMutationRateLimiter);
})->add($cloudWriteGate)->add($authRequired);  // Require authentication for form management; block writes when cloud lapsed

// Webhook routes (protected - require authentication + form ownership)
$app->group('/api/forms/{id}/webhooks', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(WebhookController::class)->listWebhooks($request, $response, $getArgs($request));
    });
    $group->post('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(WebhookController::class)->createWebhook($request, $response, $getArgs($request));
    });
    $group->put('/{webhookId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(WebhookController::class)->updateWebhook($request, $response, $getArgs($request));
    });
    $group->delete('/{webhookId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(WebhookController::class)->deleteWebhook($request, $response, $getArgs($request));
    });
    $group->get('/{webhookId}/deliveries', function ($request, $response) use ($container, $getArgs) {
        return $container->get(WebhookController::class)->getDeliveries($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// Form flow-bindings (protected — form owner only): bind the owner's WORKSPACE flows to a
// standalone form's events (e.g. 'form.submitted'); rows live in app_flow_bindings with
// app_id NULL. App-attached forms keep using /api/apps/{id}/flow-bindings.
$app->group('/api/forms/{id}/flow-bindings', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listFormBindings($request, $response, $getArgs($request));
    });
    $group->post('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->createFormBinding($request, $response, $getArgs($request));
    });
    $group->put('/{bindingId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->updateFormBinding($request, $response, $getArgs($request));
    });
    $group->delete('/{bindingId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->deleteFormBinding($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// E2EE Private Forms (docs/E2EE_PRIVATE_FORMS_PLAN.md §16-P2/P3).
// Data-node owner routes (docs/FORMLOGIC_DATA_NODES.md §11): node roster/approval and
// the epoch-1 placement baseline. Owner-signed structures verified against the vault key;
// demo + acting-as refused in the controller. Not acting-as mirrored.
$app->get('/api/data-nodes', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DataPlacementController::class)->listNodes($request, $response);
})->add($authRequired);
// Setting the FormLogic Backups plugin up through a linked computer (BackupLinkService). Each start
// is a window on someone's desktop, so these are few to a minute.
$backupLinkStartLimiter = new RateLimitMiddleware($rateLimiter, 6, 60, 'backup_link_start', true, true);
$app->post('/api/data-nodes/backup-link', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\BackupLinkController::class)->start($request, $response);
})->add($backupLinkStartLimiter)->add($authRequired);
$app->get('/api/data-nodes/backup-link/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\BackupLinkController::class)->status($request, $response, $getArgs($request));
})->add($authRequired);
// Connect an OAIY server (DesktopLinkCodeService): a one-time code, made by a signed-in person and
// followed to linked. Few a minute: each is a new key's worth.
$desktopLinkCodeLimiter = new RateLimitMiddleware($rateLimiter, 10, 600, 'desktop_link_codes', true, true);
$app->post('/api/desktop-links/codes', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DesktopLinkController::class)->start($request, $response);
})->add($desktopLinkCodeLimiter)->add($authRequired);
$app->get('/api/desktop-links/codes/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopLinkController::class)->status($request, $response, $getArgs($request));
})->add($authRequired);
// Withdraw a code not used yet (DesktopLinkCodeService::withdraw): the page's Cancel. A code that is
// someone else's is answered as one that does not exist.
$app->delete('/api/desktop-links/codes/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopLinkController::class)->withdraw($request, $response, $getArgs($request));
})->add($authRequired);
$app->post('/api/data-nodes/{id}/approve', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DataPlacementController::class)->approveNode($request, $response, $getArgs($request));
})->add($authRequired);
$app->delete('/api/data-nodes/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DataPlacementController::class)->revokeNode($request, $response, $getArgs($request));
})->add($authRequired);
// Removing the record is a SEPARATE action from revoking authority, and only
// applies once the node is already revoked — see DataNodeService::forget.
$app->delete('/api/data-nodes/{id}/record', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DataPlacementController::class)->forgetNode($request, $response, $getArgs($request));
})->add($authRequired);
$app->get('/api/forms/{formId}/data-placement', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DataPlacementController::class)->getPlacement($request, $response, $getArgs($request));
})->add($authRequired);
$app->put('/api/forms/{formId}/data-placement', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DataPlacementController::class)->putPlacement($request, $response, $getArgs($request));
})->add($authRequired);

// Vault routes (protected; demo + acting-as refused in the controller). NOT mirrored
// in AdminActingAsRoutes — administrators must never touch user key material.
$app->get('/api/vault', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\VaultController::class)->getVault($request, $response);
})->add($authRequired);
$app->put('/api/vault', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\VaultController::class)->createVault($request, $response);
})->add($authRequired);
$app->post('/api/vault/change-passphrase', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\VaultController::class)->changePassphrase($request, $response);
})->add($authRequired);

// Per-form encryption routes (protected, owner-only; enable runs the §9.1 atomic
// preflight; schema publish appends a signed manifest). Also NOT acting-as mirrored.
$app->group('/api/forms/{formId}/encryption', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->post('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FormEncryptionController::class)->enable($request, $response, $getArgs($request));
    });
    $group->get('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FormEncryptionController::class)->getEncryption($request, $response, $getArgs($request));
    });
    $group->post('/schema', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FormEncryptionController::class)->publishSchema($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// Form version routes (protected)
$app->group('/api/forms/{id}/versions', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->listVersions($request, $response, $getArgs($request));
    });
    $group->get('/{version}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->getVersion($request, $response, $getArgs($request));
    });
    $group->post('/{version}/restore', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FormController::class)->restoreVersion($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// Create rate limiter for public endpoints (30 submissions per minute per IP)
$submissionRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'submission');

// Running sandboxed user scripts (script test / recompute) spawns the ZIPP
// runtime subprocess and can make ctx.http calls, so cap it per user like the AI endpoints.
$scriptTestRateLimiter = new RateLimitMiddleware($rateLimiter, 15, 60, 'script_test', true);
// Structured batch import for Database Import / Migration (up to 500 rows/req × 120 req/min).
$batchImportRateLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'batch_import', true);

// Response routes (protected - require authentication)
$app->group('/api/forms/{formId}/responses', function (RouteCollectorProxy $group) use ($container, $getArgs, $authRequired, $cloudWriteGate, $scriptTestRateLimiter, $batchImportRateLimiter) {
    // List responses (requires auth)
    $group->get('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->index($request, $response, $getArgs($request));
    })->add($authRequired);

    // Export responses (requires auth)
    $group->get('/export', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->export($request, $response, $getArgs($request));
    })->add($authRequired);

    // Import CSV responses (requires auth)
    $group->post('/import', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->importCsv($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($batchImportRateLimiter)->add($authRequired);

    // Batch import structured JSON rows with created IDs & linked_record syncing (requires auth)
    $group->post('/batch-import', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->batchImport($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($batchImportRateLimiter)->add($authRequired);

    // Pass-2 batch patch for cyclic/self-referencing linked_record fields (requires auth)
    $group->patch('/batch-links', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->batchPatchLinks($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($batchImportRateLimiter)->add($authRequired);

    // Single response operations
    $group->get('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->show($request, $response, $getArgs($request));
    })->add($authRequired);
    // Owner-scoped inverse related records (linked-records feature).
    $group->get('/{id}/related', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->getRelatedRecords($request, $response, $getArgs($request));
    })->add($authRequired);
    $group->put('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->update($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($authRequired);
    $group->delete('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->delete($request, $response, $getArgs($request));
    })->add($authRequired);

    // Re-run script on a response (requires auth; rate-limited — runs user code)
    $group->post('/{id}/recompute', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ResponseController::class)->recompute($request, $response, $getArgs($request));
    })->add($scriptTestRateLimiter)->add($authRequired);
});

// Public form submission endpoint (rate limited, no auth required). Gated so a form
// whose owner's cloud has lapsed stops accepting responses until they top up.
// authOptional identifies a logged-in submitter (owner attachment rules, uploader
// binding — FILE-PRIV-001) without rejecting anonymous fills.
$app->post('/api/forms/{formId}/responses', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->create($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($submissionRateLimiter)->add($authOptional);

// Record a form "start" (first interaction) for the analytics funnel. Best-effort,
// fire-and-forget; rate-limited like submissions.
$app->post('/api/forms/{formId}/start', function ($request, $response) use ($container, $getArgs) {
    try {
        $container->get(\FormLogic\Services\ResponseService::class)->recordStart($getArgs($request)['formId']);
    } catch (\Throwable $e) { /* analytics is non-critical */ }
    return $response->withStatus(204);
})->add($submissionRateLimiter);

// File upload for standalone forms (no auth required since forms can be public).
// Gated on the form owner's cloud access (storage is a hosted cost). authOptional
// binds the upload to a logged-in uploader (FILE-PRIV-001) and lets the owner
// upload to their own unpublished form, without rejecting anonymous uploads.
$app->post('/api/forms/{formId}/upload', function ($request, $response) use ($container, $getArgs) {
    return $container->get(FileController::class)->upload($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($submissionRateLimiter)->add($authOptional);

// File serving. Public for standalone published forms; app-scoped/unpublished
// forms are access-controlled inside serve(). authOptional populates userId when
// a valid token is present without rejecting anonymous requests for public files.
$app->get('/api/files/{formId}/{fileId}/{filename}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(FileController::class)->serve($request, $response, $getArgs($request));
})->add($authOptional);

// Analytics routes (protected)
$app->get('/api/dashboard/activity', [ResponseController::class, 'dashboardActivity'])->add($authRequired);

$app->get('/api/forms/{formId}/analytics', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->analytics($request, $response, $getArgs($request));
})->add($authRequired);

// Owner-scoped linked-record lookup (protected) — lets linked_record fields work on standalone /
// pack forms that aren't inside an app. Returns only the caller's own data.
$app->get('/api/forms/{formId}/lookup', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->lookupOwnedRecords($request, $response, $getArgs($request));
})->add($authRequired);

// Which of the caller's OWN apps contain this form (protected, owner of the form) —
// powers the app-aware Preview routing (0 published contexts → standalone preview,
// 1 → /app/{slug}/form/{formId}, 2+ → chooser).
$app->get('/api/forms/{formId}/app-contexts', function ($request, $response) use ($container, $getArgs) {
    return $container->get(AppController::class)->formAppContexts($request, $response, $getArgs($request));
})->add($authRequired);

// Owner-scoped report execution — powers form section-screen widget dashboards in the builder
// preview / play route / standalone (non-app) forms. Read-only; the owner sees all their responses.
// A report runs on the form's database, and a batch is up to 40 of them. Demo visitors are all one
// account: by address, or one busy visitor would refuse everyone's charts.
$reportRateLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'reports', true, demoPostsRead: true);
$app->post('/api/forms/{id}/reports/run', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FormReportController::class)->runOwner($request, $response, $getArgs($request));
})->add($reportRateLimiter)->add($authRequired);
$app->post('/api/forms/{id}/reports/run-batch', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FormReportController::class)->runOwnerBatch($request, $response, $getArgs($request));
})->add($reportRateLimiter)->add($authRequired);

// Test an onSubmit script against sample answers without persisting (protected,
// rate-limited per user — runs sandboxed user code + may make ctx.http calls)
$app->post('/api/forms/{formId}/script/test', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->testScript($request, $response, $getArgs($request));
})->add($scriptTestRateLimiter)->add($authRequired);

// Field data lifecycle (protected, owner): how many responses hold a value for a
// field (the builder's delete warning), and the post-delete "purge its data" step.
$app->get('/api/forms/{formId}/fields/{fieldId}/usage', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->fieldUsage($request, $response, $getArgs($request));
})->add($authRequired);
$app->post('/api/forms/{formId}/fields/{fieldId}/purge-data', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->purgeFieldData($request, $response, $getArgs($request));
})->add($authRequired);

// Export routes (protected)
$app->get('/api/forms/{formId}/export/sqlite', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->exportSqlite($request, $response, $getArgs($request));
})->add($authRequired);

$app->get('/api/forms/{formId}/export/json', function ($request, $response) use ($container, $getArgs) {
    return $container->get(ResponseController::class)->exportJson($request, $response, $getArgs($request));
})->add($authRequired);

// Create rate limiter for public form viewing (60 requests per minute per IP)
$publicFormRateLimiter = new RateLimitMiddleware($rateLimiter, 60, 60, 'public_form');
// A SoftN app's icons and share image (several to a page load) and the pages link previews fetch,
// from a handful of addresses each: a bucket of their own, not the public forms'.
$appLookRateLimiter = new RateLimitMiddleware($rateLimiter, 600, 60, 'app_look');

// Public form view (for embedding/sharing) - rate limited to prevent enumeration
$app->get('/api/public/forms/{id}', function ($request, $response) use ($container, $getArgs) {
    $formService = $container->get(FormService::class);
    $args = $getArgs($request);
    $form = $formService->getForm($args['id']);

    if (!$form) {
        $response->getBody()->write(json_encode([
            'error' => true,
            'message' => 'Form not found',
        ]));
        return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
    }

    if ($form['status'] !== 'published') {
        $response->getBody()->write(json_encode([
            'error' => true,
            'message' => 'Form is not available',
        ]));
        return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
    }

    // App-scoped forms are served through the authenticated app runtime
    // (/api/app/{slug}), which enforces membership — don't expose their structure
    // anonymously via this standalone endpoint (mirrors FileController::serve).
    if ($container->get(\FormLogic\Services\AppService::class)->isFormInAnyApp($args['id'])) {
        $response->getBody()->write(json_encode([
            'error' => true,
            'message' => 'Form not found',
        ]));
        return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
    }

    // Record a view for analytics (best-effort; never blocks form serving).
    try {
        $container->get(\FormLogic\Services\ResponseService::class)->recordView($args['id']);
    } catch (\Throwable $e) { /* analytics is non-critical */ }

    // Return form without sensitive data (incl. the owner's private notification
    // settings, e.g. notificationEmail).
    unset($form['userId']);
    unset($form['logicScript']);
    unset($form['logicPrompt']);
    if (isset($form['settings']) && is_array($form['settings'])) {
        unset($form['settings']['notifications']);
    }

    // E2EE Private Forms (plan §8): private forms carry their signed manifest —
    // key id/epoch, ingestion public key, suites, exact schema snapshot bytes,
    // signer key + signature — and are served no-store so rotations/schema cuts
    // reach submitters promptly. A private form with no manifest is a fault:
    // fail CLOSED (503), never serve it as a plaintext form.
    $enc = $container->get(\FormLogic\Services\FormEncryptionService::class);
    if ($enc->isPrivate($args['id'])) {
        $manifest = $enc->publicManifest($args['id']);
        if ($manifest === null) {
            $response->getBody()->write(json_encode([
                'error' => true,
                'code' => 'encryption_unavailable',
                'message' => 'This private form is temporarily unavailable.',
            ]));
            return $response->withStatus(503)->withHeader('Content-Type', 'application/json');
        }
        $form['encryption'] = $manifest;
        $response->getBody()->write(json_encode(['form' => $form]));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }

    $response->getBody()->write(json_encode(['form' => $form]));
    return $response->withHeader('Content-Type', 'application/json');
})->add($publicFormRateLimiter);

// Hydrate a saved public-form draft by its 256-bit unguessable token (`/form/{id}?draft=fld_...`).
// Enables seamless handoff from zero-account AI/MCP filling to human review (including E2EE forms).
$app->get('/api/public/forms/{id}/drafts/{token}', function ($request, $response) use ($container, $getArgs) {
    $args = $getArgs($request);
    $formId = (string) ($args['id'] ?? '');
    $token = (string) ($args['token'] ?? '');
    $mcpSvc = $container->get(\FormLogic\Services\PublicFormMcpService::class);
    $loaded = $mcpSvc->loadPublicForm($formId);
    if (!$loaded['ok']) {
        $response->getBody()->write(json_encode(['error' => true, 'message' => $loaded['error']]));
        return $response->withStatus(404)->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
    if ($container->get(\FormLogic\Services\FormEncryptionService::class)->isPrivate($formId)) {
        $response->getBody()->write(json_encode(['error' => true, 'code' => 'private_form_encrypted', 'message' => 'Server-side drafts are not supported for end-to-end encrypted forms.']));
        return $response->withStatus(403)->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
    $draft = $container->get(\FormLogic\Services\PublicFormDraftService::class)->getDraft($formId, $token);
    if ($draft === null) {
        $response->getBody()->write(json_encode(['error' => true, 'message' => 'Saved draft not found or expired.']));
        return $response->withStatus(404)->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }
    $response->getBody()->write(json_encode(['draft' => $draft]));
    return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
})->add($publicFormRateLimiter);

// Public records for a custom screen (e.g. a leaderboard) — ONLY when the form's custom screen has
// opted in via customScreen.publicRecords. Returns answers only (no submitter metadata/status/tags).
$app->get('/api/public/forms/{id}/screen-records', function ($request, $response) use ($container, $getArgs) {
    $args = $getArgs($request);
    $form = $container->get(FormService::class)->getForm($args['id']);
    if (!$form || ($form['status'] ?? '') !== 'published') {
        $response->getBody()->write(json_encode(['error' => true, 'message' => 'Form not found']));
        return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
    }
    if (empty($form['customScreen']['publicRecords'])) {
        $response->getBody()->write(json_encode(['error' => true, 'message' => 'Public records are not enabled for this form']));
        return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
    }
    if ($container->get(\FormLogic\Services\FormEncryptionService::class)->isPrivate($args['id'])) {
        $response->getBody()->write(json_encode(['error' => true, 'code' => 'private_form_encrypted', 'message' => 'Public records are not available for end-to-end encrypted forms']));
        return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
    }
    // App-scoped forms are served through the authenticated app runtime (mirror the public form gate).
    if ($container->get(\FormLogic\Services\AppService::class)->isFormInAnyApp($args['id'])) {
        $response->getBody()->write(json_encode(['error' => true, 'message' => 'Form not found']));
        return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
    }
    // Only expose the whitelisted answer fields — never the whole response (PII/internal/hidden values).
    // No whitelist => no answer data (secure default; the owner must explicitly pick public fields).
    $allowed = array_values(array_filter(
        is_array($form['customScreen']['publicRecordFields'] ?? null) ? $form['customScreen']['publicRecordFields'] : [],
        'is_string'
    ));
    $limit = max(1, min((int) ($request->getQueryParams()['limit'] ?? 100), 200));
    $rows = $container->get(\FormLogic\Services\ResponseService::class)->publicRows($args['id'], $limit);
    $records = array_map(static function ($r) use ($allowed) {
        $answers = is_array($r['answers'] ?? null) ? $r['answers'] : [];
        $safe = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $answers)) {
                $safe[$key] = $answers[$key];
            }
        }
        return ['id' => $r['id'] ?? null, 'answers' => $safe, 'submittedAt' => $r['submittedAt'] ?? null];
    }, $rows);
    $response->getBody()->write(json_encode(['records' => $records]));
    return $response->withHeader('Content-Type', 'application/json');
})->add($publicFormRateLimiter);

// Public widget-dashboard report execution — same gate as /screen-records (publicRecords + whitelist,
// no joins, no status). Read-only aggregate over the form's own responses.
$app->post('/api/public/forms/{id}/reports/run', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FormReportController::class)->runPublic($request, $response, $getArgs($request));
})->add($publicFormRateLimiter);
$app->post('/api/public/forms/{id}/reports/run-batch', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FormReportController::class)->runPublicBatch($request, $response, $getArgs($request));
})->add($publicFormRateLimiter);

// Public: resolve a custom-domain host to its branded launch config (display/install metadata only).
// Every page load on a host the build doesn't know asks here, so every page of a self-hosted site,
// and an office shares one address. In the forms' budget each one would cost a form on the same
// address one of its opens.
$app->get('/api/public/launch/by-host', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppDomainController::class)->resolveByHost($request, $response);
})->add(new RateLimitMiddleware($rateLimiter, 300, 60, 'launch_by_host'));

// Public: whether this server may obtain a certificate for a host (Caddy's on-demand TLS asks here).
// Caddy asks from one address, once per new name, and a name costs a stranger nothing to send: in
// the forms' budget, a few dozen made-up names a minute would hold back real certificates.
$app->get('/api/public/domains/certificate', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppDomainController::class)->certificateAllowed($request, $response);
})->add(new RateLimitMiddleware($rateLimiter, 1200, 60, 'domain_certificate'));

// Public: signature verification key (so the native runtime / package verifiers can check manifests).
$app->get('/api/public/signing-key', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppManifestController::class)->signingKey($request, $response);
});

// Public external REST API exposure for published SoftN/container apps configured with
// `settings.externalApi.authMode` = 'public' | 'both' (per-app method/route/CORS/rate-limit rules enforced).
$app->options('/api/public/apps/{appId}/routes/{path:.*}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->preflight($request, $response, $getArgs($request));
});
$app->map(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], '/api/public/apps/{appId}/routes/{path:.*}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->publicRouteApp($request, $response, $getArgs($request));
});

// ---- Custom-domain launch endpoints served at the domain ROOT (not under /api) ----------------
// These are UNREACHABLE at the root unless the deploy's .htaccess funnels the three paths to this
// front controller (rules added to ui/public/.htaccess + ui/dist/.htaccess). Each resolves the
// request Host (only trusted because it's gated to an ACTIVE app_domains row of a PUBLISHED app):
//   /.well-known/formlogic-app.json — signed client manifest (native runtime discovery); 404 off-domain
//   /manifest.json                  — same-origin PWA manifest for the custom domain;    404 off-domain
//   /.well-known/assetlinks.json    — Android App Links statements (defaults to the platform runtime)
$app->get('/.well-known/formlogic-app.json', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppManifestController::class)->clientManifestByHost($request, $response);
})->add($publicFormRateLimiter);

$app->get('/manifest.json', function ($request, $response) use ($container) {
    return $container->get(AppPublicController::class)->manifestByHost($request, $response);
})->add($publicFormRateLimiter);

// The site's root, for everyone (ui/public/.htaccess and ci/router.php): the site's page, with a
// domain's app named in its head; for a link-preview service, the app's name, description and image.
// /app/<slug> comes here for a link-preview service only. Only those services are held to a limit:
// behind a proxy every visitor can share one address, and the site's front page is never refused.
$app->get('/', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->sharePage($request, $response, []);
})->add(function ($request, $handler) use ($appLookRateLimiter) {
    return \FormLogic\Controllers\AppLookController::isPreviewBot($request->getHeaderLine('User-Agent'))
        ? $appLookRateLimiter->process($request, $handler)
        : $handler->handle($request);
});

foreach (['/industries' => false, '/api/industries' => true] as $industryRoute => $jsonDirectory) {
    $app->get($industryRoute . '[/{industry:[a-z0-9-]+}]', function ($request, $response) use ($container, $getArgs, $jsonDirectory) {
        $slug = $getArgs($request)['industry'] ?? null;
        return $container->get(\FormLogic\Controllers\AppLookController::class)->industries($request, $response, $slug, $jsonDirectory);
    });
}

$app->get('/robots.txt', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->robots($request, $response);
});

$app->get('/sitemap.xml', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->sitemap($request, $response, []);
});

$app->get('/app/{slug}/sitemap.xml', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->sitemap($request, $response, ['slug' => (string) ($getArgs($request)['slug'] ?? '')]);
});

$app->get('/app/{slug}[/{rest:.*}]', function ($request, $response) use ($container, $getArgs) {
    $args = $getArgs($request);
    return $container->get(\FormLogic\Controllers\AppLookController::class)->sharePage($request, $response, [
        'slug' => (string) ($args['slug'] ?? ''),
        'rest' => (string) ($args['rest'] ?? ''),
    ]);
})->add(function ($request, $handler) use ($appLookRateLimiter) {
    return \FormLogic\Controllers\AppLookController::isPreviewBot($request->getHeaderLine('User-Agent'))
        ? $appLookRateLimiter->process($request, $handler)
        : $handler->handle($request);
});

$app->get('/.well-known/assetlinks.json', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AppDomainController::class)->assetLinks($request, $response);
})->add($publicFormRateLimiter);

// Pack management routes (protected)
$app->post('/api/packs/import', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->import($request, $response);
})->add($cloudWriteGate)->add($authRequired);

// Capability review: preview what a pack can do + its trust level before installing.
$app->post('/api/packs/describe', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->describe($request, $response);
})->add($authRequired);

// Application Package import: multipart .formlogic ZIP archive OR a signed JSON envelope.
// The server verifies the signature and stamps trust (client-supplied trust is never used).
$app->post('/api/application-packages/import', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->importSigned($request, $response);
})->add($cloudWriteGate)->add($authRequired);

// Installed contributed flow-node definitions (ADR-010) — the flow editor's installed-package
// provider source. Read-only; execution stays refused until compilation support lands.
$app->get('/api/flow-node-definitions', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->listFlowNodeDefinitions($request, $response);
})->add($authRequired);

// Package install plans (ADR-010 / PKG-106): propose is review-only (no mutations); confirm
// commits the STORED reviewed bytes (digest-bound, single-use) and so rides the write gate.
$app->post('/api/packages/install-plans', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\PackageInstallPlanController::class)->propose($request, $response);
})->add($authRequired);
$app->get('/api/packages/install-plans/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PackageInstallPlanController::class)->get($request, $response, $getArgs($request));
})->add($authRequired);
$app->post('/api/packages/install-plans/{id}/confirm', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PackageInstallPlanController::class)->confirm($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($authRequired);
$app->post('/api/packages/install-plans/{id}/cancel', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PackageInstallPlanController::class)->cancel($request, $response, $getArgs($request));
})->add($authRequired);

// One v2 installation's immutable receipt + definitions + dependency edges (plan §13.1).
// Management surface — stays available while the REL-705 kill switch is off.
$app->get('/api/package-installations/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackController::class)->getPackageInstallation($request, $response, $getArgs($request));
})->add($authRequired);

// The Application Package v2 extensions this deployment ships. Listing only — installing goes
// through the ordinary install-plan lane, so a first-party extension is reviewed like any other.
$app->get('/api/bundled-extensions', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\BundledExtensionController::class)->index($request, $response);
})->add($authRequired);

// SRV-404: artifact refs. Owner-scoped; missing and foreign ids answer identically so the
// endpoint is never an existence oracle. Content is always an attachment, never inline.
$app->get('/api/artifacts/usage', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ArtifactController::class)->usage($request, $response);
})->add($authRequired);
$app->get('/api/artifacts/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\ArtifactController::class)->show($request, $response, $getArgs($request));
})->add($authRequired);
$app->get('/api/artifacts/{id}/content', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\ArtifactController::class)->content($request, $response, $getArgs($request));
})->add($authRequired);
$app->delete('/api/artifacts/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\ArtifactController::class)->destroy($request, $response, $getArgs($request));
})->add($authRequired);

// DESK-502: install jobs — durable coordination for work that runs on a DEVICE. The browser
// reads state/progress and may cancel; the device's claim token never comes back through here.
$app->get('/api/package-jobs', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\PackageJobController::class)->list($request, $response);
})->add($authRequired);
$app->get('/api/package-jobs/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PackageJobController::class)->get($request, $response, $getArgs($request));
})->add($authRequired);
$app->post('/api/package-jobs/{id}/cancel', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PackageJobController::class)->cancel($request, $response, $getArgs($request));
})->add($authRequired);

// Service binding slots (SRV-405): a contributed service-action node names a SLOT; these
// routes are the owner's answer to which service + connection fills it. The compiler refuses
// (binding_unresolved) while a slot is unbound, so nothing runs on a guess.
$app->get('/api/package-installations/{id}/service-bindings', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackController::class)->listServiceBindings($request, $response, $getArgs($request));
})->add($authRequired);
$app->put('/api/package-installations/{id}/service-bindings/{slot}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackController::class)->putServiceBinding($request, $response, $getArgs($request));
})->add($authRequired);
$app->delete('/api/package-installations/{id}/service-bindings/{slot}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackController::class)->deleteServiceBinding($request, $response, $getArgs($request));
})->add($authRequired);

// Bundled sample apps ("Try a sample app")
$app->get('/api/sample-apps', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->listSampleApps($request, $response);
})->add($authRequired);
$app->post('/api/sample-apps/{id}/install', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackController::class)->installSampleApp($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($authRequired);

$app->post('/api/packs/adopt', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->adopt($request, $response);
})->add($cloudWriteGate)->add($authRequired);

$app->get('/api/packs/installed', function ($request, $response) use ($container) {
    return $container->get(PackController::class)->listInstalled($request, $response);
})->add($authRequired);

$app->delete('/api/packs/{installationId}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackController::class)->uninstall($request, $response, $getArgs($request));
})->add($authRequired);

// Pack Marketplace routes (must register /mine and /upload before /{slug})
$app->get('/api/packs/catalog/mine', function ($request, $response) use ($container) {
    return $container->get(PackCatalogController::class)->myPacks($request, $response);
})->add($authRequired);

// Folder-backed form starters are public definitions, independent of installed packs.
$app->get('/api/form-templates', function ($request, $response) {
    $catalog = (new \FormLogic\Services\FormTemplateCatalog())->load();
    $response->getBody()->write(json_encode($catalog, JSON_THROW_ON_ERROR));
    return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
})->add($authOptional);

$app->get('/api/packs/catalog', function ($request, $response) use ($container) {
    return $container->get(PackCatalogController::class)->browse($request, $response);
})->add($authOptional);

// Dynamic browse facets (categories + tags in use). Static segment, so FastRoute
// resolves it ahead of /catalog/{slug}; registered here beside the other catalog reads.
$app->get('/api/packs/catalog/facets', function ($request, $response) use ($container) {
    return $container->get(PackCatalogController::class)->facets($request, $response);
})->add($authOptional);

// Serve marketplace pack thumbnails (public). Official packs' shots are committed under
// resources/pack-screenshots; runtime-captured ones land in storage/pack-screenshots and take
// precedence. Filename is sanitised to a flat basename to prevent path traversal.
$app->get('/api/packs/screenshots/{file}', function ($request, $response) use ($getArgs) {
    $file = (string)($getArgs($request)['file'] ?? '');
    $file = basename($file);
    if (!preg_match('/^[A-Za-z0-9._-]+\.(png|jpg|jpeg|webp)$/', $file)) {
        return $response->withStatus(404);
    }
    $dirs = [__DIR__ . '/../storage/pack-screenshots', __DIR__ . '/../resources/pack-screenshots'];
    foreach ($dirs as $dir) {
        $path = $dir . '/' . $file;
        if (is_file($path)) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $mime = $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg');
            // Thumbnails are regenerated IN PLACE under stable filenames, so a plain max-age left
            // browsers showing day-old images after a re-capture. Serve with validators and force
            // revalidation: unchanged files still answer with a cheap 304.
            $mtime = (int) filemtime($path);
            $etag = '"' . md5($file . ':' . $mtime . ':' . filesize($path)) . '"';
            $ifNoneMatch = trim($request->getHeaderLine('If-None-Match'));
            $ifModifiedSince = strtotime($request->getHeaderLine('If-Modified-Since')) ?: 0;
            $headers = static fn ($r) => $r
                ->withHeader('Content-Type', $mime)
                ->withHeader('Cache-Control', 'public, no-cache')
                ->withHeader('ETag', $etag)
                ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
            if ($ifNoneMatch === $etag || ($ifNoneMatch === '' && $ifModifiedSince >= $mtime)) {
                return $headers($response)->withStatus(304);
            }
            $response->getBody()->write((string)file_get_contents($path));
            return $headers($response);
        }
    }
    return $response->withStatus(404);
});

$mktPublishLimiter = new RateLimitMiddleware($rateLimiter, 20, 60, 'mkt_publish', true);
$app->post('/api/packs/catalog', function ($request, $response) use ($container) {
    return $container->get(PackCatalogController::class)->publish($request, $response);
})->add($mktPublishLimiter)->add($authRequired);

$app->post('/api/packs/catalog/upload', function ($request, $response) use ($container) {
    return $container->get(PackCatalogController::class)->uploadZip($request, $response);
})->add($mktPublishLimiter)->add($authRequired);

$app->post('/api/packs/catalog/publish-softn', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->publishSoftn($request, $response);
})->add($mktPublishLimiter)->add($authRequired);

$app->post('/api/packs/catalog/seed', function ($request, $response) use ($container) {
    // Any authenticated user may TRIGGER the one-time bootstrap so a brand-new
    // tenant whose first user happens to be a non-owner doesn't get a
    // permanently empty marketplace. The controller is idempotent (it only seeds
    // when the catalog is empty), and the official packs are attributed to the
    // platform owner (first registered user) regardless of who triggers it, so
    // a non-owner can't end up owning/editing the seeded packs.
    // MKT-602: the CONTENT comes from the server's own resources/marketplace-packs —
    // the request body is ignored, so triggering a bootstrap cannot define one.
    $userId = $request->getAttribute('userId');
    if (!$userId) {
        $response->getBody()->write(json_encode(['error' => true, 'message' => 'Authentication required']));
        return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
    }
    $mysql = $container->get(MySQLConnection::class)->getConnection();
    $stmt = $mysql->prepare("SELECT id FROM users ORDER BY created_at ASC LIMIT 1");
    $stmt->execute();
    $firstUser = $stmt->fetch();
    $ownerId = $firstUser['id'] ?? $userId;
    $request = $request->withAttribute('userId', $ownerId);
    return $container->get(PackCatalogController::class)->seed($request, $response);
})->add($authRequired);

$app->get('/api/packs/catalog/{slug}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackCatalogController::class)->detail($request, $response, $getArgs($request));
})->add($authOptional);

$app->get('/api/packs/catalog/{slug}/download', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackCatalogController::class)->download($request, $response, $getArgs($request));
})->add($authOptional);

$app->post('/api/packs/catalog/{slug}/versions', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackCatalogController::class)->publishVersion($request, $response, $getArgs($request));
})->add($authRequired);

$app->put('/api/packs/catalog/{slug}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackCatalogController::class)->update($request, $response, $getArgs($request));
})->add($authRequired);

$app->delete('/api/packs/catalog/{slug}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackCatalogController::class)->archive($request, $response, $getArgs($request));
})->add($authRequired);

// Pack ratings
$app->post('/api/packs/catalog/{slug}/ratings', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackRatingController::class)->rate($request, $response, $getArgs($request));
})->add($authRequired);

$app->get('/api/packs/catalog/{slug}/ratings', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackRatingController::class)->listRatings($request, $response, $getArgs($request));
})->add($authOptional);

$app->delete('/api/packs/catalog/{slug}/ratings', function ($request, $response) use ($container, $getArgs) {
    return $container->get(PackRatingController::class)->deleteRating($request, $response, $getArgs($request));
})->add($authRequired);

// Marketplace live sandbox demos (private source-hidden hosting + ephemeral SQLite backend)
$mktSandboxLimiter = new RateLimitMiddleware($rateLimiter, 180, 60, 'mkt_sandbox');
$mktSessionLimiter = new RateLimitMiddleware($rateLimiter, 15, 60, 'mkt_sandbox_session');
// Each bundled preview loads about 20 scripts and stylesheets. Budget up to
// 30 per start, without consuming the quota for pages and backend requests.
$mktAssetLimiter = new RateLimitMiddleware($rateLimiter, 15 * 30, 60, 'mkt_sandbox_assets');
$mktFrameLimiter = function ($request, $handler) use ($getArgs, $mktAssetLimiter, $mktSandboxLimiter) {
    $path = $getArgs($request)['path'] ?? '';
    $asset = $request->getMethod() === 'GET' && preg_match('~\.(?:[cm]?js|css)$~iD', $path) === 1;
    return ($asset ? $mktAssetLimiter : $mktSandboxLimiter)->process($request, $handler);
};

$app->post('/api/packs/catalog/{slug}/demo/session', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->startDemo($request, $response, $getArgs($request));
})->add($mktSessionLimiter)->add($authOptional);

$app->post('/api/packs/catalog/{slug}/demo/reset', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->resetDemo($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

$app->get('/api/packs/catalog/{slug}/demo/frame/{token}[/{path:.*}]', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->serveDemoFrame($request, $response, $getArgs($request));
})->add($mktFrameLimiter);

$app->post('/api/packs/catalog/{slug}/demo/ui-event', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->demoUiEvent($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

$app->post('/api/packs/catalog/{slug}/demo/request', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->demoBackendRequest($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

// Live linked Management Forms & Records CRUD on the visitor's own isolated ephemeral sandbox SQLite DB.
$app->get('/api/packs/catalog/{slug}/demo/tables', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->demoTables($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

$app->post('/api/packs/catalog/{slug}/demo/records', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->demoCreateRecord($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

$app->put('/api/packs/catalog/{slug}/demo/records', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->demoUpdateRecord($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

$app->delete('/api/packs/catalog/{slug}/demo/records', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->demoDeleteRecord($request, $response, $getArgs($request));
})->add($mktSandboxLimiter);

// Marketplace licensing, server-side protected install & seller sales
$mktCommerceLimiter = new RateLimitMiddleware($rateLimiter, 20, 60, 'mkt_commerce', true);
$app->post('/api/packs/catalog/{slug}/purchase', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->purchase($request, $response, $getArgs($request));
})->add($mktCommerceLimiter)->add($authRequired);

$app->get('/api/packs/catalog/{slug}/install-options', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->installOptions($request, $response, $getArgs($request));
})->add($mktCommerceLimiter)->add($authRequired);

$app->post('/api/packs/catalog/{slug}/install', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->install($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($mktCommerceLimiter)->add($authRequired);

$app->get('/api/marketplace/licenses', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->myLicenses($request, $response);
})->add($authRequired);

$app->get('/api/marketplace/sales', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->sellerSales($request, $response);
})->add($authRequired);

// Modular Member Plugins & Per-App Plugin attachments (including SoftN apps as plugins)
$app->get('/api/member-plugins', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->listMemberPlugins($request, $response);
})->add($authRequired);

$app->put('/api/member-plugins/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->updateMemberPlugin($request, $response, $getArgs($request));
})->add($authRequired);

$app->delete('/api/member-plugins/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->uninstallMemberPlugin($request, $response, $getArgs($request));
})->add($authRequired);

$memberPluginInvokeLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'member_plugin_invoke', true);
$app->post('/api/member-plugins/{id}/request', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->invokeMemberPlugin($request, $response, $getArgs($request));
})->add($memberPluginInvokeLimiter)->add($authRequired);

$app->get('/api/apps/{id}/plugins', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->listAppPlugins($request, $response, $getArgs($request));
})->add($authRequired);

$app->post('/api/apps/{id}/plugins', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->attachAppPlugin($request, $response, $getArgs($request));
})->add($authRequired);

$app->put('/api/apps/{id}/plugins/{pluginId}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->updateAppPlugin($request, $response, $getArgs($request));
})->add($authRequired);

$app->delete('/api/apps/{id}/plugins/{pluginId}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\MarketplaceController::class)->detachAppPlugin($request, $response, $getArgs($request));
})->add($authRequired);

// API Key management routes (cookie auth, protected, rate limited)
// keyByUser needs $authRequired to run FIRST so userId is set; Slim middleware is LIFO (the last
// ->add() runs first), so $authRequired must be the LAST one added here (mirrors the AI/flow routes).
$apiKeyMgmtRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'api_key_mgmt', true, true); // fail closed: credential management (RATE-001)
$app->group('/api/api-keys', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(ApiKeyController::class)->index($request, $response);
    });
    $group->post('', function ($request, $response) use ($container) {
        return $container->get(ApiKeyController::class)->create($request, $response);
    });
    $group->delete('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ApiKeyController::class)->revoke($request, $response, $getArgs($request));
    });
})->add($apiKeyMgmtRateLimiter)->add($authRequired);

// MCP server (Model Context Protocol over Streamable HTTP). The endpoint self-authenticates via
// the Bearer MCP token — NO session middleware. GET/DELETE implement MCP Streamable HTTP semantics.
$mcpRateLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'mcp');
$app->post('/api/mcp', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handle($request, $response);
})->add($mcpRateLimiter);
$app->get('/api/mcp', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handleGet($request, $response);
})->add($mcpRateLimiter);
$app->delete('/api/mcp', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handleDelete($request, $response);
})->add($mcpRateLimiter);

// Zero-account Public Form & Interactive Login MCP endpoints (no account or Bearer token needed).
// An AI client can point directly at `/api/mcp/forms/{formId}` to inspect sections, validate,
// save a reviewable draft, or submit a published public form — or call `start_mcp_login` to log in
// on behalf of the user via browser approval.
$publicMcpRateLimiter = new RateLimitMiddleware($rateLimiter, 60, 60, 'mcp_public');
$app->post('/api/mcp/public', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handlePublic($request, $response);
})->add($publicMcpRateLimiter);
$app->get('/api/mcp/public', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handlePublicGet($request, $response);
})->add($publicMcpRateLimiter);
$app->delete('/api/mcp/public', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handlePublicDelete($request, $response);
})->add($publicMcpRateLimiter);
$app->post('/api/mcp/forms/{formId}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handlePublic($request, $response, $getArgs($request));
})->add($publicMcpRateLimiter);
$app->get('/api/mcp/forms/{formId}', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handlePublicGet($request, $response);
})->add($publicMcpRateLimiter);
$app->delete('/api/mcp/forms/{formId}', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpController::class)->handlePublicDelete($request, $response);
})->add($publicMcpRateLimiter);

// Own bucket (was sharing api_key_mgmt's — heavy API-key activity could starve MCP token management
// and vice versa). $authRequired must be added LAST (Slim LIFO) so it runs first and sets userId.
$mcpTokenMgmtRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'mcp_token_mgmt', true, true); // fail closed: credential management (RATE-001)
$app->group('/api/mcp/tokens', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\McpController::class)->listTokens($request, $response);
    });
    $group->post('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\McpController::class)->createToken($request, $response);
    });
    $group->delete('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\McpController::class)->revokeToken($request, $response, $getArgs($request));
    });
})->add($mcpTokenMgmtRateLimiter)->add($authRequired);

// ── MCP OAuth 2.1 (paste '<origin>/api/mcp' into Claude/ChatGPT; the 401 from /api/mcp points here) ──
// Discovery documents (public GETs; the deploy's .htaccess must funnel the two root well-known paths
// to this front controller the same way it funnels /.well-known/formlogic-app.json). The PRM is
// served at BOTH RFC 9728 forms: the path-suffix ('.../oauth-protected-resource/api/mcp') and the root.
$oauthPrmHandler = function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->protectedResourceMetadata($request, $response);
};
$app->get('/.well-known/oauth-protected-resource', $oauthPrmHandler);
$app->get('/.well-known/oauth-protected-resource/api/mcp', $oauthPrmHandler);
$oauthAsHandler = function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->authorizationServerMetadata($request, $response);
};
$app->get('/.well-known/oauth-authorization-server', $oauthAsHandler);
$app->get('/.well-known/oauth-authorization-server/{rest:.*}', $oauthAsHandler);
$app->get('/.well-known/openid-configuration', $oauthAsHandler);

// Aokie Companion deployment discovery. The app-specific URL is the setup/QR
// surface; the well-known document supports managed deployment bootstrap.
$aokieDiscoveryHandler = function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionController::class)->discovery($request, $response);
};
$app->get('/.well-known/aokie-companion', $aokieDiscoveryHandler);
$app->get('/.well-known/aokie-companion.json', $aokieDiscoveryHandler);
$app->get('/api/app/{slug}/aokie-discovery', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
        ->appDiscovery($request, $response, $getArgs($request));
})->add($appAccessGate);

// Native OAuth bearer -> one-use/short-lived v2 gateway admission. The
// controller additionally binds client, resource, app and device; this bucket
// fails closed because it mints a credential.
$aokieAdmissionRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'aokie_companion_admission', false, true);
$app->post('/api/aokie-companion/admission', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
        ->mobileAdmission($request, $response);
})->add($aokieAdmissionRateLimiter);
$app->post('/api/aokie-companion/activity', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
        ->mobileActivity($request, $response);
})->add($aokieAdmissionRateLimiter);

// Hosted Companion relay transport (pack services wave 2): an authenticated
// frame mailbox between the desktop plugin and Companion mobiles — POST
// upstream, SSE/long-poll downstream. Auth = the SAME short-lived aokie-adm-v2
// admission bearer the realtime gateway consumes (verified in the controller;
// no session/cookie auth). Fail-closed bucket like admission, but sized for
// signalling chatter; the SSE stream costs one hit per ≤300s connection.
//
// ⚠️ SIZING: the carrier sends one POST per outbound session message (no
// coalescing), and this bucket is shared by challenge + POST + poll + stream
// and keyed by IP — the desktop and its plugin are ONE key. Live captions
// alone can run a few frames a second during a call, so an admission-grade
// 30/min or a 120/min bucket would stall the channel mid-call (fail-closed).
// 1200/min leaves real headroom while still bounding abuse; the durable bound
// on the mailbox is the per-app 512-frame cap + 120s TTL, not this limiter,
// and every route already requires a short-lived admission bearer. If the
// carrier ever coalesces frames per POST (the API accepts 64), this can drop.
$aokieRelayRateLimiter = new RateLimitMiddleware($rateLimiter, 1200, 60, 'aokie_companion_relay', false, true);
// Handshake step: the endpoint challenge a session opens with. It is derived
// purely from the presenting bearer's own verified claims, grants nothing, and
// keeps the frame mailbox opaque by not travelling through it.
$app->get('/api/aokie-companion/relay/challenge', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionRelayController::class)
        ->getChallenge($request, $response);
})->add($aokieRelayRateLimiter);
$app->post('/api/aokie-companion/relay/frames', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionRelayController::class)
        ->postFrames($request, $response);
})->add($aokieRelayRateLimiter);
$app->get('/api/aokie-companion/relay/frames', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionRelayController::class)
        ->pollFrames($request, $response);
})->add($aokieRelayRateLimiter);
$app->get('/api/aokie-companion/relay/stream', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\AokieCompanionRelayController::class)
        ->stream($request, $response);
})->add($aokieRelayRateLimiter);

// Native Companion bootstrap/member APIs. These routes intentionally do not
// accept browser-session authentication: the controller requires the distinct
// app- and device-bound first-party OAuth bearer on every request.
$aokieMobileRateLimiter = new RateLimitMiddleware($rateLimiter, 180, 60, 'aokie_companion_mobile', false, true);
$app->group('/api/aokie-companion/mobile', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('/bootstrap', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileBootstrap($request, $response);
    });
    $group->get('/memberships', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileMemberships($request, $response);
    });
    $group->get('/history', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileHistory($request, $response);
    });
    $group->get('/routing', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileRouting($request, $response);
    });
    $group->get('/call-records', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileCallRecords($request, $response);
    });
    $group->get('/call-records/{recordId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileCallRecord($request, $response, $getArgs($request));
    });
    $group->get('/availability', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileGetAvailability($request, $response);
    });
    $group->put('/availability', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileSetAvailability($request, $response);
    });
    $group->put('/devices/{deviceId}/push-endpoints/{kind}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileRegisterPushEndpoint($request, $response, $getArgs($request));
    });
    $group->delete('/devices/{deviceId}/push-endpoints/{kind}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->mobileDeletePushEndpoint($request, $response, $getArgs($request));
    });
})->add($aokieMobileRateLimiter);

// Owner endpoint registry. Revocation also invalidates the device's access and
// refresh family; reapproval requires a fresh native OAuth ceremony.
$aokieDeviceRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'aokie_companion_devices', true, true);
$app->group('/api/aokie-companion/devices', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->listDevices($request, $response);
    });
    $group->delete('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->revokeDevice($request, $response, $getArgs($request));
    });
    $group->post('/{id}/approve', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->approveDevice($request, $response, $getArgs($request));
    });
})->add($aokieDeviceRateLimiter)->add($authRequired);

// App-scoped Companion administration/member presence. Role permissions are
// enforced inside the controller because read/audit/manage/own-device differ.
$app->group('/api/aokie-companion', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('/history', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->history($request, $response);
    });
    $group->get('/audit', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->auditHistory($request, $response);
    });
    $group->get('/policy', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->getPolicy($request, $response);
    });
    $group->put('/policy', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->updatePolicy($request, $response);
    });
    $group->get('/routing-groups', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->listRoutingGroups($request, $response);
    });
    $group->post('/routing-groups', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->createRoutingGroup($request, $response);
    });
    $group->put('/routing-groups/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->updateRoutingGroup($request, $response, $getArgs($request));
    });
    $group->delete('/routing-groups/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->deleteRoutingGroup($request, $response, $getArgs($request));
    });
    $group->put('/availability', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->setAvailability($request, $response);
    });
})->add($aokieDeviceRateLimiter)->add($authRequired);

// RFC 7591 dynamic client registration: public by design (no auth), JSON body, tightly rate-limited.
// CSRF does not apply (external clients send no auth cookie; the middleware skips cookieless POSTs).
$oauthRegisterRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'oauth_register', false, true); // fail closed: credential issuance (RATE-001)
$app->post('/api/oauth/register', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->register($request, $response);
})->add($oauthRegisterRateLimiter);

// Token endpoint: application/x-www-form-urlencoded (Slim's addBodyParsingMiddleware() decodes form
// bodies natively; the controller also parses the raw stream defensively). Public, no CSRF, rate-limited.
$oauthTokenRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'oauth_token', false, true); // fail closed: credential issuance (RATE-001)
$app->post('/api/oauth/token', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->token($request, $response);
})->add($oauthTokenRateLimiter);

// The plugin's half of setting up through a link: it has no key yet, and the one-time code is its
// credential. Public, no CSRF, rate-limited, like the token endpoint it stands in for.
$backupLinkRedeemLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'backup_link_redeem', false, true); // fail closed: credential issuance (RATE-001)
$app->post('/api/oauth/backup-link', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\BackupLinkController::class)->redeem($request, $response);
})->add($backupLinkRedeemLimiter);

// An OAIY server's half of linking with a one-time code (DesktopLinkCodeService): it has no key yet,
// and the code is its credential. Public, no CSRF, rate-limited per address and failing closed.
$oaiyLinkRedeemLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'oaiy_link_redeem', false, true); // fail closed: credential issuance (RATE-001)
$app->post('/api/oauth/oaiy-link', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DesktopLinkController::class)->redeem($request, $response);
})->add($oaiyLinkRedeemLimiter);

// Consent support for the SPA /oauth/authorize page. On a split deployment the canonical API-host
// authorization endpoint validates the request, then redirects only to APP_URL's fixed SPA route;
// same-origin deployments continue to serve /oauth/authorize directly from the frontend fallback.
// authorize-info returns what to display; approve (AUTHED FormLogic user + CSRF like every authed
// POST) mints the one-time code and returns the client redirect for the SPA to perform.
$oauthInfoRateLimiter = new RateLimitMiddleware($rateLimiter, 60, 60, 'oauth_info');
$app->get('/oauth/authorize', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)
        ->authorizationPage($request, $response);
})->add($oauthInfoRateLimiter);
$app->get('/oauth/device', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)
        ->devicePage($request, $response);
})->add($oauthInfoRateLimiter);
$app->get('/api/oauth/authorize-info', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->authorizeInfo($request, $response);
})->add($oauthInfoRateLimiter)->add($authOptional);
// Own bucket (was sharing api_key_mgmt's). $authRequired must be added LAST (Slim LIFO) so it runs
// first and sets userId before the rate limiter's keyByUser check.
$oauthApproveRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'oauth_approve', true, true); // fail closed: grant approval (RATE-001)
$app->post('/api/oauth/approve', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->approve($request, $response);
})->add($oauthApproveRateLimiter)->add($authRequired);

// RFC 8628 Device / Interactive MCP Login endpoints (start, browser info/approve, poll/redeem).
$oauthDeviceStartLimiter = new RateLimitMiddleware($rateLimiter, 15, 60, 'oauth_device_start', false, true);
$app->post('/api/oauth/device', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->deviceAuthorize($request, $response);
})->add($oauthDeviceStartLimiter);
$app->post('/api/oauth/device/token', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->deviceToken($request, $response);
})->add($oauthTokenRateLimiter);
$app->get('/api/oauth/device/info', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->deviceInfo($request, $response);
})->add($oauthInfoRateLimiter);
$app->post('/api/oauth/device/approve', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\McpOAuthController::class)->deviceApprove($request, $response);
})->add($oauthApproveRateLimiter)->add($authRequired);

// Billing (pay-as-you-go cloud months via PayPal) — authenticated, own rate-limit bucket.
$billingRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'billing');
$app->group('/api/billing', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\BillingController::class)->status($request, $response);
    });
    $group->post('/orders', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\BillingController::class)->createOrder($request, $response);
    });
    $group->post('/orders/{orderId}/capture', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BillingController::class)->captureOrder($request, $response, $getArgs($request));
    });
})->add($authRequired)->add($billingRateLimiter);

// PayPal webhook (public — PayPal calls it; authenticated by verifying the event signature
// inside the handler). CSRF is skipped automatically for requests without an auth cookie.
$app->post('/api/billing/webhook/paypal', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\BillingController::class)->webhook($request, $response);
})->add(new RateLimitMiddleware($rateLimiter, 120, 60, 'paypal_webhook'));

// External API v1 routes (API key auth). Two groups under one prefix, each with its own
// budgets: this one is the data API (forms, records, flows, app logic), 120/min per address
// before auth and 120/min per key after it; the group after it holds a linked desktop's
// waiting polls, claims and heartbeat, which have budgets of their own so that neither
// side's burst uses up the other's allowance.
$apiRateLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'api_v1');
$apiKeyService = $container->get(ApiKeyService::class);

$app->group('/api/v1', function (RouteCollectorProxy $group) use ($container, $getArgs, $apiKeyService, $rateLimiter, $cloudWriteGate) {
    // Forms (forms:read)
    $formsReadAuth = new ApiKeyMiddleware($apiKeyService, ['forms:read'], $rateLimiter);

    $group->get('/forms', function ($request, $response) use ($container) {
        return $container->get(ExternalApiController::class)->listForms($request, $response);
    })->add($formsReadAuth);

    $group->get('/forms/{formId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->getForm($request, $response, $getArgs($request));
    })->add($formsReadAuth);

    $group->get('/forms/{formId}/fields', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->getFormFields($request, $response, $getArgs($request));
    })->add($formsReadAuth);

    // Response submission (responses:write)
    $responsesWriteAuth = new ApiKeyMiddleware($apiKeyService, ['responses:write'], $rateLimiter);

    $group->post('/forms/{formId}/responses', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->submitResponse($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($responsesWriteAuth);

    $group->post('/forms/{formId}/responses/batch', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->batchSubmitResponses($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($responsesWriteAuth);

    // Response reading (responses:read)
    $responsesReadAuth = new ApiKeyMiddleware($apiKeyService, ['responses:read'], $rateLimiter);

    $group->get('/forms/{formId}/responses', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->listResponses($request, $response, $getArgs($request));
    })->add($responsesReadAuth);

    $group->get('/forms/{formId}/responses/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->getResponse($request, $response, $getArgs($request));
    })->add($responsesReadAuth);

    // Response management (responses:manage)
    $responsesManageAuth = new ApiKeyMiddleware($apiKeyService, ['responses:manage'], $rateLimiter);

    $group->put('/forms/{formId}/responses/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->updateResponse($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($responsesManageAuth);

    $group->delete('/forms/{formId}/responses/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->deleteResponse($request, $response, $getArgs($request));
    })->add($responsesManageAuth);

    // Analytics (responses:read)
    $group->get('/forms/{formId}/analytics', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->analytics($request, $response, $getArgs($request));
    })->add($responsesReadAuth);

    // Webhooks read (webhooks:read)
    $webhooksReadAuth = new ApiKeyMiddleware($apiKeyService, ['webhooks:read'], $rateLimiter);

    $group->get('/forms/{formId}/webhooks', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->listWebhooks($request, $response, $getArgs($request));
    })->add($webhooksReadAuth);

    // Webhooks write (webhooks:write)
    $webhooksWriteAuth = new ApiKeyMiddleware($apiKeyService, ['webhooks:write'], $rateLimiter);

    $group->post('/forms/{formId}/webhooks', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->createWebhook($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($webhooksWriteAuth);

    $group->put('/forms/{formId}/webhooks/{webhookId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->updateWebhook($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($webhooksWriteAuth);

    $group->delete('/forms/{formId}/webhooks/{webhookId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(ExternalApiController::class)->deleteWebhook($request, $response, $getArgs($request));
    })->add($webhooksWriteAuth);

    // FormLogic Flows (flows:read / flows:write) — the headless surface FormLogic Desktop uses:
    // read flows/bindings, poll queued runs, claim (queued→running exactly once), complete,
    // and read/write flow KV. Same owner-scoped controller methods as the session routes
    // (ApiKeyMiddleware sets the userId attribute).
    $flowsReadAuth = new ApiKeyMiddleware($apiKeyService, ['flows:read'], $rateLimiter);
    $flowsWriteAuth = new ApiKeyMiddleware($apiKeyService, ['flows:write'], $rateLimiter);

    $group->get('/flows', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerFlows($request, $response);
    })->add($flowsReadAuth);

    $group->get('/flow-bindings', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerBindings($request, $response);
    })->add($flowsReadAuth);

    $group->get('/flow-runs', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerRuns($request, $response);
    })->add($flowsReadAuth);

    // Run lineage children (extensible-flows plan §14.4): paginated direct children of one
    // run + call-node association — the run-tree UI's fetch-on-expand source.
    $group->get('/flow-runs/{runId}/children', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerRunChildren($request, $response, $getArgs($request));
    })->add($flowsReadAuth);

    // Owner-scoped reserve — FormLogic Desktop's dispatcher reserves event-driven runs here with
    // the SAME idempotency keys the browser dispatcher uses (flow:<binding>:<event key>), so the
    // UNIQUE ledger makes desktop-vs-browser execution exactly-once.
    $group->post('/flow-runs', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->reserveOwnerRun($request, $response);
    })->add($cloudWriteGate)->add($flowsWriteAuth);

    // Owner app custom-logic bundles — lets Desktop apply onConnectorEvent scripts headless.
    $group->get('/app-logic', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->ownerAppLogic($request, $response);
    })->add($flowsReadAuth);

    // The leaf-script profile — FormLogic's own logic semantics as data (OAIY's ScriptProfile:
    // the prelude every expression sees, its sha256, the instruction budget and the
    // formlogic-python/1 contract). A Desktop fetches it so a flow condition means the same thing
    // on its machine as in the browser, instead of running a copy that drifts. Same flows:read
    // gate as /app-logic; ETag + 304, so a five-minute poll transfers it once.
    $group->get('/script-profile', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->ownerScriptProfile($request, $response);
    })->add($flowsReadAuth);

    // Connector→app assignment (audit INT-004/C-13): which ONE app receives a local
    // connector's events. Desktop reads it with its snapshot; ambiguous routing
    // (2+ candidate apps, no assignment) is rejected by runtimes until set here.
    $group->get('/connector-assignments', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listConnectorAssignments($request, $response);
    })->add($flowsReadAuth);

    // Capability introspection (audit SEC-001/C-08): the desktop verifies a member's
    // short-lived connector capability before serving their local loopback commands.
    $group->get('/connector-capabilities/{token}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->introspectCapability($request, $response, $getArgs($request));
    })->add($flowsReadAuth);

    $group->put('/connector-assignments', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->putConnectorAssignment($request, $response);
    })->add($cloudWriteGate)->add($flowsWriteAuth);

    $group->get('/flow-kv', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->ownerGet($request, $response);
    })->add($flowsReadAuth);

    $group->put('/flow-kv', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->ownerPut($request, $response);
    })->add($cloudWriteGate)->add($flowsWriteAuth);

    $group->delete('/flow-kv', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->ownerDelete($request, $response);
    })->add($flowsWriteAuth);

    // Programmatic SoftN & container app backend invocation via API key (`apps:invoke`).
    $appsInvokeAuth = new ApiKeyMiddleware($apiKeyService, ['apps:invoke'], $rateLimiter);
    $group->get('/apps', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->listApps($request, $response);
    })->add($appsInvokeAuth);
    $group->options('/apps/{appId}/invoke', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->preflight($request, $response, $getArgs($request));
    });
    $group->post('/apps/{appId}/invoke', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->invokeApp($request, $response, $getArgs($request));
    })->add($appsInvokeAuth);
    $group->options('/apps/{appId}/routes/{path:.*}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->preflight($request, $response, $getArgs($request));
    });
    $group->map(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], '/apps/{appId}/routes/{path:.*}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->routeApp($request, $response, $getArgs($request));
    })->add($appsInvokeAuth);

    // Programmatic flow execution via API key (`flows:run`).
    $flowsRunAuth = new ApiKeyMiddleware($apiKeyService, ['flows:run'], $rateLimiter);
    $group->post('/flows/{flowId}/run', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->runFlow($request, $response, $getArgs($request));
    })->add($flowsRunAuth);
    $group->post('/apps/{appId}/flows/{slug}/run', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->runAppFlow($request, $response, $getArgs($request));
    })->add($flowsRunAuth);

    // The Aokie plugin's bootstrap and activity (the desktop's waiting lanes are in the link
    // group below). The controller requires aokie:realtime and emits a relink diagnostic when
    // an older key only has connector:relay. Authentication is still strict.
    $aokieRealtimeAuth = new ApiKeyMiddleware($apiKeyService, [], $rateLimiter);

    // Private Desktop/plugin bootstrap. It returns a short-lived plugin-role
    // gateway admission directly and never writes the token to desktop_commands.
    $group->post('/aokie-companion/admission', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->pluginAdmission($request, $response);
    })->add($aokieRealtimeAuth);
    $group->post('/aokie-companion/activity', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->pluginActivity($request, $response);
    })->add($aokieRealtimeAuth);
    $group->post('/aokie-companion/routing-groups/{id}/resolve', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->pluginResolveRouting($request, $response, $getArgs($request));
    })->add($aokieRealtimeAuth);
    $group->post('/aokie-companion/routing-groups/{id}/offers', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AokieCompanionController::class)
            ->pluginQueueOffer($request, $response, $getArgs($request));
    })->add($aokieRealtimeAuth);

    // Encrypted data nodes — N2 Cloud snapshots (docs/FORMLOGIC_DATA_NODES.md §9).
    // Scope: data:snapshot (legacy connector:relay grandfathered for the ENROLMENT
    // tier only during migration). Data-plane operations additionally require the
    // key to resolve to an APPROVED node with an unexpired owner-signed certificate
    // (review FL-001) — the controller enforces both tiers itself, so the middleware
    // authenticates without a scope list.
    $dataNodeAuth = new ApiKeyMiddleware($apiKeyService, [], $rateLimiter);
    $group->get('/data-node/signing-key', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->signingKey($request, $response);
    })->add($dataNodeAuth);
    $group->get('/data-node/eligible-forms', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->eligibleForms($request, $response);
    })->add($dataNodeAuth);
    $group->post('/data-node/snapshots', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->createSnapshot($request, $response);
    })->add($dataNodeAuth);
    $group->get('/data-node/snapshots/{id}/file', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->snapshotFile($request, $response, $getArgs($request));
    })->add($dataNodeAuth);
    $group->delete('/data-node/snapshots/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->deleteSnapshot($request, $response, $getArgs($request));
    })->add($dataNodeAuth);
    $group->post('/data-node/register', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->register($request, $response);
    })->add($dataNodeAuth);
    $group->get('/data-node/self', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->self($request, $response);
    })->add($dataNodeAuth);
    $group->delete('/data-node/self', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->unlink($request, $response);
    })->add($dataNodeAuth);
    $group->post('/data-node/account-backups', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->createAccountBackup($request, $response);
    })->add($dataNodeAuth);
    $group->get('/data-node/account-backups/{id}/payload', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->accountBackupPayload($request, $response, $getArgs($request));
    })->add($dataNodeAuth);
    $group->delete('/data-node/account-backups/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->deleteAccountBackup($request, $response, $getArgs($request));
    })->add($dataNodeAuth);
    // One app or form at a time, for OAIY's FormLogic data page. The backup is fetched and removed
    // through the account-backups routes above: it is staged the same way.
    $sourceBackupLimiter = new RateLimitMiddleware($rateLimiter, 12, 60, 'data_source_backup', true);
    $group->get('/data-node/backup-sources', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->backupSources($request, $response);
    })->add($dataNodeAuth);
    $group->post('/data-node/source-backups', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->createSourceBackup($request, $response);
    })->add($sourceBackupLimiter)->add($dataNodeAuth);
    $group->post('/data-node/restores', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DataNodeController::class)->restoreSource($request, $response);
    })->add($cloudWriteGate)->add($sourceBackupLimiter)->add($dataNodeAuth);

    // AI preferences (plan Phase 2 + section 5.6): the desktop flow runner reads the ACCOUNT
    // OWNER's AI source settings. The controller accepts ai:relay or the grandfathered
    // connector:relay itself, as on the AI relay lane, so the middleware takes no scope list.
    $aiPreferencesAuth = new ApiKeyMiddleware($apiKeyService, [], $rateLimiter);
    $group->get('/ai/preferences', function ($request, $response) use ($container) {
        return $container->get(AIController::class)->preferencesV1($request, $response);
    })->add($aiPreferencesAuth);
})->add($apiRateLimiter);

// A linked desktop's lanes (docs/FORMLOGIC_DESKTOP.md §8): the long polls it keeps open for
// relayed commands, sealed flow runs and the AI tunnel, the queued-run poll, the claims,
// frames and completions that follow them, and its heartbeat. Every lane runs at once. With
// polls held ~25 s an idle desktop sends a few a minute; where they are cut short
// (LongPollBudget under `php -S`) one idle desktop was measured at 113-119 a minute. Counted
// against the data API's budgets the two starved each other: a burst of record writes after
// an offline gap 429'd the relay and flow runs, and a busy call day did the reverse. So these
// routes have budgets of their own, still bounded: 600/min per key after auth
// (`apikey:desktop_link:<id>`) and 1200/min per address before it (two desktops at their full
// budget; it is also the bound on bad-key noise, which is refused before any per-key count).
$desktopLinkRateLimiter = new RateLimitMiddleware($rateLimiter, 1200, 60, 'desktop_link');

$app->group('/api/v1', function (RouteCollectorProxy $group) use ($container, $getArgs, $apiKeyService, $rateLimiter) {
    $desktopLinkAuth = fn (array $scopes): ApiKeyMiddleware => new ApiKeyMiddleware($apiKeyService, $scopes, $rateLimiter, 600, 60, 'desktop_link');
    $linkFlowsReadAuth = $desktopLinkAuth(['flows:read']);
    $linkFlowsWriteAuth = $desktopLinkAuth(['flows:write']);

    // Queued runs for runtime='desktop', which the desktop polls (every 20 s) and claims.
    $group->get('/flow-runs/queued', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerQueuedRuns($request, $response);
    })->add($linkFlowsReadAuth);

    // NOT cloud-gated (audit FL-003 policy): claim/complete/PATCH only FINALIZE work that was
    // already reserved through a gated path — blocking them on lapse would strand in-flight
    // runs/commands mid-execution without preventing any new content.
    $group->post('/flow-runs/{runId}/claim', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->claimOwnerRun($request, $response, $getArgs($request));
    })->add($linkFlowsWriteAuth);

    $group->patch('/flow-runs/{runId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->completeOwnerRun($request, $response, $getArgs($request));
    })->add($linkFlowsWriteAuth);

    // Remote command relay (connector:relay) — the desktop runtime long-polls for pending connector
    // commands its members enqueued, claims one (pending→claimed exactly-once) and completes it.
    $connectorRelayAuth = $desktopLinkAuth(['connector:relay']);

    $group->get('/connector-commands/pending', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->pending($request, $response);
    })->add($connectorRelayAuth);

    $group->post('/connector-commands/{id}/claim', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->claim($request, $response, $getArgs($request));
    })->add($connectorRelayAuth);

    $group->post('/connector-commands/{id}/complete', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->complete($request, $response, $getArgs($request));
    })->add($connectorRelayAuth);

    // Desktop self-unlink. The desktop holds only its scoped flk_ key, so it can't reach the
    // session-auth DELETE /api/desktop-connections/{id}; this lets "Unlink" cut the install off
    // server-side. The calling key identifies the install, so it removes only its OWN connection
    // row + self-revokes that key (least-privilege by construction).
    //
    // Whatever the key may do: it asks for nothing but its own end. This was behind flows:write,
    // which an "AI only" link's key does not hold (DesktopLinkCodeService::SCOPES['ai'] is
    // connector:relay alone), so such a desktop was answered 403 when it disconnected and its
    // key went on working here. A key that is no desktop's has no connection row, and is left
    // as it is.
    $linkOwnAuth = $desktopLinkAuth([]);
    $group->delete('/desktop-connections/self', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->deleteOwnDesktopConnection($request, $response);
    })->add($linkOwnAuth);

    // Desktop heartbeat (ROUTE-001): the linked runtime registers/refreshes its connection row
    // (stable instance id + device name) every 45s over its flk_ key, BOUND to that key. This is
    // the presence signal command targeting resolves against — the desktop's old heartbeat went
    // to the session-auth POST /api/desktop-connections and silently 404'd on /api/v1.
    $group->post('/desktop-connections', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->upsertDesktopConnectionV1($request, $response);
    })->add($connectorRelayAuth);

    // E2E AI relay (plan Phase 1): the desktop publishes its X25519 pubkey, long-polls the
    // AI lane, claims single-flight, streams sealed frames back, and completes (purging all
    // sealed content). Scope: ai:relay, with legacy connector:relay keys grandfathered
    // (plan section 7) -- the controller checks scopes itself, so the middleware
    // authenticates without a required-scope list.
    $desktopAiRelayAuth = $desktopLinkAuth([]);

    $group->post('/desktop-ai/pubkey', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->publishPubkeyV1($request, $response);
    })->add($desktopAiRelayAuth);

    $group->get('/desktop-ai/pending', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->pendingV1($request, $response);
    })->add($desktopAiRelayAuth);

    $group->post('/desktop-ai/{id}/claim', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->claimV1($request, $response, $getArgs($request));
    })->add($desktopAiRelayAuth);

    // (An answer's frames, POST /desktop-ai/{id}/frames, are counted apart: see below this group.)

    $group->get('/desktop-ai/{id}/input', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->inputV1($request, $response, $getArgs($request));
    })->add($desktopAiRelayAuth);

    $group->post('/desktop-ai/{id}/complete', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->completeV1($request, $response, $getArgs($request));
    })->add($desktopAiRelayAuth);

    // E2E flow-run relay (plan Phase 5 section 5.7): the desktop long-polls the sealed flow
    // lane, claims runs single-flight, streams progress frames, and completes (storing a
    // read-once sealed result). Scope: flows:relay, with legacy connector:relay keys
    // grandfathered (plan section 7) — the controller checks scopes itself, so the
    // middleware authenticates without a required-scope list.
    $desktopFlowRelayAuth = $desktopLinkAuth([]);

    $group->get('/desktop-flows/pending', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->pendingV1($request, $response);
    })->add($desktopFlowRelayAuth);

    $group->post('/desktop-flows/{id}/claim', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->claimV1($request, $response, $getArgs($request));
    })->add($desktopFlowRelayAuth);

    $group->post('/desktop-flows/{id}/frames', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->postFrameV1($request, $response, $getArgs($request));
    })->add($desktopFlowRelayAuth);

    $group->post('/desktop-flows/{id}/complete', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->completeV1($request, $response, $getArgs($request));
    })->add($desktopFlowRelayAuth);
})->add($desktopLinkRateLimiter);

// An answer's frames on the AI lane are counted apart from everything else a linked computer sends.
// A chat answer comes back as it is written, a frame for each piece the model streams: 13 to 56 a
// second, measured (809 in 62 seconds, 282 in 5). Counted in the lanes' own budget above, one long
// answer used it up: the frames were refused, and with them the job's outcome and the computer's next
// poll for work, and every job of every app on that computer waited out the minute (contract §0.13).
// In budgets of their own a long answer cannot do that: 6,000 a minute per key
// (`apikey:desktop_ai_frames:<id>`: the fastest answer measured is 3,360 a minute, and a computer
// writes one at a time) and 12,000 per address before it. Each frame is still held to the request's
// own limits (DesktopAiRelayService: claimed by this computer, 4 MiB a frame, 64 MiB a request), and
// App AI stops reading a chat's answer at its length and cancels it (AppAiWorker).
$desktopAiFrameRateLimiter = new RateLimitMiddleware($rateLimiter, 12000, 60, 'desktop_ai_frames');
$app->group('/api/v1', function (RouteCollectorProxy $group) use ($container, $getArgs, $apiKeyService, $rateLimiter) {
    $group->post('/desktop-ai/{id}/frames', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->postFrameV1($request, $response, $getArgs($request));
    })->add(new ApiKeyMiddleware($apiKeyService, [], $rateLimiter, 6000, 60, 'desktop_ai_frames'));
})->add($desktopAiFrameRateLimiter);

// Audit verification route (platform administrators: the first account to sign up may have gone,
// or be the demo's, and walking the chain is expensive)
$app->get('/api/admin/audit/verify', function ($request, $response) use ($container) {
    $auditService = $container->get(AuditService::class);
    $result = $auditService->verifyChain();
    $response->getBody()->write(json_encode($result));
    return $response->withHeader('Content-Type', 'application/json');
})->add($adminRateLimiter)->add($adminGate)->add($authRequired);

// Hosted projects: authentication, CSRF (global), bounded requests and cloud write gate.
$hostingLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'hosted_apps', true, true);
// What an app's own page spends is counted per app, apart from the owner's publishes above: a
// hostile frame could otherwise lock a viewer out of every other app, and of publishing.
$hostingRuntimeLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'hosted_app_runtime', true, true, null, true);
// An owner reading their own app's project (the SoftN app workspace, the hosting panels and the
// editors each read it as they open) has a bucket of its own, so reads never use up the
// installs and publishes the write bucket above is there to bound.
$hostingReadLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'hosted_apps_read', true, true);
$app->post('/api/apps/{id}/compose', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppCompositionController::class)->compose($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->get('/api/apps/{id}/hosting', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\HostedAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->get('/api/apps/{id}/hosting/{download:database}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\HostedAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingLimiter)->add($authRequired);
$app->put('/api/apps/{id}/hosting', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\HostedAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
// The owner's client-engine choice: its own endpoint and its own column, deliberately outside
// PUT /api/apps/{id} (whose settings object is replaced wholesale and replayed by packs, the MCP
// merge and the admin acting-as mirror) and outside AdminActingAsRoutes — owner-only.
$app->put('/api/apps/{id}/engine', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\HostedAppController::class)->engine($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->get('/api/app/{slug}/hosting', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\HostedAppController::class)->runtime($request, $response, $getArgs($request));
})->add($appAccessGate)->add($hostingRuntimeLimiter)->add($authRequired);
$app->post('/api/app/{slug}/actions/{action}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\HostedAppController::class)->runtime($request, $response, $getArgs($request));
})->add($appAccessGate)->add($cloudWriteGate)->add($hostingRuntimeLimiter)->add($authRequired);

// First-party projections only. No change to the app-scoped native data bridge.
// Released suite metadata is public. All workspace state requires an authenticated owner.
$suiteAction = static function (string $operation) use ($container, $getArgs) {
    return static function ($request, $response) use ($operation, $container, $getArgs) {
        return $container->get(\FormLogic\Controllers\SuiteController::class)
            ->handle($request, $response, $operation, $getArgs($request));
    };
};
$browseSuites = static function ($request, $response) use ($getArgs) {
    return (new \FormLogic\Controllers\SuiteDiscoveryController())->browse($response,$getArgs($request)['slug'] ?? null);
};
$app->get('/api/suites', $browseSuites);
$app->get('/api/suites/{slug}', $browseSuites);
foreach (['suite-context'=>'context', 'suite-jobs/{id}'=>'status', 'suite-installations/{id}'=>'home'] as $path=>$operation) {
    $app->get('/api/'.$path, $suiteAction($operation))->add($hostingReadLimiter)->add($authRequired);
}
foreach (['suite-plans'=>'plan', 'suite-plans/{id}/install'=>'install', 'suite-jobs/{id}/retry'=>'retry',
    'suite-installations/{id}/review'=>'review', 'suite-installations/{id}/change-plan'=>'change-plan'] as $path=>$operation) {
    $app->post('/api/'.$path, $suiteAction($operation))->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
}
$app->post('/api/suite-jobs/{id}/cancel', $suiteAction('cancel'))->add($hostingLimiter)->add($authRequired);

// A paired candidate build carries a trusted host rule bundle. A stock guest cannot opt itself in.
if (is_file(__DIR__.'/../src/Services/Handoffs/private/Guest.php')) {
    $app->post('/api/suite-installations/{id}/setup', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\SuiteSetupController::class)
            ->handle($request, $response, $getArgs($request)['id']);
    })->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
    $app->post('/api/suite-handoffs', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\SuiteHandoffController::class)->handle($request,$response);
    })->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
}

$app->get('/api/apps/{id}/workspace', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\WorkspaceController::class)->handle($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->post('/api/apps/{id}/workspace', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\WorkspaceController::class)->handle($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/pilot/count', [\FormLogic\Controllers\WorkspaceController::class, 'count'])
    ->add(new RateLimitMiddleware($rateLimiter, 30, 60, 'pilot_metrics'));

// Native SoftN app administration and isolated application requests.
$app->get('/api/apps/{id}/native', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->put('/api/apps/{id}/native', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
// One media file of the installed app, for its owner's page: a download, an editor, a picture shown.
$app->get('/api/apps/{id}/native/{operation:media}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
// A new SoftN app's first version: the starter project, installed only when nothing is.
$app->post('/api/apps/{id}/native/{operation:starter}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
// Shared app database linking & one-click secondary SoftN API backend creation.
$app->get('/api/apps/{id}/native/{operation:database-link}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->put('/api/apps/{id}/native/{operation:database-link}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/native/{operation:create-api-backend}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/native/{operation:create-management-form}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);

// Unified SQLite Database routes for ANY App (Form Apps AND SoftN Apps): turn Form App forms
// into real SQLite tables, sync schema changes, share across SoftN Apps & Form Apps, link existing
// forms to tables, and scaffold a SoftN App directly on a Form App's SQLite database.
$app->get('/api/apps/{id}/database', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->describe($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->post('/api/apps/{id}/database/enable', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->enable($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/database/sync', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->sync($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->put('/api/apps/{id}/database/link', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->setLink($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/database/link-form', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->linkForm($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/database/attach-forms', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->attachForms($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/database/create-softn-app', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppDatabaseController::class)->createSoftnApp($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
// The app's history of versions, for its owner (NativeAppVersionsController): every version a later
// one replaced, what differs between one and the app as it is, one of its source files, going back
// to it, pinning it and taking it out of the history. Read as the project is read; going back
// installs a version, and a pin or a removal changes what is kept, so each is held to what a
// publish is. None of them is mirrored for an administrator (AdminActingAsRoutes).
$app->get('/api/apps/{id}/native/versions', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppVersionsController::class)->index($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->get('/api/apps/{id}/native/versions/{n:[0-9]{1,9}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppVersionsController::class)->show($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->get('/api/apps/{id}/native/versions/{n:[0-9]{1,9}}/file', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppVersionsController::class)->file($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->post('/api/apps/{id}/native/versions/{n:[0-9]{1,9}}/restore', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppVersionsController::class)->restore($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->put('/api/apps/{id}/native/versions/{n:[0-9]{1,9}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppVersionsController::class)->pin($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->delete('/api/apps/{id}/native/versions/{n:[0-9]{1,9}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppVersionsController::class)->remove($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
// What the app's backend was asked lately, for its owner (NativeAppCallsController): the API
// section's recent calls, which its page asks for again every ten seconds while it is looked at.
// Read as the history is; not mirrored for an administrator (AdminActingAsRoutes).
$app->get('/api/apps/{id}/native/calls', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppCallsController::class)->index($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
// Record maintenance has its own bounded budget; browsing must not consume deployment capacity.
// 180 a minute for each owner (it was 30): the data manager asks again for every sort, search,
// filter and page, and reads then saves a record for each cell edited in place.
$nativeRecordLimiter = new RateLimitMiddleware($rateLimiter, 180, 60, 'native_records', true, true);
$app->map(['GET', 'POST'], '/api/apps/{id}/native/{operation:records}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($nativeRecordLimiter)->add($authRequired);
// The owner's settings for the plugin that sends the app's phone sign-in codes
// (NativePhoneVerification, PluginAppSettings): read as the rest of the app's settings are,
// changed under the budget installs use.
$app->get('/api/apps/{id}/native/{operation:verification}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->map(['PUT', 'DELETE'], '/api/apps/{id}/native/{operation:verification}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($hostingLimiter)->add($authRequired);
// The owner's "AI for this app" (AppAiController): where its AI comes from and its limits, read as the
// rest of its settings are; a test runs a real job, so it has a small budget of its own.
$app->get('/api/apps/{id}/ai', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppAiController::class)->ownerGet($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->put('/api/apps/{id}/ai', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppAiController::class)->ownerPut($request, $response, $getArgs($request));
})->add($hostingLimiter)->add($authRequired);
$appAiTestLimiter = new RateLimitMiddleware($rateLimiter, 10, 3600, 'app_ai_tests', true, true);
$app->post('/api/apps/{id}/ai/test', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppAiController::class)->ownerTest($request, $response, $getArgs($request));
})->add($appAiTestLimiter)->add($authRequired);
// "Use my OAIY": what one of the owner's own computers offers, asked of it now (each listing asks
// the computer, so it has a budget of its own). A listing is asked once and then read until it is
// back (`?listing=`, OaiyComputerController): only the asking counts against that budget. The
// reads, a page's one every second or so until the computer answers, have a wider one.
$appAiListingLimiter = new RateLimitMiddleware($rateLimiter, 60, 3600, 'app_ai_listings', true, true);
$appAiListingReadLimiter = new RateLimitMiddleware($rateLimiter, 240, 60, 'app_ai_listing_reads', true);
$app->get('/api/apps/{id}/ai/{listing:providers|models}', function ($request, $response) use ($container, $getArgs) {
    $args = $getArgs($request);
    $controller = $container->get(\FormLogic\Controllers\AppAiController::class);
    return $args['listing'] === 'providers' ? $controller->ownerProviders($request, $response, $args) : $controller->ownerModels($request, $response, $args);
})->add(function ($request, $handler) use ($appAiListingLimiter, $appAiListingReadLimiter) {
    // Only a request that names a listing by its handle is a read; anything else (none, or `listing[]=…`) is the asking's.
    $listing = $request->getQueryParams()['listing'] ?? null;
    return is_string($listing) && $listing !== ''
        ? $appAiListingReadLimiter->process($request, $handler)
        : $appAiListingLimiter->process($request, $handler);
})->add($authRequired);
$app->get('/api/apps/{id}/ai/test/{job:[a-f0-9]{32}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppAiController::class)->ownerTestResult($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
// The owner's "Payments" (AppPaymentsController): what the app sells, at the owner's prices.
$app->get('/api/apps/{id}/payments', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppPaymentsController::class)->ownerGet($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->put('/api/apps/{id}/payments', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppPaymentsController::class)->ownerPut($request, $response, $getArgs($request));
})->add($hostingLimiter)->add($authRequired);
// The app's data from where it ran before: its database, and the key it was kept under.
$app->post('/api/apps/{id}/native/{operation:import}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->manage($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);

// Sandboxed per-app user file uploads management (owner panel).
$app->get('/api/apps/{id}/native/uploads', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerList($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->post('/api/apps/{id}/native/uploads', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerUpload($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->put('/api/apps/{id}/native/uploads/policy', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerUpdatePolicy($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->post('/api/apps/{id}/native/uploads/bulk-delete', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerBulkDelete($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->patch('/api/apps/{id}/native/uploads/{uploadId:[a-f0-9-]{36}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerUpdateUpload($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
$app->get('/api/apps/{id}/native/uploads/{uploadId:[a-f0-9-]{36}}/download', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerDownload($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->delete('/api/apps/{id}/native/uploads/{uploadId:[a-f0-9-]{36}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->ownerDelete($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);

// SoftN SEO settings, crawlable pages overview, and indexing controls (owner panel).
$app->get('/api/apps/{id}/native/seo', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->ownerGetSeo($request, $response, $getArgs($request));
})->add($hostingReadLimiter)->add($authRequired);
$app->put('/api/apps/{id}/native/seo', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->ownerPutSeo($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($hostingLimiter)->add($authRequired);
// An app's page and its backend calls, for whoever is asking (a member by account, a visitor without
// one by address), in each app apart: a token bucket of 120 that refills at 120 a minute. A busy page
// that goes over is slowed to two calls a second and told how long to wait (`retryAfter`), where a
// fixed minute refused everything, a save included, until the minute ended.
$nativeLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'native_apps', true, true, null, true, false, true);
$app->get('/api/app/{slug}/entry', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->entry($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeLimiter)->add($authOptional);
// A page with the app open asks for its version alone, now and then (`?only=version`), to see whether
// there is a newer one: everyone who has it open does. Counted apart from the app's own calls, so
// many people behind one address asking can never use up what the app's page and backend need; a
// check that is refused is asked again at the page's next turn.
$nativeVersionLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'native_version', true, true, null, true, false, true);
// (Not a static closure: Slim binds a route's middleware to the container, and PHP refuses that of a static one.)
$nativeOrVersionLimiter = function ($request, $handler) use ($nativeLimiter, $nativeVersionLimiter) {
    $probe = ($request->getQueryParams()['only'] ?? '') === 'version';
    return ($probe ? $nativeVersionLimiter : $nativeLimiter)->process($request, $handler);
};
$app->get('/api/app/{slug}/native', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->runtime($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeOrVersionLimiter)->add($authOptional);
// The app's media as one pack, admitted as the project it belongs to is (NativeAppController::mediaPack).
$app->get('/api/app/{slug}/native/media', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->runtime($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeLimiter)->add($authOptional);
$app->post('/api/app/{slug}/native/request', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->runtime($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeLimiter)->add($authOptional);
// A recording FormLogic's own page made for an app, put into words by the site's speech server
// (NativeAppController::listen), admitted as the app's requests are. Each one is a transcription,
// so it has a small budget of its own: 20 a minute for whoever is asking (a member by account, a
// visitor by address), in each app apart, refused with the limiter's 429 and how long to wait.
$listenLimiter = new RateLimitMiddleware($rateLimiter, 20, 60, 'app_listen', true, true, null, true);
$app->post('/api/app/{slug}/native/listen', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->listen($request, $response, $getArgs($request));
})->add($appAccessGate)->add($listenLimiter)->add($authOptional);
// Sandboxed per-app file uploads for running SoftN and built JavaScript apps (gated by AppAccessGateMiddleware).
$nativeUploadWriteLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'native_uploads_write', true, true, null, true);
$nativeUploadReadLimiter = new RateLimitMiddleware($rateLimiter, 240, 60, 'native_uploads_read', true, true, null, true, false, true);
$app->post('/api/app/{slug}/native/uploads', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->runtimeUpload($request, $response, $getArgs($request));
})->add($cloudWriteGate)->add($appAccessGate)->add($nativeUploadWriteLimiter)->add($authOptional);
$app->get('/api/app/{slug}/native/uploads', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->runtimeList($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeUploadReadLimiter)->add($authOptional);
$app->get('/api/app/{slug}/native/uploads/{uploadId:[a-f0-9-]{36}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->runtimeServe($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeUploadReadLimiter)->add($authOptional);
$app->delete('/api/app/{slug}/native/uploads/{uploadId:[a-f0-9-]{36}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppUploadsController::class)->runtimeDelete($request, $response, $getArgs($request));
})->add($appAccessGate)->add($nativeUploadWriteLimiter)->add($authOptional);
// A JavaScript app's built site, file by file (SiteAppController). Its page runs with no origin and
// sends no session, so the address admits the request: a ticket signed for this app and version,
// handed out only by the runtime descriptor above, which rides the gate and the membership checks.
// The gate itself leaves this address open for that reason (AppAccessGateMiddleware::OPEN). One
// page load asks for every chunk, style, picture and font of the build, so it has a budget of its own.
$siteLimiter = new RateLimitMiddleware($rateLimiter, 1200, 60, 'site_files', true, true, null, true, false, true);
$app->get('/api/app/{slug}/site/{ticket}/[{path:.*}]', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\SiteAppController::class)->serve($request, $response, $getArgs($request));
})->add($appAccessGate)->add($siteLimiter);
// FormLogic's wallet for an app that takes payments (NativeAppController::wallet), from the site's own
// sheet, admitted as the app's requests are; its own budget, besides the top-up and code limits it keeps.
$walletLimiter = new RateLimitMiddleware($rateLimiter, 60, 60, 'app_wallet', true, true, null, true);
$app->get('/api/app/{slug}/wallet', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->wallet($request, $response, $getArgs($request));
})->add($appAccessGate)->add($walletLimiter)->add($authOptional);
$app->post('/api/app/{slug}/wallet/{operation:orders|email|confirm}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->wallet($request, $response, $getArgs($request));
})->add($appAccessGate)->add($walletLimiter)->add($authOptional);
// `orders/{orderId}` captures a top-up PayPal approved. `stand-in/{orderId}` approves one at the
// stand-in for PayPal, for a person paying on a development site (AppWalletService::approveStandIn):
// answered 404 unless PAYPAL_BASE_URL names a stand-in and APP_ENV is exactly `development`.
$app->post('/api/app/{slug}/wallet/{operation:orders|stand-in}/{orderId:[A-Za-z0-9-]{1,64}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\NativeAppController::class)->wallet($request, $response, $getArgs($request));
})->add($appAccessGate)->add($walletLimiter)->add($authOptional);

// Plugins' pages and the passes they issue, on the main site (PluginController); a domain's
// session never reaches these. The pass itself is recorded on the plugin's own native route.
$pluginLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'plugins', true);
$app->get('/api/plugins/passes', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\PluginController::class)->passKinds($request, $response);
})->add($authRequired);
$app->get('/api/plugins/{plugin:[a-z0-9][a-z0-9.-]{2,63}}/context', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PluginController::class)->context($request, $response, $getArgs($request));
})->add($pluginLimiter)->add($authRequired);
$app->get('/api/verification/receipts', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\PluginController::class)->receipts($request, $response);
})->add($authRequired);
// The camera check, from the site's own page (CameraCheckController): start and send are limited
// hard, as each try is a chance at a false pass; the page asks where it stands every few seconds.
$cameraCheckLimiter = new RateLimitMiddleware($rateLimiter, 10, 3600, 'camera_check', true);
$cameraCheckPollLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'camera_check_poll', true);
$app->post('/api/camera-checks', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\CameraCheckController::class)->start($request, $response);
})->add($cameraCheckLimiter)->add($authRequired);
$app->post('/api/camera-checks/{id:[a-f0-9]{32}}/pictures', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\CameraCheckController::class)->frames($request, $response, $getArgs($request));
})->add($cameraCheckLimiter)->add($authRequired);
$app->get('/api/camera-checks/{id:[a-f0-9]{32}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\CameraCheckController::class)->status($request, $response, $getArgs($request));
})->add($cameraCheckPollLimiter)->add($authRequired);
$app->delete('/api/camera-checks/{id:[a-f0-9]{32}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\CameraCheckController::class)->cancel($request, $response, $getArgs($request));
})->add($cameraCheckPollLimiter)->add($authRequired);
// A draft an agent asked to publish to the SoftN directory, its owner's approval, and their apps there. A signed-in
// session's, with the CSRF check: an MCP token reaches none of these.
$softnDirectoryLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'softn_directory', true);
$app->get('/api/softn-directory/drafts/{id:[a-f0-9]{32}}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\SoftnDirectoryController::class)->draft($request, $response, $getArgs($request));
})->add($softnDirectoryLimiter)->add($authRequired);
$app->post('/api/softn-directory/drafts/{id:[a-f0-9]{32}}/approve', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\SoftnDirectoryController::class)->approve($request, $response, $getArgs($request));
})->add($softnDirectoryLimiter)->add($authRequired);
$app->get('/api/softn-directory/publications', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\SoftnDirectoryController::class)->publications($request, $response);
})->add($softnDirectoryLimiter)->add($authRequired);
$app->delete('/api/verification/receipts/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\PluginController::class)->revoke($request, $response, $getArgs($request));
})->add($pluginLimiter)->add($authRequired);

// App Admin routes (protected - require authentication + ownership)
$app->group('/api/apps', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(AppController::class)->index($request, $response);
    });
    $group->post('', function ($request, $response) use ($container) {
        return $container->get(AppController::class)->create($request, $response);
    });
    // Batched "apps + their attached forms" listing (same visibility as GET /api/apps)
    // in one round trip. Static path — registered before /{id} so it can never be
    // swallowed by the id route.
    $group->get('/form-usage', function ($request, $response) use ($container) {
        return $container->get(AppController::class)->formUsage($request, $response);
    });
    // What the apps list shows of each app the caller owns beyond the list itself (its SoftN
    // project, database, domain and members), in one round trip. Static path, registered
    // before /{id} for the same reason.
    $group->get('/summary', function ($request, $response) use ($container) {
        return $container->get(AppController::class)->summary($request, $response);
    });
    $group->get('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->show($request, $response, $getArgs($request));
    });
    // Batched App Studio / Management bootstrap: returns app + full forms + flows + bindings +
    // roles + blueprint + versions + domains + active member count in ONE HTTP round trip
    // instead of 9 separate requests.
    $group->get('/{id}/studio-bundle', function ($request, $response) use ($container, $getArgs) {
        $args = $getArgs($request);
        $appId = (string) ($args['id'] ?? '');
        $userId = (string) ($request->getAttribute('userId') ?? '');
        if ($appId === '' || $userId === '') {
            $response->getBody()->write((string) json_encode(['error' => true, 'message' => 'Authentication required']));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }
        $appService = $container->get(AppService::class);
        $appUserService = $container->get(AppUserService::class);
        $appRow = $appService->getApp($appId);
        if (!$appRow) {
            $response->getBody()->write((string) json_encode(['error' => true, 'message' => 'App not found']));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }
        $isOwner = ($appRow['ownerId'] ?? null) === $userId;
        if (!$isOwner) {
            $response->getBody()->write((string) json_encode(['error' => true, 'message' => 'Only the app owner can access Studio management data.']));
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }
        $appPayload = $isOwner
            ? $appRow
            : \FormLogic\Helpers\AppMemberView::forMember($appRow, $userId, $appService, $appUserService);
        if (!is_array($appPayload)) {
            $response->getBody()->write((string) json_encode(['error' => true, 'message' => 'App not found']));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }
        $appPayload['canManage'] = $isOwner;
        $appPayload['canCreateCompanion'] = $isOwner;
        if (!empty($appRow['settings']['softnApp'])) {
            $icon = $container->get(\FormLogic\Services\AppLookService::class)->listIcon($appRow);
            if ($icon !== null) {
                $appPayload['lookIcon'] = $icon;
            }
        }
        $forms = $appService->getAppFormsWithFullForms($appId);
        $roles = $appUserService->getRoles($appId);
        $versions = $appService->listAppVersions($appId);
        $flows = [];
        $bindings = [];
        $blueprint = null;
        $domains = [];
        $memberCount = 0;
        if ($isOwner) {
            $flowService = $container->get(\FormLogic\Services\FlowService::class);
            $flows = $flowService->listFlows($appId);
            $bindings = $flowService->listBindings($appId);
            $domains = $container->get(\FormLogic\Services\AppDomainService::class)->getDomainsForApp($appId, $userId);
            $users = $appUserService->getAppUsers($appId);
            foreach ($users as $u) {
                if (($u['status'] ?? '') !== 'suspended') {
                    $memberCount++;
                }
            }
            $blueprints = $container->get(\FormLogic\Services\BlueprintService::class)->listBlueprints($userId);
            foreach ($blueprints as $bp) {
                if (($bp['appId'] ?? null) === $appId) {
                    $blueprint = $bp;
                    break;
                }
            }
        }
        $response->getBody()->write((string) json_encode([
            'app' => $appPayload,
            'forms' => $forms,
            'flows' => $flows,
            'bindings' => $bindings,
            'roles' => $roles,
            'blueprint' => $blueprint,
            'versions' => $versions,
            'domains' => $domains,
            'memberCount' => $memberCount,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    });
    $group->put('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->update($request, $response, $getArgs($request));
    });
    $group->delete('/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->delete($request, $response, $getArgs($request));
    });
    // One-click companion (e.g. admin console) app over the SAME forms + data.
    $group->post('/{id}/companion', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->createCompanion($request, $response, $getArgs($request));
    });
    // App Studio publish flow: status → published + version bump + history row (owner-only).
    $group->post('/{id}/publish', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->publish($request, $response, $getArgs($request));
    });
    // Publish history, newest first (owner or member).
    $group->get('/{id}/versions', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->versions($request, $response, $getArgs($request));
    });
    // Export the whole app (forms + screens + scripts + roles) as a self-contained pack JSON.
    $group->get('/{id}/export', function ($request, $response) use ($container, $getArgs) {
        return $container->get(PackController::class)->exportApp($request, $response, $getArgs($request));
    });
    // Same, but as a downloadable .formlogic.json attachment (for API users).
    $group->get('/{id}/export/download', function ($request, $response) use ($container, $getArgs) {
        return $container->get(PackController::class)->exportAppDownload($request, $response, $getArgs($request));
    });
    // Signed application package (payload + detached signature + capability review).
    $group->get('/{id}/export/signed', function ($request, $response) use ($container, $getArgs) {
        return $container->get(PackController::class)->exportAppSigned($request, $response, $getArgs($request));
    });
    // Full .formlogic ARCHIVE (ZIP): manifest + pack + quickjs + assets + detached signature.
    $group->get('/{id}/export/package', function ($request, $response) use ($container, $getArgs) {
        return $container->get(PackController::class)->exportAppArchive($request, $response, $getArgs($request));
    });
    // Owner DATA export (Records page): ?format=sqlite (zip of per-form SQLite
    // snapshots + schema.json + uploads) | mysql | mssql (forms as tables,
    // records as rows). Owner-only; refused for the shared demo account.
    $group->get('/{id}/export/data', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppDataExportController::class)->export($request, $response, $getArgs($request));
    });

    // Custom domains (owner-gated). One app → many domains; each verified via DNS TXT.
    $group->get('/{id}/domains', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppDomainController::class)->index($request, $response, $getArgs($request));
    });
    $group->post('/{id}/domains', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppDomainController::class)->create($request, $response, $getArgs($request));
    });
    $group->put('/{id}/domains/{domainId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppDomainController::class)->update($request, $response, $getArgs($request));
    });
    $group->post('/{id}/domains/{domainId}/verify', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppDomainController::class)->verify($request, $response, $getArgs($request));
    });
    $group->delete('/{id}/domains/{domainId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppDomainController::class)->delete($request, $response, $getArgs($request));
    });

    // FormLogic Flows (owner-gated): flow library, event bindings, run history, test runs.
    $group->get('/{id}/flows', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listFlows($request, $response, $getArgs($request));
    });
    $group->post('/{id}/flows', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->createFlow($request, $response, $getArgs($request));
    });
    $group->get('/{id}/flows/{flowId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->getFlow($request, $response, $getArgs($request));
    });
    $group->put('/{id}/flows/{flowId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->updateFlow($request, $response, $getArgs($request));
    });
    $group->delete('/{id}/flows/{flowId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->deleteFlow($request, $response, $getArgs($request));
    });
    // Records a 'running' run log (trigger_event 'test') and returns it; execution is client-side.
    $group->post('/{id}/flows/{flowId}/test-run', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->testRun($request, $response, $getArgs($request));
    });
    $group->get('/{id}/flow-bindings', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listBindings($request, $response, $getArgs($request));
    });
    $group->post('/{id}/flow-bindings', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->createBinding($request, $response, $getArgs($request));
    });
    $group->put('/{id}/flow-bindings/{bindingId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->updateBinding($request, $response, $getArgs($request));
    });
    $group->delete('/{id}/flow-bindings/{bindingId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->deleteBinding($request, $response, $getArgs($request));
    });
    // Run history (paginated, newest first; filter by flowId / bindingId / status).
    $group->get('/{id}/flow-runs', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listRuns($request, $response, $getArgs($request));
    });

    // App form management
    $group->get('/{id}/forms', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->listForms($request, $response, $getArgs($request));
    });
    // linked_record relationship map (outgoing/incoming per form) — owner-scoped. Static
    // segment, so it can never collide with the /{id}/forms/{formId} routes.
    $group->get('/{id}/forms/relations', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->formRelations($request, $response, $getArgs($request));
    });
    $group->post('/{id}/forms', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->addForm($request, $response, $getArgs($request));
    });
    $group->put('/{id}/forms/reorder', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->reorderForms($request, $response, $getArgs($request));
    });
    $group->put('/{id}/forms/{formId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->updateForm($request, $response, $getArgs($request));
    });
    $group->delete('/{id}/forms/{formId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppController::class)->removeForm($request, $response, $getArgs($request));
    });

    // Role management
    $group->get('/{appId}/roles', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->listRoles($request, $response, $getArgs($request));
    });
    $group->post('/{appId}/roles', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->createRole($request, $response, $getArgs($request));
    });
    $group->put('/{appId}/roles/{roleId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->updateRole($request, $response, $getArgs($request));
    });
    $group->delete('/{appId}/roles/{roleId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->deleteRole($request, $response, $getArgs($request));
    });

    // Permission management
    $group->get('/{appId}/roles/{roleId}/permissions', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->getPermissions($request, $response, $getArgs($request));
    });
    $group->put('/{appId}/roles/{roleId}/permissions', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->setPermissions($request, $response, $getArgs($request));
    });

    // User management
    $group->get('/{appId}/users', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->listUsers($request, $response, $getArgs($request));
    });
    $group->put('/{appId}/users/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->updateUser($request, $response, $getArgs($request));
    });
    $group->delete('/{appId}/users/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->removeUser($request, $response, $getArgs($request));
    });

    // Invitation management
    $group->get('/{appId}/invitations', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->listInvitations($request, $response, $getArgs($request));
    });
    $group->post('/{appId}/invitations', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->createInvitation($request, $response, $getArgs($request));
    });
    $group->delete('/{appId}/invitations/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->revokeInvitation($request, $response, $getArgs($request));
    });

    // Accept invitation (just requires platform auth, no app ownership)
    $group->post('/invitations/accept', function ($request, $response) use ($container) {
        return $container->get(AppUserController::class)->acceptInvitation($request, $response);
    });

    // Group management
    $group->get('/{appId}/groups', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->listGroups($request, $response, $getArgs($request));
    });
    $group->post('/{appId}/groups', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->createGroup($request, $response, $getArgs($request));
    });
    $group->put('/{appId}/groups/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->updateGroup($request, $response, $getArgs($request));
    });
    $group->delete('/{appId}/groups/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->deleteGroup($request, $response, $getArgs($request));
    });
    $group->get('/{appId}/groups/{id}/members', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->listGroupMembers($request, $response, $getArgs($request));
    });
    $group->post('/{appId}/groups/{id}/members/{memberId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->addGroupMember($request, $response, $getArgs($request));
    });
    $group->delete('/{appId}/groups/{id}/members/{memberId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppUserController::class)->removeGroupMember($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// Rate limiter for app runtime submissions (30 per minute per IP, same as public submission)
$appSubmissionRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'app_submission');

// Rate limiter for flow-run reserve/complete (60 per minute; keyed by user so IP rotation can't bypass it)
$flowRunRateLimiter = new RateLimitMiddleware($rateLimiter, 60, 60, 'flow_run', true, perApp: true);

// Rate limiter for connector-command enqueue (30 per minute; keyed by user).
$connectorRelayRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'connector_relay', true, perApp: true);

// Owner service-capability issuance is credential minting: keep a tighter
// per-user budget and fail closed if the persistent limiter store is down.
$serviceCapabilityRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'service_capability', true, true);

// Account/workspace service capability for Form/App builders before an app
// slug exists. Subject and Desktop owner are the authenticated account.
$app->post('/api/service-capability', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->mintWorkspaceServiceCapability($request, $response);
})->add($serviceCapabilityRateLimiter)->add($authRequired);

// Desktop connections: the per-user registry of paired FormLogic Desktop installs (upsert on
// desktop_instance_id; owner-only list/delete).
$app->get('/api/desktop-connections', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\FlowController::class)->listDesktopConnections($request, $response);
})->add($authRequired);
$app->post('/api/desktop-connections', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\FlowController::class)->upsertDesktopConnection($request, $response);
})->add($authRequired);
$app->delete('/api/desktop-connections/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FlowController::class)->deleteDesktopConnection($request, $response, $getArgs($request));
})->add($authRequired);

// E2E AI relay, web side (plan Phase 1 + section 7): session auth, a 30/min per-user
// enqueue throttle, and requesting-user enforcement on every {id} route. Envelopes and
// frames are sealed NaCl-box bodies -- the backend only ever relays opaque bytes.
$desktopAiRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'desktop_ai', true);
$app->post('/api/desktop/ai/requests', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->enqueue($request, $response);
})->add($desktopAiRateLimiter)->add($authRequired);
$app->get('/api/desktop/ai/requests/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->getRequest($request, $response, $getArgs($request));
})->add($authRequired);
// A stream holds a PHP worker while it is open: see StreamSlots for the limit on open ones.
$relayStreamRateLimiter = new RateLimitMiddleware($rateLimiter, 120, 60, 'relay_stream', true);
$app->get('/api/desktop/ai/requests/{id}/stream', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->stream($request, $response, $getArgs($request));
})->add($relayStreamRateLimiter)->add($authRequired);
$app->post('/api/desktop/ai/requests/{id}/input', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->postInput($request, $response, $getArgs($request));
})->add($desktopAiRateLimiter)->add($authRequired);
// The browser stopped, or its page closed: the computer is told to stop the turn too.
$app->post('/api/desktop/ai/requests/{id}/cancel', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->cancelRequest($request, $response, $getArgs($request));
})->add($desktopAiRateLimiter)->add($authRequired);
$app->get('/api/desktop/ai/pubkey', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DesktopAiRelayController::class)->getPubkey($request, $response);
})->add($authRequired);

// E2E flow-run relay, web side (plan Phase 5 section 5.7): session auth, a 30/min per-user
// enqueue throttle, and requesting-user enforcement on every {id} route. Envelopes and
// frames are sealed NaCl-box bodies — the backend only ever relays opaque bytes.
$desktopFlowRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'desktop_flow', true);
$app->post('/api/desktop/flows/run', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->enqueue($request, $response);
})->add($desktopFlowRateLimiter)->add($authRequired);
$app->get('/api/desktop/flows/runs/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->getRun($request, $response, $getArgs($request));
})->add($authRequired);
$app->get('/api/desktop/flows/runs/{id}/stream', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->stream($request, $response, $getArgs($request));
})->add($relayStreamRateLimiter)->add($authRequired);
$app->post('/api/desktop/flows/runs/{id}/ack', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopFlowRelayController::class)->acknowledgeResult($request, $response, $getArgs($request));
})->add($authRequired);

// Flow run dispatcher (plan section 5.7): POST /api/flows/{id}/run honors the flow's
// execution_location — 'cloud' runs synchronously in CloudFlowRunner (10/min per-user,
// plan section 7); 'desktop' requires the sealed-envelope passthrough; 'auto' stays
// client-side (typed 409 use_browser_runner). Deliberately NOT inside the cloudWriteGate
// group: a lapsed plan must get the typed flow_credits_exceeded from the allowance check.
$cloudFlowRunRateLimiter = new RateLimitMiddleware($rateLimiter, 10, 60, 'cloud_flow_run', true);
$app->post('/api/flows/{flowId}/run', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FlowRunController::class)->run($request, $response, $getArgs($request));
})->add($cloudFlowRunRateLimiter)->add($authRequired);
// Session-authenticated cross-app proxies for the browser Flow Editor (`native_app_request`, `native_record_action`).
$app->post('/api/flows/internal/native-app-request', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->browserFlowNativeAppRequest($request, $response);
})->add($cloudFlowRunRateLimiter)->add($authRequired);
$app->post('/api/flows/internal/native-record-action', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\ExternalAppApiController::class)->browserFlowNativeRecordAction($request, $response);
})->add($cloudFlowRunRateLimiter)->add($authRequired);

// Server-authoritative flow compilation (RUN-301 first slice, ADR-010): diagnostics +
// canonical IR preview + definition locks for an OWNED flow. Read-only — nothing persists.
$app->post('/api/flows/{flowId}/compile', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\FlowCompileController::class)->compile($request, $response, $getArgs($request));
})->add($authRequired);

// Desktop ops relay (plan Phase 3 section 5.3): account-scoped service/plugin lifecycle
// commands for the linked desktop, enqueued under the reserved connector id 'desktop'.
// Session auth; 30/min per-user throttle on enqueue (plan section 7), read-back rides auth alone.
$desktopOpsRateLimiter = new RateLimitMiddleware($rateLimiter, 30, 60, 'desktop_ops', true);
$app->post('/api/desktop/ops', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\DesktopOpsController::class)->enqueue($request, $response);
})->add($desktopOpsRateLimiter)->add($authRequired);
$app->get('/api/desktop/ops/{id}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\DesktopOpsController::class)->getOp($request, $response, $getArgs($request));
})->add($authRequired);

// Connector routing (ROUTE-001): the owner's session surface for the same connector→app(+desktop)
// assignments the desktop reads over /api/v1 — this is where "which machine runs the phone" gets
// picked when more than one desktop is linked. Owner-scoped by construction (session user = owner).
$app->get('/api/connector-assignments', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\FlowController::class)->listConnectorAssignments($request, $response);
})->add($authRequired);
$app->put('/api/connector-assignments', function ($request, $response) use ($container) {
    return $container->get(\FormLogic\Controllers\FlowController::class)->putConnectorAssignment($request, $response);
})->add($authRequired);

// FormLogic Flows — WORKSPACE scope: app-independent flows owned by the user (auth like
// /api/forms; slug uniqueness per owner enforced in FlowService since MySQL UNIQUE ignores
// the NULL app_id).
$app->group('/api/flows', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listWorkspaceFlows($request, $response);
    });
    $group->post('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->createWorkspaceFlow($request, $response);
    });
    $group->get('/{flowId}/bindings', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listFlowBindingsForFlow($request, $response, $getArgs($request));
    });
    $group->get('/{flowId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->getWorkspaceFlow($request, $response, $getArgs($request));
    });
    $group->put('/{flowId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->updateWorkspaceFlow($request, $response, $getArgs($request));
    });
    $group->delete('/{flowId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->deleteWorkspaceFlow($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// Blueprints (extensible-flows plan §11/§14, Phase 6): the persistent high-level Diagram.
// Owner-scoped session auth like /api/flows; ALL diagram mutations flow through the
// operation-batch commit gateway (revision preconditions, audited inverses) — no direct
// element writes exist by design.
$app->group('/api/blueprints', function (RouteCollectorProxy $group) use ($container, $getArgs) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->list($request, $response);
    });
    $group->post('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->create($request, $response);
    });
    $group->get('/{blueprintId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->get($request, $response, $getArgs($request));
    });
    $group->patch('/{blueprintId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->rename($request, $response, $getArgs($request));
    });
    $group->delete('/{blueprintId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->delete($request, $response, $getArgs($request));
    });
    $group->get('/{blueprintId}/history', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->history($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/undo', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->undo($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/change-sets', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->proposeChangeSet($request, $response, $getArgs($request));
    });
    $group->get('/{blueprintId}/change-sets', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->listChangeSets($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/change-sets/{changeSetId}/approve', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->approveChangeSet($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/change-sets/{changeSetId}/discard', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->discardChangeSet($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/materialize', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->materialize($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/operations/validate', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->validateOperations($request, $response, $getArgs($request));
    });
    $group->post('/{blueprintId}/operations/commit', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\BlueprintController::class)->commitOperations($request, $response, $getArgs($request));
    });
})->add($cloudWriteGate)->add($authRequired);

// Owner-wide run history + queued/claim/complete across every flow the user owns (workspace +
// app flows) — the same lifecycle FormLogic Desktop drives over /api/v1 with an API key.
$app->group('/api/flow-runs', function (RouteCollectorProxy $group) use ($container, $getArgs, $flowRunRateLimiter) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerRuns($request, $response);
    });
    $group->get('/queued', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->listOwnerQueuedRuns($request, $response);
    });
    $group->post('/{runId}/claim', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->claimOwnerRun($request, $response, $getArgs($request));
    })->add($flowRunRateLimiter);
    $group->patch('/{runId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->completeOwnerRun($request, $response, $getArgs($request));
    })->add($flowRunRateLimiter);
})->add($cloudWriteGate)->add($authRequired);

// Flow KV storage (owner surface): GET one entry / list a scope, PUT upsert, DELETE one key.
$app->group('/api/flow-kv', function (RouteCollectorProxy $group) use ($container, $flowRunRateLimiter) {
    $group->get('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->ownerGet($request, $response);
    });
    $group->put('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->ownerPut($request, $response);
    })->add($flowRunRateLimiter);
    $group->delete('', function ($request, $response) use ($container) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->ownerDelete($request, $response);
    })->add($flowRunRateLimiter);
})->add($cloudWriteGate)->add($authRequired);

// App Runtime routes (public-facing, auth required for most)
$app->group('/api/app/{slug}', function (RouteCollectorProxy $group) use ($container, $getArgs, $authRequired, $authOptional, $publicFormRateLimiter, $appLookRateLimiter, $appSubmissionRateLimiter, $flowRunRateLimiter, $connectorRelayRateLimiter, $serviceCapabilityRateLimiter, $cloudWriteGate, $reportRateLimiter) {
    // PWA manifest (public, no auth)
    $group->get('/manifest.json', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->manifest($request, $response, $getArgs($request));
    });

    // A SoftN app's icon at a size, its share image, or its SVG icon (AppLookController::image):
    // public, for the apps the manifest is served for, a draft's to its owner.
    $group->get('/look/{name}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppLookController::class)->image($request, $response, $getArgs($request));
    })->add($appLookRateLimiter)->add($authOptional);

    // What the sign-in and sign-up pages show of the app (public, for the apps the manifest is served for).
    $group->get('/welcome', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->welcome($request, $response, $getArgs($request));
    })->add($publicFormRateLimiter)->add($authOptional);

    // Signed client app manifest for the native runtime (public metadata only).
    $group->get('/client-manifest', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\AppManifestController::class)->clientManifest($request, $response, $getArgs($request));
    });

    // App config + forms + permissions (auth required)
    $group->get('', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->getApp($request, $response, $getArgs($request));
    })->add($authRequired);

    // User permissions
    $group->get('/my-permissions', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->getMyPermissions($request, $response, $getArgs($request));
    })->add($authRequired);

    // Recent submissions across every form the member can VIEW (app-wide activity feed).
    $group->get('/activity', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->activity($request, $response, $getArgs($request));
    })->add($authRequired);

    // Membership status + self-registration (does NOT require membership)
    $group->get('/membership', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->membership($request, $response, $getArgs($request));
    })->add($authRequired);
    $group->post('/join', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->join($request, $response, $getArgs($request));
    })->add($authRequired);

    // Form in app context
    $group->get('/forms/{formId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->getForm($request, $response, $getArgs($request));
    })->add($authRequired);

    // Linked record lookup
    $group->get('/forms/{formId}/lookup', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->lookupRecords($request, $response, $getArgs($request));
    })->add($authRequired);

    // Run a no-code report (read-only SELECT; POST carries the report spec). Whitelisted for the demo.
    $group->post('/reports/run', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->runReport($request, $response, $getArgs($request));
    })->add($reportRateLimiter)->add($authRequired);

    // Batch: run many specs in one round (a widget dashboard fetches all its charts at once).
    $group->post('/reports/run-batch', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->runReportBatch($request, $response, $getArgs($request));
    })->add($reportRateLimiter)->add($authRequired);

    // FormLogic Flows runtime: enabled definitions + bindings for the browser runner (member-gated;
    // no owner-only fields), and the reserve-first run log (rate-limited like reports run).
    $group->get('/flows', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->runtimeFlows($request, $response, $getArgs($request));
    })->add($authRequired);
    $group->post('/flow-runs', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->reserveRun($request, $response, $getArgs($request));
    })->add($flowRunRateLimiter)->add($authRequired);
    $group->patch('/flow-runs/{runId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->completeRun($request, $response, $getArgs($request));
    })->add($flowRunRateLimiter)->add($authRequired);
    // Queued-run lifecycle: list claimable runs, then claim one (queued→running exactly once;
    // 409 when another runtime — browser tab or FormLogic Desktop — got there first).
    $group->get('/flow-runs/queued', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->queuedRuns($request, $response, $getArgs($request));
    })->add($authRequired);
    $group->post('/flow-runs/{runId}/claim', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowController::class)->claimRun($request, $response, $getArgs($request));
    })->add($flowRunRateLimiter)->add($authRequired);
    // Flow KV (runtime surface): the app-shared store, member-gated + rate-limited like flow-runs.
    $group->get('/flow-kv', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->runtimeGet($request, $response, $getArgs($request));
    })->add($flowRunRateLimiter)->add($authRequired);
    $group->put('/flow-kv', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\FlowKvController::class)->runtimePut($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($flowRunRateLimiter)->add($authRequired);

    // Remote command relay (web side): a member enqueues a connector command for the owner's paired
    // desktop runtime (member + connector.<id>.<command> grant gated), and reads the result back.
    $group->post('/connector-commands', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->enqueue($request, $response, $getArgs($request));
    })->add($connectorRelayRateLimiter)->add($authRequired);
    $group->get('/connector-commands/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->getCommand($request, $response, $getArgs($request));
    })->add($authRequired);

    // Local-loopback capability mint (audit SEC-001/C-08): the browser fetches a
    // short-lived, role-derived capability the DESKTOP verifies before serving this
    // member's local connector commands — local and relay enforce ONE grant model.
    $group->post('/connector-capability', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->mintCapability($request, $response, $getArgs($request));
    })->add($connectorRelayRateLimiter)->add($authRequired);

    // Owner-only ChatGPT Codex service pilot. This token does not depend on an
    // installed connector and is accepted only after Desktop pairing + strict
    // cloud introspection on the three read/assistant routes.
    $group->post('/service-capability', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ConnectorCommandController::class)->mintServiceCapability($request, $response, $getArgs($request));
    })->add($serviceCapabilityRateLimiter)->add($authRequired);

    // Typed service.invoke for pack-owned sandboxed screens (plan §8.3, APP-503):
    // only operations named in the controller's registry exist; each declares its
    // permission, connector binding, input cap and projection. Read-only in v1.
    $group->post('/service-invoke/{operationId}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(\FormLogic\Controllers\ServiceInvokeController::class)->invoke($request, $response, $getArgs($request));
    })->add($connectorRelayRateLimiter)->add($authRequired);

    // File upload for app forms — gated on the form owner's cloud access.
    $group->post('/forms/{formId}/upload', function ($request, $response) use ($container, $getArgs) {
        return $container->get(FileController::class)->appUpload($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($authRequired);

    // Response CRUD
    $group->post('/forms/{formId}/responses', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->createResponse($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($appSubmissionRateLimiter)->add($authRequired);

    $group->post('/phone-appointment', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->phoneAppointment(
            $request, $response, $getArgs($request), $container->get(\FormLogic\Services\NativeAppService::class)
        );
    })->add($cloudWriteGate)->add($appSubmissionRateLimiter)->add($authRequired);

    // Offline sync: flush a batch of queued submissions in one request (idempotent per key).
    $group->post('/sync/batch', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->syncBatch($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($appSubmissionRateLimiter)->add($authRequired);

    $group->get('/forms/{formId}/responses', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->listResponses($request, $response, $getArgs($request));
    })->add($authRequired);

    // Export responses (CSV) — gated on the export_responses permission.
    $group->get('/forms/{formId}/export', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->exportResponses($request, $response, $getArgs($request));
    })->add($authRequired);

    // Aggregate analytics — gated on the view_analytics permission.
    $group->get('/forms/{formId}/analytics', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->analytics($request, $response, $getArgs($request));
    })->add($authRequired);

    $group->get('/forms/{formId}/responses/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->getResponseById($request, $response, $getArgs($request));
    })->add($authRequired);

    // Related records (inverse relations)
    $group->get('/forms/{formId}/responses/{id}/related', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->getRelatedRecords($request, $response, $getArgs($request));
    })->add($authRequired);

    $group->put('/forms/{formId}/responses/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->updateResponseById($request, $response, $getArgs($request));
    })->add($cloudWriteGate)->add($authRequired);

    $group->delete('/forms/{formId}/responses/{id}', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->deleteResponseById($request, $response, $getArgs($request));
    })->add($authRequired);

    // Bulk clear (Device Setup 'start fresh'): every record of one form in
    // ONE operation — permission-gated inside (delete + view-all required).
    $group->delete('/forms/{formId}/responses', function ($request, $response) use ($container, $getArgs) {
        return $container->get(AppPublicController::class)->clearFormResponses($request, $response, $getArgs($request));
    })->add($authRequired);
})->add($appAccessGate);

// Clean HTML subpage URLs on custom domains (e.g. https://mysite.com/about.html, /docs/guide.html)
// registered last and explicitly excluding /api/* and platform runtime prefixes so API/frame routes
// serving .html files (e.g. /api/app/{slug}/site/{ticket}/index.html) are never hijacked.
$app->get('/{page:(?!api/|hosted-runtime/|extensions/|app-editors/|zipp/|\.well-known/).+\.html?}', function ($request, $response) use ($container, $getArgs) {
    return $container->get(\FormLogic\Controllers\AppLookController::class)->sharePage($request, $response, [
        'page' => (string) ($getArgs($request)['page'] ?? ''),
    ]);
})->add(function ($request, $handler) use ($appLookRateLimiter) {
    return \FormLogic\Controllers\AppLookController::isPreviewBot($request->getHeaderLine('User-Agent'))
        ? $appLookRateLimiter->process($request, $handler)
        : $handler->handle($request);
});

// Run app
$app->run();
