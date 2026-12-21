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
        if (isset(MembershipInbox::PLANS[$id]) || isset(PrivateSupportInbox::PLANS[$id])) return MembershipInbox::available();
        if (isset(VacancyInbox::PLANS[$id])) return VacancyInbox::available();
        if (isset(HandoffInbox::PLANS[$id])) return HandoffInbox::available();
        return SuiteFlags::reviewInbox() && self::registered($id);
    }

    public static function registered(string $id): bool
    {
        return isset(PrivateSupportInbox::PLANS[$id]) || isset(MembershipInbox::PLANS[$id]) || isset(SlotInbox::PLANS[$id]) || isset(SupplyInbox::PLANS[$id]) || isset(HireInbox::CONSENT[$id])
            || isset(DutyReview::PLANS[$id]) || isset(VacancyInbox::PLANS[$id]) || isset(HandoffInbox::PLANS[$id]);
    }

    public static function consent(string $id): string
    {
        PolicyFailure::check(self::supports($id));
        if (isset(MembershipInbox::PLANS[$id]) || isset(PrivateSupportInbox::PLANS[$id])) return 'confirmedPrivate';
        if (isset(SlotInbox::PLANS[$id])) return 'confirmedSlot';
        if (isset(VacancyInbox::PLANS[$id])) return 'confirmedVacancy';
        if (isset(HandoffInbox::PLANS[$id])) return 'confirmedHandoff';
        if (isset(SupplyInbox::PLANS[$id])) return SupplyInbox::consent($id);
        return HireInbox::CONSENT[$id]??'confirmedDuty';
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        if (isset(VacancyInbox::PLANS[$id])) return VacancyInbox::recipe($id);
        if (isset(HandoffInbox::PLANS[$id])) return HandoffInbox::recipe($id);
        if (isset(PrivateSupportInbox::PLANS[$id])) return PrivateSupportInbox::recipe($id);
        if (isset(MembershipInbox::PLANS[$id])) return MembershipInbox::recipe($id);
        if (isset(SlotInbox::PLANS[$id])) return SlotInbox::recipe($id);
        if (isset(SupplyInbox::PLANS[$id])) return SupplyInbox::recipe($id);
        return isset(DutyReview::PLANS[$id]) ? DutyReview::recipe($id) : HireInbox::recipe($id);
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id));
        if (isset(VacancyInbox::PLANS[$id])) return VacancyChoices::rows($db,$id,$source,$key,$exact,$from);
        if (isset(HandoffInbox::PLANS[$id])) return HandoffChoices::rows($db,$id,$source,$key,$exact,$from);
        if (isset(PrivateSupportInbox::PLANS[$id])) return PrivateSupportInbox::rows($db,$id,$source,$key,$exact);
        if (isset(MembershipInbox::PLANS[$id])) return MembershipInbox::rows($db,$id,$source,$key,$exact);
        if (isset(SlotInbox::PLANS[$id])) return SlotInbox::rows($db,$id,$source,$key,$exact,$from);
        if (isset(SupplyInbox::PLANS[$id])) return SupplyInbox::rows($db,$id,$source,$key,$exact,$from);
        return isset(DutyReview::PLANS[$id]) ? DutyReview::rows($db,$id,$source,$key,$exact,$from)
            : HireInbox::rows($db,$id,$source,$key,$exact,$from);
    }
}
