<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Services\NativeAppService;
use FormLogic\Support\Environment;

final class SuiteFlags
{
    public static function discover(): bool
    {
        return Environment::get('SUITES_DISCOVERY') === '1';
    }

    public static function install(): bool
    {
        return Environment::get('SUITES_INSTALL') === '1' && !NativeAppService::hasSandboxRootOverrides();
    }

    public static function delivery(): bool
    {
        return Environment::get('SUITES_DELIVERY') === '1' && !NativeAppService::hasSandboxRootOverrides();
    }

    public static function reviewInbox(): bool
    {
        return Environment::get('SUITES_REVIEW_INBOX') === '1' && self::delivery();
    }

    public static function extraLookups(): bool
    {
        return Environment::get('SUITES_EXTRA_LOOKUPS') === '1' && self::delivery();
    }

    public static function privateLookups(): bool
    {
        return Environment::get('SUITES_PRIVATE_LOOKUPS') === '1' && self::extraLookups();
    }

    public static function requireInstall(): void
    {
        SuiteFailure::check(self::install(), 'suite_install_paused', 403);
    }
}
