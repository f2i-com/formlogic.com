<?php
declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Constants\AppPermissions;

/** Trial host adapter. The browser chooses a nominee only. App, actor and owner come from the admitted request. */
final class SupervisorBinding
{
    public static function bind(NativeAppService $native, AppUserService $users, array $app, array $identity,
        string $method, string $path, mixed $body): array
    {
        if ($method !== 'POST' || !preg_match('~^/api/supervision/([A-Za-z0-9_-]{1,80})$~D', $path, $m)) return $identity;
        $appId = $app['id'];
        $manifest = $native->installedManifest($appId);
        if (($manifest['id'] ?? '') !== 'fl-111-mine-shift-handover' || ($manifest['version'] ?? '') !== '1.0.2') return $identity;
        $who = $identity['formlogic'] ?? [];
        $owner = $app['ownerId'];
        $user = $who['userId'] ?? '';
        $deny = static function (): never { throw new \RuntimeException('Supervisor authorisation required', 403); };
        if (($who['appId'] ?? '') !== $appId || !$user || !$owner || !is_array($body)) $deny();
        $op = $body['operation'] ?? '';
        $binding = ['app'=>$appId, 'owner'=>$owner, 'action'=>$m[1], 'actor'=>$user, 'operation'=>$op];
        if (in_array($op, ['grant', 'revoke', 'status'], true)) {
            if ($owner !== $user || ($who['roleId'] ?? '') !== 'owner') $deny();
            $target = $body['reviewerId'] ?? null;
        } elseif (in_array($op, ['preview', 'resolve'], true)) {
            $target = $user;
        } else {
            $deny();
        }
        if (!in_array($op, ['revoke','status'], true)) {
            if (!is_string($target) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $target) || $target === $owner) $deny();
            $member = $users->getAppUser($appId, $target);
            if (!$member || $member['status'] !== 'active' || $member['appId'] !== $appId || $member['userId'] !== $target
                || empty($member['id']) || empty($member['roleId']) || $member['roleId'] === 'owner'
                || !$users->roleBelongsToApp($member['roleId'], $appId)
                || ($target === $user && $member['roleId'] !== ($who['roleId'] ?? ''))
                || !$users->hasPermission($appId, $target, AppPermissions::VIEW_ALL_RESPONSES)
                || !$users->hasPermission($appId, $target, AppPermissions::EDIT_RESPONSES)) $deny();
            $binding += ['reviewer'=>$target, 'member'=>$member['id'], 'role'=>$member['roleId']];
        }
        $identity['formlogic']['criticalReview'] = $binding;
        return $identity;
    }
}
