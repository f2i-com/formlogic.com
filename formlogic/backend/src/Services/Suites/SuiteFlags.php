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

    public static function financeReview(): bool
    {
        return Environment::get('SUITES_FINANCE_REVIEW') === '1' && self::reviewInbox();
    }

    public static function assetReview(): bool
    {
        return Environment::get('SUITES_ASSET_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function rosterReview(): bool
    {
        return Environment::get('SUITES_ROSTER_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function serviceReview(): bool
    {
        return Environment::get('SUITES_SERVICE_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function mediaReview(): bool
    {
        return Environment::get('SUITES_MEDIA_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function sourcingReview(): bool
    {
        return Environment::get('SUITES_SOURCING_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function supplementalReview(): bool
    {
        return Environment::get('SUITES_SUPPLEMENTAL_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function releaseReview(): bool
    {
        return Environment::get('SUITES_RELEASE_REVIEW') === '1' && self::reviewInbox() && self::privateLookups();
    }

    public static function requireInstall(): void
    {
        SuiteFailure::check(self::install(), 'suite_install_paused', 403);
    }
}
