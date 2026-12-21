<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Services\Workspace\MiningContract;

/** Shared by the operator inventory and the owner view. These descriptions never grant access. */
final class SuiteReadiness
{
    public static function describe(string $id, array $route, array $versions, bool $reviewed): array
    {
        $blueprint=SuiteBlueprint::all()[$id] ?? [];
        $expected=$blueprint['requiredVersions'] ?? $route['requiredVersions'] ?? [];
        $matching=$reviewed && !empty($versions['source']) && !empty($versions['destination'])
            && $expected===$versions;
        $reason=$route['reason'] ?? '';
        $type=$route['workflow'] ?? null;
        $active=!empty($route['enabled']);
        $independent=$blueprint['independent'] ?? false;
        if (!$blueprint && !empty($route['recipe'])) {
            $independent=!empty(MiningContract::recipes()[$route['recipe']]['requiresReviewer']);
        }
        $operation=match ($type) {
            'lookup'=>'Read selected fields',
            'review'=>'Send for review',
            'return'=>'Record a return',
            'native'=>'Run an approved action',
            default=>'Setup unavailable',
        };
        $reviewer=$independent ? ($type==='lookup'?'Named reader':'Another authorised member') :
            ($type==='lookup'?'Owner approval':'Owner or authorised operator');
        $remedy=match (true) {
            $reason==='access_required'=>'Check both app memberships and their business and site.',
            $reason==='suite_not_active'=>'Resume the suite to use this connection.',
            $reason==='suite_rollout_restricted'=>'Ask the administrator to check pilot access for this site and selection.',
            $reason==='release_not_reviewed'=>'Ask an administrator to verify the suite release.',
            $reason==='extension_unqualified'=>'This experiment is unavailable. Use the apps independently.',
            !$matching || $reason==='adapter_version_unavailable'=>'Review the installed app versions and run a compatible upgrade.',
            $reason==='suite_delivery_paused'=>'Connections are paused on this host. You can keep using your apps.',
            in_array($reason,['adapter_revision_changed','instance_changed','suite_scope_changed'],true)=>
                'Repair the suite and check the updated mapping before approving it.',
            !empty($route['failed'])=>'Check the delivery history and reconcile the failed request before retrying.',
            !empty($route['pending'])=>'Open pending requests to check the next decision.',
            $active=>'Review access or withdraw it in connection settings.',
            in_array($route['state'] ?? '',['expired','revoked'],true)=>'Review the current fields before granting new access.',
            empty($route['ready'])=>'Ask the administrator to check this workflow and its feature settings.',
            $independent && $type!=='lookup'=>'Choose a second member with access to both apps. Invite one first if needed.',
            $type==='lookup'=>'Select the record and approve read access for a limited period.',
            default=>'Check the matching records and approve only the fields you need.',
        };
        return ['installedVersions'=>$versions,'requiredVersions'=>$expected,'releaseMatch'=>$matching,
            'reviewer'=>$reviewer,'requiresReviewer'=>$independent && $type!=='lookup','operation'=>$operation,'remedy'=>$remedy,
            'grantStatus'=>$active?'active':(in_array($route['state'] ?? '',['expired','revoked','paused','read'],true)
                ? $route['state'] : ($reason==='approval_required'?'awaiting_permission':'unconfirmed'))];
    }
}
