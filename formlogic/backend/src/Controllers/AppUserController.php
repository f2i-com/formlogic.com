<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Services\AppUserService;
use FormLogic\Services\AppService;
use FormLogic\Services\AuditService;
use FormLogic\Services\EmailService;
use FormLogic\Services\RateLimiter;
use FormLogic\Constants\AppPermissions;
use FormLogic\Helpers\IpResolver;
use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Support\AdminActingLimits;
use FormLogic\Support\AfterResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AppUserController
{
    use JsonResponseTrait;

    private AppUserService $appUserService;
    private AppService $appService;
    private ?AuditService $auditService;
    private ?EmailService $emailService;
    /** Counts invitation emails against EmailService::USER_MAIL_LIMITS; without it they are not limited. */
    private ?RateLimiter $mailLimiter;

    public function __construct(AppUserService $appUserService, AppService $appService, ?AuditService $auditService = null, ?EmailService $emailService = null, ?RateLimiter $mailLimiter = null)
    {
        $this->appUserService = $appUserService;
        $this->appService = $appService;
        $this->auditService = $auditService;
        $this->emailService = $emailService;
        $this->mailLimiter = $mailLimiter;
    }

    private function requireAuth(Request $request): ?string
    {
        $userId = $request->getAttribute('userId');
        return $userId ?: null;
    }

    private function requirePermission(string $appId, string $userId, string $permission): bool
    {
        return $this->appUserService->hasPermission($appId, $userId, $permission);
    }

    /** A name that isn't text is refused here, before it reaches a typed model or a SQL parameter. */
    private function nameRefusal(Response $response, mixed $data, string $what, bool $required): ?Response
    {
        $name = is_array($data) ? ($data['name'] ?? null) : null;
        $missing = $name === null || $name === '';
        if ($missing ? $required : !is_string($name)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => "{$what} name is required"], 400);
        }
        $description = is_array($data) ? ($data['description'] ?? null) : null;
        if ($description !== null && !is_string($description)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => "{$what} description must be text"], 400);
        }
        return null;
    }

    /** A name already in use is the person's to change. A database error's text is never theirs to read. */
    private function saveFailure(Response $response, \Exception $e, string $what): Response
    {
        if (!$e instanceof \PDOException) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '23000') {
            return $this->jsonResponse($response, ['error' => true, 'code' => 'name_taken', 'message' => "This app already has a {$what} with that name"], 409);
        }
        return $this->jsonResponse($response, ['error' => true, 'message' => 'An unexpected error occurred'], 500);
    }

    // Roles

    public function listRoles(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_ROLES)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $roles = $this->appUserService->getRoles($appId);
        return $this->jsonResponse($response, ['roles' => $roles]);
    }

    public function createRole(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_ROLES)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $data = $request->getParsedBody();
        if ($refused = $this->nameRefusal($response, $data, 'Role', true)) {
            return $refused;
        }

        try {
            $role = $this->appUserService->createRole($appId, $data);
            $this->audit($request, 'role.create', 'role', $role['id'] ?? '', ['appId' => $appId]);
            return $this->jsonResponse($response, ['role' => $role], 201);
        } catch (\Exception $e) {
            return $this->saveFailure($response, $e, 'role');
        }
    }

    public function updateRole(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_ROLES)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->roleBelongsToApp($args['roleId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Role not found'], 404);
        }

        $data = $request->getParsedBody() ?? [];
        if ($refused = $this->nameRefusal($response, $data, 'Role', false)) {
            return $refused;
        }

        try {
            $this->appUserService->updateRole($args['roleId'], $data);
            $this->audit($request, 'role.update', 'role', $args['roleId'], ['appId' => $appId]);
            $roles = $this->appUserService->getRoles($appId);
            return $this->jsonResponse($response, ['roles' => $roles]);
        } catch (\Exception $e) {
            return $this->saveFailure($response, $e, 'role');
        }
    }

    public function deleteRole(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_ROLES)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->roleBelongsToApp($args['roleId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Role not found'], 404);
        }

        if (AdminActingLimits::acting($request) && ($this->appService->getApp($appId)['settings']['defaultRoleId'] ?? null) === $args['roleId']) {
            return $this->jsonResponse($response, ['error' => true, 'code' => AdminActingLimits::CODE, 'message' => 'Who can join an app is the owner\'s to change'], 403);
        }

        try {
            $this->appUserService->deleteRole($args['roleId'], $userId);
            $this->audit($request, 'role.delete', 'role', $args['roleId'], ['appId' => $appId]);
            return $this->jsonResponse($response, ['success' => true, 'message' => 'Role deleted']);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    // Permissions

    public function getPermissions(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_ROLES)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->roleBelongsToApp($args['roleId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Role not found'], 404);
        }

        $permissions = $this->appUserService->getRolePermissions($args['roleId']);
        return $this->jsonResponse($response, ['permissions' => $permissions]);
    }

    public function setPermissions(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_ROLES)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->roleBelongsToApp($args['roleId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Role not found'], 404);
        }

        $data = $request->getParsedBody();
        if (!isset($data['permissions']) || !is_array($data['permissions'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'permissions array is required'], 400);
        }

        if (AdminActingLimits::acting($request) && AdminActingLimits::widensRole($data['permissions'], $this->appUserService->getRolePermissions($args['roleId']))) {
            return $this->jsonResponse($response, ['error' => true, 'code' => AdminActingLimits::CODE, 'message' => 'Giving a role access to other people\'s records is the owner\'s to do'], 403);
        }

        try {
            $actorIsOwner = $this->appUserService->isAppOwner($appId, $userId);
            $this->appUserService->setRolePermissions($args['roleId'], $data['permissions'], $actorIsOwner);
            $this->audit($request, 'permission.update', 'role', $args['roleId'], ['appId' => $appId]);
            $permissions = $this->appUserService->getRolePermissions($args['roleId']);
            return $this->jsonResponse($response, ['permissions' => $permissions]);
        } catch (\Exception $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    // Users

    public function listUsers(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $users = $this->appUserService->getAppUsers($appId);
        return $this->jsonResponse($response, ['users' => $users, 'count' => count($users)]);
    }

    public function updateUser(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $data = $request->getParsedBody() ?? [];

        if (!$this->appUserService->appUserBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }

        if (isset($data['roleId']) && !$this->appUserService->roleBelongsToApp($data['roleId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Role not found'], 404);
        }

        if (isset($data['status'])) {
            $allowedStatuses = ['active', 'suspended'];
            if (!in_array($data['status'], $allowedStatuses, true)) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'Invalid status. Allowed: active, suspended'], 400);
            }
        }

        if (AdminActingLimits::acting($request) && $this->appUserService->changeShowsRecords($args['id'], $data)) {
            return $this->jsonResponse($response, ['error' => true, 'code' => AdminActingLimits::CODE, 'message' => 'Giving a member access to other people\'s records is the owner\'s to do'], 403);
        }

        try {
            $this->appUserService->updateAppUser($args['id'], $data, $userId, $appId);
            $this->audit($request, 'user.update', 'app', $appId, array_filter([
                'appUserId' => $args['id'],
                'roleId' => $data['roleId'] ?? null,
                'status' => $data['status'] ?? null,
            ], static fn ($value) => $value !== null));
            $users = $this->appUserService->getAppUsers($appId);
            return $this->jsonResponse($response, ['users' => $users]);
        } catch (\Exception $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    public function removeUser(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->appUserBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }

        try {
            $this->appUserService->removeAppUser($args['id'], $userId, $appId);
            $this->audit($request, 'user.remove', 'app', $appId, ['appUserId' => $args['id']]);
            return $this->jsonResponse($response, ['success' => true, 'message' => 'User removed']);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    // Invitations

    public function listInvitations(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $invitations = $this->appUserService->getInvitations($appId);
        return $this->jsonResponse($response, ['invitations' => $invitations]);
    }

    public function createInvitation(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $data = $request->getParsedBody();
        if (empty($data['email']) || empty($data['roleId'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Email and roleId are required'], 400);
        }

        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Invalid email format'], 400);
        }

        if (!$this->appUserService->roleBelongsToApp($data['roleId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Role not found'], 404);
        }

        // An invitation emails an address the inviter chose, under the app's name, from this
        // server's address: counted per inviting account and per address before the invitation
        // is made (EmailService::USER_MAIL_LIMITS). When the limit is reached nothing is made,
        // so the inviter is told rather than left with an invitation that was never sent. A
        // store that cannot count stops the email only; the invitation and its link still work.
        $sendEmail = $this->emailService !== null && $this->emailService->isConfigured();
        if ($sendEmail && $this->mailLimiter !== null) {
            $refusal = $this->emailService->userMailRefusal($this->mailLimiter, 'invitation', (string) $userId, (string) $data['email']);
            if ($refusal !== null && $refusal['limit'] !== 'unavailable') {
                return $this->jsonResponse($response, [
                    'error' => true,
                    'code' => 'email_limit',
                    'message' => $refusal['message'],
                    'retryAfter' => $refusal['retryAfter'],
                ], 429)->withHeader('Retry-After', (string) $refusal['retryAfter']);
            }
            $sendEmail = $refusal === null;
        }

        try {
            $invitation = $this->appUserService->createInvitation($appId, $data['email'], $data['roleId'], $userId);
            $this->audit($request, 'user.invite', 'app', $appId, ['email' => $data['email']]);

            // Best-effort: email the accept link. The UI also surfaces a copyable
            // link, so onboarding still works if email isn't configured.
            if ($sendEmail && $this->emailService !== null && !empty($invitation['token'])) {
                try {
                    // SECURITY: build the accept-link host from a server-trusted
                    // source only (never the raw Origin header) so the invite
                    // token can't be funneled to an attacker domain.
                    $origin = \FormLogic\Helpers\AppUrl::frontendBase($request);
                    $app = $this->appService->getApp($appId);
                    $rawAppName = (string) ($app['name'] ?? 'an app');
                    $appName = htmlspecialchars($rawAppName, ENT_QUOTES); // for the HTML body only
                    $link = htmlspecialchars($origin . '/accept-invite?token=' . $invitation['token'], ENT_QUOTES);
                    $html = "<p>You've been invited to join <strong>{$appName}</strong> on FormLogic.</p>"
                        . "<p><a href=\"{$link}\">Accept your invitation</a></p>"
                        . "<p>Sign in (or create an account) with this email address to join. This invitation expires in 7 days.</p>";
                    // Subject is plaintext — use the raw name so HTML entities don't render literally.
                    // The inviter has the link already, and doesn't wait for the mail server.
                    AfterResponse::run(function () use ($data, $rawAppName, $html): void {
                        $this->emailService->send((string) $data['email'], "You're invited to {$rawAppName}", $html);
                    });
                } catch (\Throwable $e) {
                    // Email failure must not fail invitation creation.
                    error_log('Invitation email failed: ' . $e->getMessage());
                }
            }

            return $this->jsonResponse($response, ['invitation' => $invitation], 201);
        } catch (\Exception $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    public function acceptInvitation(Request $request, Response $response): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $data = $request->getParsedBody();
        if (!is_string($data['token'] ?? null) || $data['token'] === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Invitation token is required'], 400);
        }

        try {
            $result = $this->appUserService->acceptInvitation($data['token'], $userId);
            $this->audit($request, 'user.join', 'app', (string) ($result['appId'] ?? ''), ['roleName' => $result['roleName'] ?? null]);
            return $this->jsonResponse($response, ['success' => true, 'membership' => $result]);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    public function revokeInvitation(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->invitationBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Invitation not found'], 404);
        }

        $this->appUserService->revokeInvitation($args['id']);
        $this->audit($request, 'user.invite_revoke', 'app', $appId, ['invitationId' => $args['id']]);
        return $this->jsonResponse($response, ['success' => true, 'message' => 'Invitation revoked']);
    }

    // Groups

    public function listGroups(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $groups = $this->appUserService->getGroups($appId);
        return $this->jsonResponse($response, ['groups' => $groups]);
    }

    public function createGroup(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $data = $request->getParsedBody();
        if ($refused = $this->nameRefusal($response, $data, 'Group', true)) {
            return $refused;
        }

        try {
            $group = $this->appUserService->createGroup($appId, $data);
            return $this->jsonResponse($response, ['group' => $group], 201);
        } catch (\Exception $e) {
            return $this->saveFailure($response, $e, 'group');
        }
    }

    public function updateGroup(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->groupBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Group not found'], 404);
        }

        $data = $request->getParsedBody() ?? [];
        if ($refused = $this->nameRefusal($response, $data, 'Group', false)) {
            return $refused;
        }

        try {
            $this->appUserService->updateGroup($args['id'], $data);
        } catch (\Exception $e) {
            return $this->saveFailure($response, $e, 'group');
        }
        return $this->jsonResponse($response, ['success' => true]);
    }

    public function deleteGroup(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->groupBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Group not found'], 404);
        }

        $this->appUserService->deleteGroup($args['id']);
        return $this->jsonResponse($response, ['success' => true, 'message' => 'Group deleted']);
    }

    public function listGroupMembers(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->groupBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Group not found'], 404);
        }

        $members = $this->appUserService->getGroupMembers($args['id']);
        return $this->jsonResponse($response, ['members' => $members]);
    }

    public function addGroupMember(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->groupBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Group not found'], 404);
        }

        if (!$this->appUserService->appUserBelongsToApp($args['memberId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }

        $this->appUserService->addGroupMember($args['id'], $args['memberId']);
        return $this->jsonResponse($response, ['success' => true]);
    }

    public function removeGroupMember(Request $request, Response $response, array $args): Response
    {
        $userId = $this->requireAuth($request);
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appId = $args['appId'];
        if (!$this->requirePermission($appId, $userId, AppPermissions::MANAGE_USERS)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        if (!$this->appUserService->groupBelongsToApp($args['id'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Group not found'], 404);
        }

        if (!$this->appUserService->appUserBelongsToApp($args['memberId'], $appId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }

        $this->appUserService->removeGroupMember($args['id'], $args['memberId']);
        return $this->jsonResponse($response, ['success' => true]);
    }

    private function audit(Request $request, string $action, string $resourceType, string $resourceId, array $details = []): void
    {
        if ($this->auditService === null) return;
        $userId = $request->getAttribute('userId');
        // A platform admin acting on the owner's behalf (AdminActAsMiddleware
        // swapped the effective user) is the TRUE actor: attribute the event to
        // the admin and record who it was done for.
        $adminActorId = $request->getAttribute('adminActorId');
        if (is_string($adminActorId) && $adminActorId !== '') {
            $details['onBehalfOf'] = $userId;
            $userId = $adminActorId;
        }
        $ip = IpResolver::fromEnvironment()->getClientIp($request);
        $this->auditService->log($action, $resourceType, $resourceId, $userId, $ip, $details);
    }
}
