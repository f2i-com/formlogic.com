<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Suite-only requests whose receiving picker depends on the exact selected source. */
final class MatchedInbox
{
    public static function supports(string $id): bool
    {
        return SuiteFlags::reviewInbox() && (isset(HireInbox::CONSENT[$id]) || isset(DutyReview::PLANS[$id]));
    }

    public static function consent(string $id): string
    {
        PolicyFailure::check(self::supports($id));
        return HireInbox::CONSENT[$id]??'confirmedDuty';
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        return isset(DutyReview::PLANS[$id]) ? DutyReview::recipe($id) : HireInbox::recipe($id);
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id));
        return isset(DutyReview::PLANS[$id]) ? DutyReview::rows($db,$id,$source,$key,$exact,$from)
            : HireInbox::rows($db,$id,$source,$key,$exact,$from);
    }
}
