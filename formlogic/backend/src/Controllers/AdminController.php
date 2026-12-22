<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Services\AccountBackupService;
use FormLogic\Services\AdminService;
use FormLogic\Services\AppService;
use FormLogic\Services\AuditService;
use FormLogic\Services\AuthService;
use FormLogic\Services\FlowService;
use FormLogic\Services\FormService;
use FormLogic\Services\MaintenanceService;
use FormLogic\Services\ResponseService;
use FormLogic\Services\ScheduledBackupService;
use FormLogic\Services\UpgradeService;
use FormLogic\Helpers\AppUrl;
use FormLogic\Support\AdminActingLimits;
use FormLogic\Support\HostedActorContext;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * Admin panel API (/api/admin/* — AuthMiddleware + AdminGateMiddleware).
 *
 * Oversight boundary: admins see users, their apps/forms/flows STRUCTURE and
 * record COUNTS (usage/quota signals) and may edit structure on the owner's
 * behalf — but no endpoint here returns or exports anyone's response DATA.
 * Every mutation lands in the audit log as admin.*.
 */
class AdminController
{
    use JsonResponseTrait;

    public function __construct(
        private AdminService $admin,
        private AuthService $auth,
        private MaintenanceService $maintenance,
        private UpgradeService $upgrade,
        private FormService $forms,
        private AppService $apps,
        private FlowService $flows,
        private ResponseService $responses,
        private ?AuditService $auditService = null,
        private ?LoggerInterface $logger = null,
        private ?AccountBackupService $backup = null,
        private ?ScheduledBackupService $scheduledBackup = null,
        private ?\FormLogic\Services\MfaService $mfaService = null,
        private ?\FormLogic\Services\AccountErasureService $erasure = null,
        private ?\FormLogic\Services\EmailService $email = null,
        private ?\FormLogic\Services\PlanService $planService = null,
        private ?\FormLogic\Services\RuntimeEngineService $engines = null,
        private ?\FormLogic\Services\AdminSupportActivity $activity = null,
        private ?\FormLogic\Services\SiteAiDesktopSettings $siteAiDesktop = null,
        private ?\FormLogic\Services\AppUserService $appUsers = null,
        private ?\FormLogic\Services\NativeAppService $native = null,
    ) {
    }

    /** Reading how an owner's work is built tells them, as opening it through the mirror does. */
    private function noteOpened(Request $request, ?string $ownerId): void
    {
        $adminId = (string) $request->getAttribute('userId');
        if ($ownerId === null || $ownerId === '' || $ownerId === $adminId) {
            return;
        }
        try {
            $owner = $this->auth->getUserById($ownerId);
            if ($owner !== null) {
                $this->activity?->opened($owner, $adminId, \FormLogic\Helpers\IpResolver::fromEnvironment()->getClientIp($request));
            }
        } catch (\Throwable) {
            // telling the owner is best-effort, as in AdminActAsMiddleware
        }
    }

    /**
     * POST /api/admin/confirm { password, code? }: the administrator proves who they are, password
     * and two-factor code both, for the next fifteen minutes of this session. See
     * AdminConfirmationMiddleware. The code is only read after the password, so a guess can't burn
     * a recovery code; and its answers are counted against the account's budget of code answers,
     * as at sign-in (MfaService::verifySessionCode), so knowing the password is no run at the code.
     */
    public function confirm(Request $request, Response $response): Response
    {
        $adminId = (string) $request->getAttribute('userId');
        $session = $request->getAttribute(HostedActorContext::SESSION_ATTRIBUTE);
        $body = $request->getParsedBody() ?? [];
        $confirmed = is_string($session) && $this->auth->verifyPassword($adminId, (string) ($body['password'] ?? ''));
        if ($confirmed && ($this->mfaService?->isEnabled($adminId) ?? false)) {
            try {
                $confirmed = $this->mfaService->verifySessionCode($adminId, (string) ($body['code'] ?? ''));
            } catch (\FormLogic\Services\SecondFactorLockedException $e) {
                $this->audit($request, 'admin.confirm_denied', $adminId, ['reason' => 'account_budget']);
                return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 429);
            } catch (\FormLogic\Services\RateLimiterUnavailableException $e) {
                return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'retryable' => true], 503);
            }
        }
        if (!$confirmed) {
            $this->audit($request, 'admin.confirm_denied', $adminId);
            return $this->jsonResponse($response, ['error' => true, 'code' => 'admin_confirmation_failed', 'message' => 'That password or code didn\'t match'], 403);
        }
        $this->audit($request, 'admin.confirmed', $adminId);
        return $this->jsonResponse($response->withHeader('Cache-Control', 'no-store'), [
            'confirmation' => $this->auth->issueAdminConfirmation($adminId, $session),
            'expiresInSeconds' => AuthService::ADMIN_CONFIRMATION_SECONDS,
        ]);
    }

    // ── Overview + users ─────────────────────────────────────────────────────

    public function overview(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, [
            'stats' => $this->admin->overview(),
            'maintenance' => $this->maintenance->status(),
            'version' => $this->upgrade->currentVersion(),
            'sessionEpoch' => $this->auth->getSessionEpoch(),
        ]);
    }

    public function listUsers(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        return $this->jsonResponse($response, $this->admin->listUsers(
            trim((string) ($q['search'] ?? '')),
            max(1, (int) ($q['page'] ?? 1)),
            // Clamped: a hostile/typo'd limit must not turn into LIMIT 0 or a full scan.
            max(1, min(100, (int) ($q['limit'] ?? 25))),
            is_string($q['filter'] ?? null) ? $q['filter'] : '',
            is_string($q['sort'] ?? null) ? $q['sort'] : ''
        ));
    }

    /**
     * GET /api/admin/audit?area=&who=&before= — what the audit log holds, newest first. Read only:
     * nothing here can change a row, and /api/admin/audit/verify says whether anything else has.
     */
    public function auditLog(Request $request, Response $response): Response
    {
        if ($this->auditService === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The activity log is not available'], 503);
        }
        $q = $request->getQueryParams();
        $area = is_string($q['area'] ?? null) && preg_match('/^[a-z_]{1,30}$/', $q['area']) === 1 ? $q['area'] : '';
        $who = is_string($q['who'] ?? null) ? mb_substr(trim($q['who']), 0, 255) : '';
        $before = filter_var($q['before'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $this->jsonResponse(
            $response->withHeader('Cache-Control', 'no-store'),
            $this->auditService->recent($area, $who, $before === false ? null : $before)
        );
    }

    /**
     * POST /api/admin/users/{id}/sign-out — end every browser session of one account, and nothing
     * else: the password, API keys and connections stay. For a lost laptop, or a session that
     * should not be there.
     */
    public function signOutUser(Request $request, Response $response, array $args): Response
    {
        $target = $this->accountTarget($response, (string) $args['id']);
        if ($target instanceof Response) {
            return $target;
        }
        if ($target['id'] === (string) $request->getAttribute('userId')) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Use Sign out to end your own sessions'], 400);
        }
        $this->auth->revokeTokens((string) $target['id']);
        $this->audit($request, 'admin.sign_out', $target['id']);
        return $this->jsonResponse($response, ['success' => true]);
    }

    public function getUser(Request $request, Response $response, array $args): Response
    {
        $user = $this->admin->getUserOverview((string) $args['id']);
        if ($user === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        return $this->jsonResponse($response, ['user' => $user]);
    }

    public function setAdmin(Request $request, Response $response, array $args): Response
    {
        $isAdmin = self::flag($request, 'isAdmin');
        if ($isAdmin === null) {
            return $this->notAFlag($response, 'isAdmin');
        }
        if ($this->admin->accountRow((string) $args['id']) === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        try {
            $this->admin->setAdminFlag((string) $args['id'], $isAdmin, (string) $request->getAttribute('userId'));
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, $isAdmin ? 'admin.grant_admin' : 'admin.revoke_admin', (string) $args['id']);
        return $this->jsonResponse($response, ['success' => true, 'isAdmin' => $isAdmin]);
    }

    /**
     * POST /api/admin/users/{id}/mfa/reset { password } — lockout recovery:
     * switch the user's two-factor auth OFF (secret, recovery codes, pending
     * challenges and every remembered browser wiped; their sessions revoked)
     * so they can sign in with just their password and re-enroll.
     *
     * Step-up required (audit MFA-001): the acting admin re-enters THEIR OWN
     * password — a hijacked admin tab alone cannot strip a user's second
     * factor. Self-reset is refused (Settings → Security is the audited,
     * password+code-gated path for your own account), and the affected user
     * is notified by email when transactional mail is configured.
     */
    public function resetMfa(Request $request, Response $response, array $args): Response
    {
        if ($this->mfaService === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Two-factor authentication is not available'], 503);
        }
        $userId = (string) $args['id'];
        $target = $this->admin->accountRow($userId);
        if ($target === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        $adminId = (string) $request->getAttribute('userId');
        if ($adminId === $userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Use Settings → Security to manage your own two-factor authentication'], 400);
        }
        if (!empty($target['is_admin'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'This user is an administrator — remove their admin access first'], 400);
        }
        $body = $request->getParsedBody() ?? [];
        if (!$this->auth->verifyPassword($adminId, (string) ($body['password'] ?? ''))) {
            $this->audit($request, 'admin.mfa_reset_denied', $userId, ['reason' => 'step_up_failed']);
            return $this->jsonResponse($response, ['error' => true, 'code' => 'password_incorrect', 'message' => 'Enter your own password to confirm this reset'], 403);
        }
        $wasEnabled = $this->mfaService->isEnabled($userId);
        // Transactional; bumps token_version = sessions + pending tokens revoked. The admin is the
        // actor of the code-trust revocation this may carry out, and their row names the apps.
        $revoked = $this->mfaService->disable($userId, $adminId, \FormLogic\Helpers\IpResolver::fromEnvironment()->getClientIp($request));
        $this->audit($request, 'admin.mfa_reset', $userId, ['wasEnabled' => $wasEnabled, 'affectedApps' => $revoked['affectedApps']]);
        if ($wasEnabled && $this->email !== null && is_string($target['email'] ?? null)) {
            // Best-effort notification — the reset must not fail on mail trouble.
            try {
                $this->email->send(
                    (string) $target['email'],
                    'Two-factor authentication was reset on your account',
                    '<p>An administrator reset two-factor authentication on your FormLogic account. '
                    . 'You can sign in with your password and re-enable it under Settings → Security.</p>'
                    . '<p>If you did not request this, contact your administrator immediately.</p>',
                    "An administrator reset two-factor authentication on your FormLogic account.\n"
                    . "You can sign in with your password and re-enable it under Settings → Security.\n"
                    . "If you did not request this, contact your administrator immediately."
                );
            } catch (\Throwable $e) {
                $this->logger?->warning('Admin MFA reset: notification email failed', ['error' => $e->getMessage()]);
            }
        }
        return $this->jsonResponse($response, ['success' => true, 'mfaEnabled' => false]);
    }

    /**
     * POST /api/admin/users/{id}/code-trust { verified, password } — mark an account trusted to
     * run its apps on the host-JavaScript engine, or take that back.
     *
     * Step-up (same posture as the MFA reset, same 10/min limiter): the acting admin re-enters
     * THEIR OWN password, so a hijacked admin tab alone cannot hand an account the one engine
     * that runs author code without the ZIPP VM around it. Unlike the MFA reset, verifying your
     * OWN account is allowed — a single-admin install has no second admin to ask — and the audit
     * row records that it was a self-verification. The target account must already have two-factor
     * auth on; switching that off later revokes this automatically (MfaService::disable).
     */
    public function setCodeTrust(Request $request, Response $response, array $args): Response
    {
        if ($this->auditService === null) {
            // The record is part of the change; without somewhere to write it, refuse the change.
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Code trust is not available'], 503);
        }
        $userId = (string) $args['id'];
        if ($this->admin->accountRow($userId) === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        $adminId = (string) $request->getAttribute('userId');
        $body = $request->getParsedBody() ?? [];
        // A boolean, or nothing happens: anything else (`"true"`, `1`, a missing key) would otherwise
        // read as false and REVOKE — clearing the account's host-js apps — on a malformed request.
        $verified = $body['verified'] ?? null;
        if (!is_bool($verified)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Provide verified as true or false'], 400);
        }
        if (!$this->auth->verifyPassword($adminId, (string) ($body['password'] ?? ''))) {
            $this->audit($request, 'admin.code_trust_denied', $userId, ['reason' => 'step_up_failed']);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Enter your own password to confirm this change'], 403);
        }
        try {
            $sp = $request->getServerParams();
            $result = $this->admin->setCodeTrust($userId, $verified, $adminId, $this->auditService, \FormLogic\Helpers\IpResolver::fromEnvironment()->getClientIp($request));
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            // The audit row is part of the change: if it could not be written, nothing committed.
            $this->logger?->error('Code-trust change failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The code-trust change could not be recorded, so nothing was changed'], 503);
        }
        return $this->jsonResponse($response, ['success' => true, 'codeTrust' => $result]);
    }

    /** GET /api/admin/engine-policy — the site client-engine policy plus what the install serves. */
    public function getEnginePolicy(Request $request, Response $response): Response
    {
        if ($this->engines === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The engine policy is not available'], 503);
        }
        return $this->jsonResponse($response, [
            'policy' => $this->engines->readPolicy(),
            'installed' => $this->engines->installedEngines(),
            'engines' => \FormLogic\Services\RuntimeEngineService::ENGINES,
        ]);
    }

    /** PUT /api/admin/engine-policy { default, allowed[], hostJsRequireWorker } — audited, one transaction. */
    public function putEnginePolicy(Request $request, Response $response): Response
    {
        if ($this->engines === null || $this->auditService === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The engine policy is not available'], 503);
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The engine policy must be an object.'], 400);
        }
        try {
            $sp = $request->getServerParams();
            $policy = $this->engines->writePolicyAudited($body, $this->auditService, (string) $request->getAttribute('userId'), \FormLogic\Helpers\IpResolver::fromEnvironment()->getClientIp($request));
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger?->error('Engine policy update failed', ['error' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The engine policy change could not be recorded, so nothing was changed'], 503);
        }
        return $this->jsonResponse($response, [
            'policy' => $policy,
            'installed' => $this->engines->installedEngines(),
            'engines' => \FormLogic\Services\RuntimeEngineService::ENGINES,
        ]);
    }

    // ── Account tools (support operations) ───────────────────────────────────

    /** Shared guard: the target row, or an error response. Demo refusable. */
    private function accountTarget(Response $response, string $userId, bool $refuseDemo = true): array|Response
    {
        $row = $this->admin->accountRow($userId);
        if ($row === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        if ($refuseDemo && $this->admin->isDemoRow($row)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The shared demo account cannot be modified'], 403);
        }
        return $row;
    }

    /**
     * POST /api/admin/users/{id}/password — lockout recovery. A password an administrator has seen
     * is one they can sign in with, so with mail the owner gets a reset link and chooses their own.
     * A server that can't send mail has no other way: a temporary password, returned ONCE, never
     * stored in plaintext or logged, with every outstanding session revoked.
     */
    public function resetPassword(Request $request, Response $response, array $args): Response
    {
        $target = $this->accountTarget($response, (string) $args['id']);
        if ($target instanceof Response) {
            return $target;
        }
        if (!empty($target['is_admin'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'This user is an administrator — remove their admin access first'], 400);
        }
        if ($this->email?->isConfigured()) {
            try {
                $sent = $this->auth->requestPasswordReset((string) $target['email'], AppUrl::frontendBase($request) . '/reset-password', false);
            } catch (\RuntimeException $e) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'The reset link could not be sent: ' . $e->getMessage()], 503);
            }
            // Signing them out with no mail on its way would leave them with no way back in.
            if (!$sent) {
                return $this->jsonResponse($response, [
                    'error' => true,
                    'retryable' => true,
                    'message' => 'The mail server didn\'t take the reset link, so it was not sent. This member is still signed in. Doctor\'s email check shows the reason.',
                ], 503);
            }
            // Someone asking for this may be locked out by whoever is signed in.
            $this->auth->revokeAllCredentials($target['id']);
            $this->audit($request, 'admin.password_reset_link', $target['id']);
            return $this->jsonResponse($response, ['success' => true, 'emailed' => true]);
        }
        // Unambiguous alphabet, 16 chars — comfortably past the policy.
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $temporary = '';
        for ($i = 0; $i < 16; $i++) {
            $temporary .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $this->admin->setUserPassword($target['id'], $temporary);
        // Sign the user out everywhere and revoke persistent tokens — old credentials must not survive a support reset.
        $this->auth->revokeAllCredentials($target['id']);
        $this->audit($request, 'admin.password_reset', $target['id'], ['generated' => true]);
        return $this->jsonResponse($response, ['success' => true, 'tempPassword' => $temporary]);
    }

    /** PUT /api/admin/users/{id}/email — change the account's email address (sessions revoked). */
    public function updateEmail(Request $request, Response $response, array $args): Response
    {
        $target = $this->accountTarget($response, (string) $args['id']);
        if ($target instanceof Response) {
            return $target;
        }
        if (!empty($target['is_admin'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'This user is an administrator — remove their admin access first'], 400);
        }
        $body = $request->getParsedBody() ?? [];
        $email = trim((string) ($body['email'] ?? ''));
        try {
            $this->admin->setUserEmail($target['id'], $email);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->auth->revokeAllCredentials($target['id']);
        $this->audit($request, 'admin.email_change', $target['id'], ['from' => $target['email'], 'to' => $email]);
        // To the address it no longer signs in with: whoever holds that is who should hear.
        try {
            $this->email?->send(
                (string) $target['email'],
                'Your sign-in email was changed',
                '<p>A site administrator changed the email address your account signs in with. If you did not ask for this, contact support.</p>'
            );
        } catch (\Throwable) {
            // Best-effort: the change must not fail on mail trouble.
        }
        return $this->jsonResponse($response, ['success' => true, 'email' => $email]);
    }

    /** GET /api/admin/users/{id}/payments — the payment ledger + plan/complimentary state. */
    public function listPayments(Request $request, Response $response, array $args): Response
    {
        $target = $this->accountTarget($response, (string) $args['id'], false);
        if ($target instanceof Response) {
            return $target;
        }
        return $this->jsonResponse($response, [
            'payments' => $this->admin->listPayments($target['id']),
            'plan' => (string) ($target['plan'] ?? 'personal'),
            'cloudUntil' => $target['cloud_until'] ?? null,
            'complimentary' => $this->admin->isComplimentary($target['cloud_until'] ?? null),
        ]);
    }

    /**
     * POST /api/admin/users/{id}/complimentary — free access without payments:
     * ON pushes cloud_until ~100 years out; OFF sets it to now (paid time, if
     * any, is superseded — the ledger itself is never touched).
     */
    public function setComplimentary(Request $request, Response $response, array $args): Response
    {
        $target = $this->accountTarget($response, (string) $args['id']);
        if ($target instanceof Response) {
            return $target;
        }
        $enabled = self::flag($request, 'enabled');
        if ($enabled === null) {
            return $this->notAFlag($response, 'enabled');
        }
        $this->admin->setComplimentary($target['id'], $enabled);
        $this->audit($request, 'admin.complimentary', $target['id'], ['enabled' => $enabled]);
        return $this->jsonResponse($response, ['success' => true, 'complimentary' => $enabled]);
    }

    /** GET /api/admin/allowances — the per-plan monthly AI/cloud-credit allowance rows. */
    public function getPlans(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, ['plans' => (new \FormLogic\Services\PlatformPlansService())->status()]);
    }

    public function putPlans(Request $request, Response $response): Response
    {
        try {
            $body = $request->getParsedBody();
            if (!is_array($body)) throw new \InvalidArgumentException('Plan settings must be an object.');
            $plans = (new \FormLogic\Services\PlatformPlansService())->save($body);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Could not save plan settings.'], 503);
        }
        $this->audit($request, 'admin.plans_update', 'platform', $plans);
        return $this->jsonResponse($response, ['plans' => $plans]);
    }

    /**
     * GET /api/admin/site-ai-desktop: which of this administrator's linked OAIY computers serves the
     * site's AI (SiteDesktopAi), and the ones that could.
     */
    public function getSiteAiDesktop(Request $request, Response $response): Response
    {
        if ($this->siteAiDesktop === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not available'], 503);
        }
        $current = $this->siteAiDesktop->current();
        $gone = $current === null ? $this->siteAiDesktop->gone() : null;
        return $this->jsonResponse($response, [
            'current' => $current === null ? null : [
                'connectionId' => $current['connectionId'],
                'deviceName' => $current['deviceName'] ?? '',
                'fingerprint' => \FormLogic\Services\SiteAiDesktopSettings::fingerprint($current['publicKey']),
                'chosenAt' => $current['chosenAt'] ?? null,
                'providerId' => $current['providerId'],
                'model' => $current['model'],
                'yours' => $current['ownerUserId'] === $request->getAttribute('userId'),
            ],
            // The computer chosen that no longer stands: unlinked, given a new key, or its administrator's rights gone.
            'gone' => $gone === null ? null : [
                'deviceName' => (string) ($gone['deviceName'] ?? ''),
                'fingerprint' => \FormLogic\Services\SiteAiDesktopSettings::fingerprint($gone['publicKey']),
            ],
            'candidates' => $this->siteAiDesktop->candidates((string) $request->getAttribute('userId')),
            'engineProvider' => \FormLogic\Services\SiteDesktopAi::PROVIDER,
        ]);
    }

    /**
     * PUT /api/admin/site-ai-desktop {connectionId, providerId?, model?}: serve the site's AI from that
     * computer, pinned to its key now, through OAIY's own engine or a provider stored in OAIY.
     */
    public function putSiteAiDesktop(Request $request, Response $response): Response
    {
        if ($this->siteAiDesktop === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not available'], 503);
        }
        $body = $request->getParsedBody();
        $connectionId = is_array($body) ? ($body['connectionId'] ?? null) : null;
        if (!is_string($connectionId) || $connectionId === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Choose a computer.'], 400);
        }
        try {
            $chosen = $this->siteAiDesktop->choose((string) $request->getAttribute('userId'), $connectionId,
                is_string($body['providerId'] ?? null) && $body['providerId'] !== '' ? $body['providerId'] : \FormLogic\Services\SiteDesktopAi::PROVIDER,
                is_string($body['model'] ?? null) ? $body['model'] : null);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 503);
        }
        $fingerprint = \FormLogic\Services\SiteAiDesktopSettings::fingerprint($chosen['publicKey']);
        $this->audit($request, 'admin.site_ai_desktop', $chosen['connectionId'], ['deviceName' => $chosen['deviceName'], 'fingerprint' => $fingerprint, 'providerId' => $chosen['providerId'], 'model' => $chosen['model']]);
        return $this->getSiteAiDesktop($request, $response);
    }

    /** DELETE /api/admin/site-ai-desktop: the site's AI goes back to the .env upstream. */
    public function deleteSiteAiDesktop(Request $request, Response $response): Response
    {
        if ($this->siteAiDesktop === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not available'], 503);
        }
        try {
            $this->siteAiDesktop->clear();
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 503);
        }
        $this->audit($request, 'admin.site_ai_desktop', null, ['off' => true]);
        return $this->getSiteAiDesktop($request, $response);
    }

    public function listAllowances(Request $request, Response $response): Response
    {
        if ($this->planService === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Plan allowances are not available'], 503);
        }
        return $this->jsonResponse($response, ['allowances' => $this->planService->listAllowances()]);
    }

    /**
     * PUT /api/admin/allowances {plan, metric, monthlyValue, enabled} — upsert one row.
     * monthlyValue -1 = unlimited; enabled=false = the metric is off for that plan.
     * Enforcement still rides the global planEnforced gate; this only edits the caps.
     */
    public function putAllowance(Request $request, Response $response): Response
    {
        if ($this->planService === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Plan allowances are not available'], 503);
        }
        $body = $request->getParsedBody() ?? [];
        if (!is_array($body)) {
            $body = [];
        }
        $plan = is_string($body['plan'] ?? null) ? trim((string) $body['plan']) : '';
        $metric = is_string($body['metric'] ?? null) ? trim((string) $body['metric']) : '';
        $monthlyValue = filter_var($body['monthlyValue'] ?? null, FILTER_VALIDATE_INT);
        $enabled = self::flag($request, 'enabled');
        if ($enabled === null) {
            return $this->notAFlag($response, 'enabled');
        }
        if ($plan === '' || $metric === '' || $monthlyValue === false || $monthlyValue === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'plan, metric and an integer monthlyValue are required'], 400);
        }
        try {
            $this->planService->setAllowance($plan, $metric, (int) $monthlyValue, $enabled);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.allowance_update', $plan . '/' . $metric, [
            'plan' => $plan,
            'metric' => $metric,
            'monthlyValue' => (int) $monthlyValue,
            'enabled' => $enabled,
        ]);
        return $this->jsonResponse($response, [
            'success' => true,
            'allowance' => ['plan' => $plan, 'metric' => $metric, 'monthlyValue' => (int) $monthlyValue, 'enabled' => $enabled],
        ]);
    }

    /**
     * POST /api/admin/users/{id}/delete — permanently erase an account and ALL
     * its data (apps, forms incl. per-form databases + uploads, recycle bin),
     * through the same truthful/resumable engine as self-service deletion.
     * HEAVILY gated: admin-only route, never yourself, never the demo account,
     * never another administrator (revoke their admin flag first), and the
     * request must carry the target's EXACT email as confirmation.
     */
    public function deleteUser(Request $request, Response $response, array $args): Response
    {
        if ($this->erasure === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Account erasure is not available'], 503);
        }
        $target = $this->accountTarget($response, (string) $args['id']);
        if ($target instanceof Response) {
            return $target;
        }
        if ($target['id'] === (string) $request->getAttribute('userId')) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'You cannot delete your own account from the admin panel — use Settings'], 400);
        }
        if (!empty($target['is_admin'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'This user is an administrator — remove their admin access first'], 400);
        }
        $confirm = trim((string) (($request->getParsedBody() ?? [])['confirmEmail'] ?? ''));
        if ($confirm === '' || strcasecmp($confirm, (string) $target['email']) !== 0) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Type the account\'s email address exactly to confirm deletion'], 400);
        }

        $result = $this->erasure->erase($target['id']);
        if (!$result['completed']) {
            $this->audit($request, 'admin.user_delete_incomplete', $target['id'], ['email' => $target['email']] + $result);
            return $this->jsonResponse($response, [
                'error' => true,
                'status' => 'failed',
                'retryable' => true,
                'failedApps' => $result['failedApps'],
                'failedForms' => $result['failedForms'],
                'pendingCleanup' => $result['pendingCleanup'],
                'pendingTrash' => $result['pendingTrash'],
                'pendingEncryption' => $result['pendingEncryption'],
                'message' => 'Some of the account\'s data could not be deleted, so it was NOT closed. Nothing is lost — retry to resume where it left off.',
            ], 503);
        }
        $this->audit($request, 'admin.user_delete', $target['id'], ['email' => $target['email']]);
        return $this->jsonResponse($response, ['status' => 'completed', 'message' => 'The account and all its data have been deleted.']);
    }

    /**
     * GET /api/admin/users/{id}/backup-manifest — the user's full SCHEMA (forms
     * incl. fields/settings, apps, flows) plus the sqlite/uploads file PATHS
     * and sizes per form, so an operator with server access can match data up
     * manually. Never the sqlite contents, answers, or uploaded files — the
     * admin panel lists, it does not export data.
     */
    public function backupManifest(Request $request, Response $response, array $args): Response
    {
        if ($this->backup === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Backups are not configured'], 500);
        }
        $manifest = $this->backup->adminBackupManifest((string) $args['id']);
        if ($manifest === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        $this->audit($request, 'admin.backup_manifest', (string) $args['id']);
        return $this->jsonResponse($response, ['manifest' => $manifest]);
    }

    // ── Scheduled backups (nightly cron; structure/summaries only) ──────────

    /** GET /api/admin/backups — the retained day-folders + heartbeat. */
    public function listScheduledBackups(Request $request, Response $response): Response
    {
        if ($this->scheduledBackup === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Scheduled backups are not configured'], 500);
        }
        return $this->jsonResponse($response, [
            'runs' => $this->scheduledBackup->listRuns(),
        ] + $this->scheduledBackup->lastRun());
    }

    /** POST /api/admin/backups/run — run a backup pass now (same as the cron). */
    public function runScheduledBackup(Request $request, Response $response): Response
    {
        if ($this->scheduledBackup === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Scheduled backups are not configured'], 500);
        }
        @set_time_limit(600);
        try {
            $summary = $this->scheduledBackup->run();
        } catch (\FormLogic\Services\BackupAlreadyRunningException $e) {
            // Review FL-005: the service owns the cross-process lock; the loser
            // gets a typed 409 and cannot touch the output.
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'backup_already_running'], 409);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 500);
        }
        $this->audit($request, 'admin.scheduled_backup_run', null, [
            'date' => $summary['date'], 'ok' => $summary['ok'], 'failed' => $summary['failed'],
        ]);
        return $this->jsonResponse($response, ['summary' => $summary]);
    }

    /**
     * POST /api/admin/backups/restore {userId, date} — restore ONE account from a
     * scheduled backup INTO that user's account (new copies, never overwrites;
     * the same import pipeline as Settings → Restore). The admin only receives
     * the structure summary — never record data.
     */
    public function restoreScheduledBackup(Request $request, Response $response): Response
    {
        if ($this->scheduledBackup === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Scheduled backups are not configured'], 500);
        }
        $body = $request->getParsedBody() ?? [];
        $userId = (string) ($body['userId'] ?? '');
        $date = (string) ($body['date'] ?? '');
        if ($userId === '' || $date === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'userId and date are required'], 400);
        }
        $target = $this->auth->getUserById($userId);
        if ($target === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'User not found'], 404);
        }
        $demoEmail = strtolower((string) ($_ENV['DEMO_EMAIL'] ?? 'demo@formlogic.local'));
        if (strtolower($target->email) === $demoEmail) {
            return $this->jsonResponse($response, ['error' => true, 'code' => 'demo_readonly', 'message' => 'The shared demo account is provisioning-managed.'], 403);
        }
        // (the account as stored: ids compare without case in MySQL, so another spelling of the id finds it too)
        if (strcasecmp((string) $target->id, \FormLogic\Services\PluginService::SYSTEM_USER_ID) === 0) {
            return $this->jsonResponse($response, ['error' => true, 'code' => 'system_account', 'message' => 'The plugins\' account changes only by installing a plugin.'], 403);
        }
        @set_time_limit(600);
        try {
            $summary = $this->scheduledBackup->restoreAccount($date, $userId);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.backup_restore', $userId, [
            'date' => $date,
            'apps' => count($summary['apps']),
            'forms' => count($summary['forms']),
            'responses' => $summary['responses'],
        ]);
        return $this->jsonResponse($response, $summary);
    }

    // ── Structure views (counts, never records) ─────────────────────────────

    public function getFormStructure(Request $request, Response $response, array $args): Response
    {
        $form = $this->forms->getForm((string) $args['id']);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }
        // Structure + usage count only. The one thing an admin never gets here
        // is the response DATA itself.
        $form['responseCount'] = $this->safeResponseCount((string) $args['id']);
        $this->noteOpened($request, $form['userId'] ?? null);
        return $this->jsonResponse($response, ['form' => $form, 'ownerId' => $form['userId'] ?? null]);
    }

    public function updateForm(Request $request, Response $response, array $args): Response
    {
        $formId = (string) $args['id'];
        $form = $this->forms->getForm($formId);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }
        $body = $request->getParsedBody() ?? [];
        $input = [];
        foreach (['title', 'description', 'status', 'logicScript', 'settings', 'theme', 'fields'] as $k) {
            if (array_key_exists($k, $body)) {
                $input[$k] = $body[$k];
            }
        }
        if ($input === []) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Nothing to update'], 400);
        }
        if (($refusal = AdminActingLimits::formRefusal($input, $form)) !== null) {
            return $this->jsonResponse($response, ['error' => true, 'code' => AdminActingLimits::CODE, 'message' => $refusal], 403);
        }
        if (AdminActingLimits::changesCode($input, $form) && $this->auth->supportAccessUntil((string) ($form['userId'] ?? '')) === null) {
            return $this->jsonResponse($response, AdminActingLimits::SUPPORT_ACCESS_REFUSAL, 403);
        }
        // Same shape/size caps the owner-facing write paths enforce.
        if (isset($input['title']) && (!is_string($input['title']) || strlen($input['title']) > 500)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'title must be a string up to 500 characters'], 400);
        }
        if (isset($input['status']) && !in_array($input['status'], ['draft', 'published', 'archived'], true)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'status must be draft, published or archived'], 400);
        }
        if (isset($input['logicScript']) && (!is_string($input['logicScript']) || strlen($input['logicScript']) > 102400)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'logicScript must be a string up to 100KB'], 400);
        }
        if (isset($input['fields'])) {
            if (!is_array($input['fields']) || count($input['fields']) > 500) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'fields must be an array of at most 500 items'], 400);
            }
            foreach ($input['fields'] as $i => $f) {
                if (!is_array($f) || !isset($f['type'])) {
                    return $this->jsonResponse($response, ['error' => true, 'message' => "field at index {$i} is malformed (must be an object with a type)"], 400);
                }
            }
            if (strlen((string) json_encode($input['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 2097152) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'fields exceed the 2MB limit'], 400);
            }
        }
        foreach (['settings', 'theme'] as $k) {
            if (isset($input[$k]) && !is_array($input[$k])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => "{$k} must be an object"], 400);
            }
        }
        // Server-managed table/database bindings may never be set, retargeted, or erased via admin edits.
        if (isset($input['settings']) && is_array($input['settings'])) {
            $existingSettings = is_array($form['settings'] ?? null) ? $form['settings'] : [];
            foreach (['nativeTableBinding', 'sharedDatabaseAppId'] as $managedKey) {
                if (array_key_exists($managedKey, $existingSettings)) {
                    $input['settings'][$managedKey] = $existingSettings[$managedKey];
                } else {
                    unset($input['settings'][$managedKey]);
                }
            }
        }

        try {
            $updated = $this->forms->updateForm($formId, $input);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.update_form', $formId, ['ownerId' => $form['userId'] ?? null, 'keys' => array_keys($input)]);
        $this->audit($request, 'admin.on_behalf', (string) ($form['userId'] ?? ''), ['route' => '/forms/{id}']);
        return $this->jsonResponse($response, ['form' => $updated]);
    }

    public function getAppStructure(Request $request, Response $response, array $args): Response
    {
        $app = $this->apps->getApp((string) $args['id']);
        if (!$app) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $forms = array_map(fn (array $f) => [
            'formId' => $f['formId'],
            'displayName' => $f['displayName'] ?? null,
            'formStatus' => $f['formStatus'] ?? null,
            'responseCount' => $this->safeResponseCount((string) $f['formId']),
        ], $this->apps->getAppForms((string) $args['id']));
        $this->noteOpened($request, $app['ownerId'] ?? null);
        return $this->jsonResponse($response, [
            'app' => $app,
            'ownerId' => $app['ownerId'] ?? null,
            'forms' => $forms,
            'flows' => $this->flows->listFlows((string) $args['id']),
            'bindings' => $this->flows->listBindings((string) $args['id']),
        ]);
    }

    public function updateApp(Request $request, Response $response, array $args): Response
    {
        $appId = (string) $args['id'];
        $app = $this->apps->getApp($appId);
        if (!$app) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $body = $request->getParsedBody() ?? [];
        $upd = [];
        foreach (['name', 'description', 'slug', 'status'] as $k) {
            if (array_key_exists($k, $body)) {
                $upd[$k] = $body[$k];
            }
        }
        if ($upd === []) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Nothing to update (name, description, slug, status)'], 400);
        }
        // As the owner's own route has it: an app is never left without a name.
        if (array_key_exists('name', $upd) && (!is_string($upd['name']) || trim($upd['name']) === '')) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App name is required'], 400);
        }
        $adminId = (string) ($request->getAttribute('userId') ?? '');
        if ($adminId !== (string) ($app['ownerId'] ?? '')) {
            $appSettings = is_array($app['settings'] ?? null) ? $app['settings'] : [];
            $openSelfReg = $this->appUsers !== null
                ? $this->appUsers->openSelfRegistrationShowsRecords($app)
                : (!empty($appSettings['allowSelfRegistration']) && empty($appSettings['requireApproval']));
            $nativeAccess = null;
            if ($this->native !== null) {
                try {
                    $glance = $this->native->glance($appId);
                    $nativeAccess = is_array($glance) && is_string($glance['access'] ?? null) ? $glance['access'] : null;
                } catch (\Throwable) {
                    $nativeAccess = !empty($appSettings['softnApp']) ? 'application' : null;
                }
            } elseif (!empty($appSettings['softnApp'])) {
                $nativeAccess = 'application';
            }
            if (($pubRefusal = \FormLogic\Support\AdminActingLimits::appPublishRefusal($upd['status'] ?? null, $app, null, $openSelfReg, $nativeAccess)) !== null) {
                return $this->jsonResponse($response, ['error' => true, 'code' => \FormLogic\Support\AdminActingLimits::CODE, 'message' => $pubRefusal], 403);
            }
        }
        try {
            $updated = $this->apps->updateApp($appId, $upd);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.update_app', $appId, ['ownerId' => $app['ownerId'] ?? null, 'keys' => array_keys($upd)]);
        $this->audit($request, 'admin.on_behalf', (string) ($app['ownerId'] ?? ''), ['route' => '/apps/{id}']);
        return $this->jsonResponse($response, ['app' => $updated]);
    }

    public function getFlowStructure(Request $request, Response $response, array $args): Response
    {
        $flowId = (string) $args['id'];
        $appId = $this->admin->flowAppId($flowId);
        $owner = $this->admin->resourceOwner('flow_definitions', $flowId);
        if ($owner === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Flow not found'], 404);
        }
        $flow = $appId !== null
            ? $this->flows->getFlow($appId, $flowId)
            : $this->flows->getWorkspaceFlow($owner, $flowId);
        if (!$flow) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Flow not found'], 404);
        }
        $this->noteOpened($request, $owner);
        return $this->jsonResponse($response, ['flow' => $flow, 'ownerId' => $owner]);
    }

    public function updateFlow(Request $request, Response $response, array $args): Response
    {
        $flowId = (string) $args['id'];
        $appId = $this->admin->flowAppId($flowId);
        $owner = $this->admin->resourceOwner('flow_definitions', $flowId);
        if ($owner === null) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Flow not found'], 404);
        }
        $body = $request->getParsedBody() ?? [];
        if ($this->auth->supportAccessUntil($owner) === null && !AdminActingLimits::onlyPausesFlow($body)) {
            return $this->jsonResponse($response, AdminActingLimits::SUPPORT_ACCESS_REFUSAL, 403);
        }
        $input = [];
        foreach (['name', 'slug', 'description', 'flowJson', 'nodeCapabilities', 'enabled'] as $k) {
            if (array_key_exists($k, $body)) {
                $input[$k] = $body[$k];
            }
        }
        if ($input === []) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Nothing to update'], 400);
        }
        try {
            $flow = $appId !== null
                ? $this->flows->updateFlow($appId, $flowId, $input)
                : $this->flows->updateWorkspaceFlow($owner, $flowId, $input);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        if (!$flow) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Flow not found'], 404);
        }
        $this->audit($request, 'admin.update_flow', $flowId, ['ownerId' => $owner, 'keys' => array_keys($input)]);
        $this->audit($request, 'admin.on_behalf', $owner, ['route' => '/flows/{id}']);
        return $this->jsonResponse($response, ['flow' => $flow]);
    }

    // ── Maintenance + sessions + notices ─────────────────────────────────────

    public function getMaintenance(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, [
            'maintenance' => $this->maintenance->status(),
            'onlineUsers' => $this->admin->onlineUserCount(),
        ]);
    }

    public function setMaintenance(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $enabled = self::flag($request, 'enabled');
        if ($enabled === null) {
            return $this->notAFlag($response, 'enabled');
        }
        $message = is_string($body['message'] ?? null) ? $body['message'] : '';
        $userId = (string) $request->getAttribute('userId');
        try {
            $status = $enabled
                ? $this->maintenance->enable($message, $userId)
                : $this->maintenance->disable($userId);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 500);
        }
        $this->audit($request, $enabled ? 'admin.maintenance_on' : 'admin.maintenance_off', null, ['message' => $status['message']]);
        return $this->jsonResponse($response, ['maintenance' => $status]);
    }

    /** Sign every non-admin user out everywhere (global session epoch bump). */
    public function bootSessions(Request $request, Response $response): Response
    {
        $epoch = $this->auth->bootAllSessions();
        $this->audit($request, 'admin.boot_sessions', null, ['epoch' => $epoch]);
        return $this->jsonResponse($response, ['success' => true, 'epoch' => $epoch]);
    }

    public function listNotices(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, ['notices' => $this->admin->listNotices()]);
    }

    public function createNotice(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        try {
            $text = static fn (string $key, string $default): string => is_string($body[$key] ?? $default) ? ($body[$key] ?? $default) : '';
            $notice = $this->admin->createNotice(
                $text('message', ''),
                $text('level', 'info'),
                $text('audience', 'online'),
                (string) $request->getAttribute('userId'),
                isset($body['expiresMinutes']) ? (int) $body['expiresMinutes'] : null
            );
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.notice_create', $notice['id'] ?? null, ['audience' => $notice['audience'] ?? null]);
        return $this->jsonResponse($response, ['notice' => $notice], 201);
    }

    public function revokeNotice(Request $request, Response $response, array $args): Response
    {
        $ok = $this->admin->revokeNotice((string) $args['id']);
        if (!$ok) {
            // One already withdrawn is as good as withdrawn; one that never was is a mistake.
            return $this->admin->getNotice((string) $args['id']) !== null
                ? $this->jsonResponse($response, ['success' => true])
                : $this->jsonResponse($response, ['error' => true, 'message' => 'Notice not found'], 404);
        }
        $this->audit($request, 'admin.notice_revoke', (string) $args['id']);
        return $this->jsonResponse($response, ['success' => true]);
    }

    // ── Upgrades ─────────────────────────────────────────────────────────────

    public function upgradeStatus(Request $request, Response $response): Response
    {
        return $this->jsonResponse($response, $this->upgrade->status());
    }

    public function upgradeLatest(Request $request, Response $response): Response
    {
        try {
            return $this->jsonResponse($response, ['release' => $this->upgrade->latestOfficialRelease()]);
        } catch (\RuntimeException $error) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $error->getMessage()], 502);
        }
    }

    public function upgradeDownload(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        if (!is_int($body['releaseId'] ?? null) || !is_int($body['assetId'] ?? null) || !is_string($body['digest'] ?? null)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Select a release using Check for updates first.'], 400);
        }
        try {
            $info = $this->upgrade->stageOfficialRelease($body['releaseId'], $body['assetId'], $body['digest']);
        } catch (\FormLogic\Services\UpgradeInProgressException $error) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $error->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        } catch (\RuntimeException $error) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $error->getMessage()], 400);
        }
        $this->audit($request, 'admin.upgrade_download', null, ['version' => $info['version'], 'digest' => $info['digest']]);
        return $this->jsonResponse($response, ['staged' => $info]);
    }

    public function upgradeUpload(Request $request, Response $response): Response
    {
        $files = $request->getUploadedFiles();
        $file = $files['package'] ?? null;
        if ($file === null || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Upload a release zip as the "package" field (check post_max_size/upload_max_filesize if a large file vanished)'], 400);
        }
        $dir = $this->upgrade->uploadsDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $zipPath = $dir . '/package-' . bin2hex(random_bytes(12)) . '.zip';
        try {
            $file->moveTo($zipPath);
            $info = $this->upgrade->stageUploadedPackage($zipPath);
        } catch (\FormLogic\Services\UpgradeInProgressException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } finally {
            @unlink($zipPath);
        }
        $this->audit($request, 'admin.upgrade_upload', null, ['version' => $info['version'], 'integrity' => $info['integrity']]);
        return $this->jsonResponse($response, ['staged' => $info]);
    }

    public function upgradeApply(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        if (($body['confirm'] ?? null) !== true) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Send confirm: true to apply the staged upgrade'], 400);
        }
        // Review FL-008: the admin applies the EXACT package they reviewed —
        // apply is bound to its id (+ digest when provided).
        $packageId = (string) ($body['packageId'] ?? '');
        if ($packageId === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Send the packageId of the reviewed staged package'], 400);
        }
        $digest = is_string($body['digest'] ?? null) && $body['digest'] !== '' ? (string) $body['digest'] : null;
        $extensionOptions = [];
        if (array_key_exists('syncExtensions', $body) && is_bool($body['syncExtensions'])) {
            $extensionOptions['syncExtensions'] = $body['syncExtensions'];
        }
        if (($body['acceptExtensionLicense'] ?? null) === true) {
            $extensionOptions['acceptExtensionLicense'] = true;
        }
        if (isset($body['extensionRuntimes']) && is_array($body['extensionRuntimes'])) {
            $extensionOptions['extensionRuntimes'] = array_values(array_filter(
                $body['extensionRuntimes'],
                static fn (mixed $v): bool => is_string($v)
            ));
        }
        try {
            $result = $this->upgrade->apply(
                (string) $request->getAttribute('userId'),
                ($body['keepMaintenanceOn'] ?? null) === true,
                $packageId,
                $digest,
                ($body['allowDowngrade'] ?? null) === true,
                $extensionOptions
            );
        } catch (\FormLogic\Services\DowngradeNotConfirmedException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'downgrade_not_confirmed'], 409);
        } catch (\FormLogic\Services\UpgradeInProgressException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        } catch (\FormLogic\Services\StagedPackageMismatchException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'staged_package_mismatch'], 409);
        } catch (\RuntimeException $e) {
            $this->audit($request, 'admin.upgrade_failed', null, ['error' => mb_substr($e->getMessage(), 0, 300)]);
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 500);
        }
        $this->audit($request, 'admin.upgrade_apply', null, [
            'from' => $result['fromVersion'], 'to' => $result['toVersion'], 'backupId' => $result['backupId'],
        ]);
        return $this->jsonResponse($response, $result);
    }

    public function upgradeRollback(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $backupId = (string) ($body['backupId'] ?? '');
        if ($backupId === '' || ($body['confirm'] ?? null) !== true) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Send backupId and confirm: true'], 400);
        }
        $allowDowngrade = ($body['allowDowngrade'] ?? null) === true;
        try {
            $result = $this->upgrade->rollback($backupId, (string) $request->getAttribute('userId'), $allowDowngrade);
        } catch (\FormLogic\Services\DowngradeNotConfirmedException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'downgrade_not_confirmed'], 409);
        } catch (\FormLogic\Services\UpgradeInProgressException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.upgrade_rollback', null, ['backupId' => $backupId, 'allowDowngrade' => $allowDowngrade]);
        return $this->jsonResponse($response, $result);
    }

    public function upgradeRestoreDb(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        try {
            $result = $this->upgrade->restoreDatabase(
                (string) ($body['backupId'] ?? ''),
                (string) ($body['confirm'] ?? ''),
                (string) $request->getAttribute('userId')
            );
        } catch (\FormLogic\Services\UpgradeInProgressException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
        $this->audit($request, 'admin.restore_database', null, ['backupId' => (string) ($body['backupId'] ?? '')]);
        return $this->jsonResponse($response, $result);
    }

    public function upgradeExportDb(Request $request, Response $response): Response
    {
        try {
            $result = $this->upgrade->exportDatabaseBackup((string) $request->getAttribute('userId'));
        } catch (\FormLogic\Services\UpgradeInProgressException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Database export failed: ' . $e->getMessage()], 500);
        }
        $this->audit($request, 'admin.db_export', null, ['backupId' => $result['backupId']]);
        return $this->jsonResponse($response, $result);
    }

    public function upgradeDiscard(Request $request, Response $response): Response
    {
        try {
            $this->upgrade->discardStagedPackage();
        } catch (\FormLogic\Services\UpgradeInProgressException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage(), 'code' => 'upgrade_in_progress'], 409);
        }
        $this->audit($request, 'admin.upgrade_discard');
        return $this->jsonResponse($response, ['success' => true]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * A switch from the request: true, false, or null for anything else. Read as "not true", a
     * mistyped or missing one used to turn the thing off and answer that it had worked.
     */
    private static function flag(Request $request, string $name): ?bool
    {
        $value = ((array) ($request->getParsedBody() ?? []))[$name] ?? null;
        return is_bool($value) ? $value : null;
    }

    private function notAFlag(Response $response, string $name): Response
    {
        return $this->jsonResponse($response, ['error' => true, 'message' => "Provide {$name} as true or false"], 400);
    }

    private function safeResponseCount(string $formId): ?int
    {
        try {
            return $this->responses->getResponseCount($formId);
        } catch (\Throwable) {
            return null; // per-form store unreadable — count is informational
        }
    }

    private function audit(Request $request, string $action, ?string $resourceId = null, array $details = []): void
    {
        try {
            $sp = $request->getServerParams();
            $this->auditService?->log($action, 'admin', $resourceId, $request->getAttribute('userId'), \FormLogic\Helpers\IpResolver::fromEnvironment()->getClientIp($request), $details);
        } catch (\Throwable) {
            // audit is best-effort
        }
    }
}
