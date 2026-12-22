<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Services\AuthService;
use FormLogic\Services\AuditService;
use FormLogic\Services\FormService;
use FormLogic\Services\AppService;
use FormLogic\Services\ApiKeyService;
use FormLogic\Services\RateLimiterUnavailableException;
use FormLogic\Services\SecondFactorLockedException;
use FormLogic\Helpers\IpResolver;
use FormLogic\Helpers\AppUrl;
use FormLogic\Middleware\CsrfMiddleware;
use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Support\AfterResponse;
use FormLogic\Support\AppDomainSession;
use FormLogic\Support\Environment;
use FormLogic\Support\HostedActorContext;
use FormLogic\Support\SessionOriginPolicy;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class AuthController
{
    use JsonResponseTrait;

    /**
     * A field of a request's body as text: a string as it is, a number as it is written, anything else (an array, an
     * object, nothing) as no text, which each route answers as a field left out. Cast, an array said "Array to string
     * conversion" into the answer where PHP shows its warnings, and into the log where it does not.
     */
    private static function field(mixed $data, string $name): string
    {
        $value = is_array($data) ? ($data[$name] ?? null) : null;
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    private AuthService $authService;
    private IpResolver $ipResolver;
    private array $cookieConfig;
    private int $jwtExpiry;
    private LoggerInterface $logger;
    private ?AuditService $auditService;
    private string $csrfSecret;
    private ?FormService $formService;
    private ?AppService $appService;
    private ?ApiKeyService $apiKeyService;
    private ?\FormLogic\Database\MySQLConnection $db;

    public function __construct(AuthService $authService, array $cookieConfig = [], int $jwtExpiry = 86400, ?LoggerInterface $logger = null, ?AuditService $auditService = null, string $csrfSecret = '', ?FormService $formService = null, ?AppService $appService = null, ?ApiKeyService $apiKeyService = null, ?\FormLogic\Database\MySQLConnection $db = null, private ?\FormLogic\Services\TrashService $trashService = null, private ?\FormLogic\Services\MfaService $mfaService = null, private ?\FormLogic\Services\AppUserService $appUserService = null, private ?\FormLogic\Services\AppDomainService $appDomains = null, private ?\FormLogic\Services\AppDomainSignInService $domainSignIns = null, private ?\FormLogic\Services\AdminSupportActivity $adminActivity = null)
    {
        $this->db = $db;
        $this->authService = $authService;
        $this->ipResolver = IpResolver::fromEnvironment();
        $this->logger = $logger ?? new NullLogger();
        $this->auditService = $auditService;
        $this->csrfSecret = $csrfSecret;
        $this->formService = $formService;
        $this->appService = $appService;
        $this->apiKeyService = $apiKeyService;
        $this->cookieConfig = array_merge([
            'name' => 'formlogic_auth',
            'csrfName' => 'formlogic_csrf',
            'httpOnly' => true,
            'secure' => false,
            'sameSite' => 'Lax',
            'path' => '/',
            'domain' => '',
        ], $cookieConfig);
        $this->jwtExpiry = $jwtExpiry;
    }

    /**
     * Register a new user
     * POST /api/auth/register
     */
    public function register(Request $request, Response $response): Response
    {
        $data = $request->getParsedBody();
        if (!is_array($data)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Email and password are required',
            ], 400);
        }
        // Trim as early as possible so a pasted trailing space/newline can't produce a
        // stored email that silently mismatches the trimmed value login() looks up
        // (requestPasswordReset already trims for the same reason).
        $email = trim(self::field($data, 'email'));
        $password = is_string($data['password'] ?? null) ? $data['password'] : '';
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : null;
        if ($name !== null && mb_strlen($name) > 255) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Name must be 255 characters or fewer',
            ], 400);
        }

        if ($email === '' || $password === '') {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Email and password are required',
            ], 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Invalid email format',
            ], 400);
        }

        if (($pwError = \FormLogic\Services\AuthService::passwordError($password)) !== null) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $pwError,
            ], 400);
        }

        try {
            $result = $this->authService->register(
                $email,
                $password,
                $name !== '' ? $name : null,
                is_string($data['timezone'] ?? null) ? $data['timezone'] : null
            );

            // Set HttpOnly cookie with the token
            $response = $this->setAuthCookie($response, $result['token']);

            $this->audit($request, 'auth.register', 'user', $result['user']['id'] ?? null);

            // Return user data without token (token is in cookie)
            return $this->jsonResponse($response, [
                'user' => $result['user'],
            ], 201);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            // Known validation errors - safe to expose
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            $this->logger->error('Registration error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ], 500);
        }
    }

    /**
     * Login a user
     * POST /api/auth/login
     */
    public function login(Request $request, Response $response): Response
    {
        $data = $request->getParsedBody();
        // Trim as early as possible: a pasted trailing space/newline would otherwise flow into
        // the rate-limit key and the `WHERE email = :email` lookup as a distinct string, making
        // a legitimate login fail (and burn a rate-limit attempt) for a whitespace difference
        // register()/requestPasswordReset() already tolerate.
        $email = trim(self::field($data, 'email'));

        if ($email === '' || !is_string($data['password'] ?? null) || $data['password'] === '') {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Email and password are required',
            ], 400);
        }

        // Get client IP for rate limiting
        $ipAddress = $this->getClientIp($request);

        try {
            $result = $this->authService->login($email, $data['password'], $ipAddress);

            // MFA gate: with two-factor ON and no valid remembered-browser token,
            // the password alone must not mint a session — hand back a short-lived
            // pending token and let POST /auth/mfa/verify finish the login. A
            // browser the user chose to remember (cookie token hashed + tracked in
            // mfa_trusted_browsers) skips the code and updates its last_used_at.
            $userId = (string) ($result['user']['id'] ?? '');
            if ($this->mfaService !== null && $userId !== '' && $this->mfaService->isEnabled($userId)) {
                $trust = $request->getCookieParams()[\FormLogic\Services\MfaService::TRUST_COOKIE] ?? null;
                $user = $this->authService->getUserById($userId);
                if (!$this->mfaService->checkTrust($userId, is_string($trust) ? $trust : null)) {
                    // No new prompt while the account is over its budget of code answers: each
                    // prompt would be refused unread anyway (MfaService::secondFactorAttempt).
                    if ($this->mfaService->secondFactorLocked($userId)) {
                        return $this->codeNotRead($request, $response, $userId, new SecondFactorLockedException($this->mfaService->secondFactorMinutesLeft()));
                    }
                    $mfaToken = '';
                    if ($user !== null) {
                        // The token's jti is registered as a ONE-TIME server-side
                        // challenge — the code exchange claims it atomically, so a
                        // replayed pending token cannot mint a second session
                        // (audit MFA-001).
                        $pending = $this->authService->issueMfaPendingToken($user);
                        $this->mfaService->registerChallenge($userId, $pending['jti'], \FormLogic\Services\AuthService::MFA_PENDING_TTL);
                        $mfaToken = $pending['token'];
                    }
                    $this->audit($request, 'auth.login.mfa_challenge', 'user', $userId);
                    return $this->jsonResponse($response, [
                        'mfaRequired' => true,
                        'mfaToken' => $mfaToken,
                    ]);
                }
                // A browser the account remembers stands for the code: the sign-in is whole.
                if ($user !== null) {
                    $this->authService->signInCompleted($user);
                }
            }

            // Set HttpOnly cookie with the token
            $response = $this->setAuthCookie($response, $result['token']);

            $this->audit($request, 'auth.login', 'user', $result['user']['id'] ?? null);

            // Return user data without token (token is in cookie)
            return $this->jsonResponse($response, [
                'user' => $result['user'],
            ]);
        } catch (\FormLogic\Services\RateLimiterUnavailableException $e) {
            // High-risk limiter outage: fail closed with a retryable 503
            // (audit RATE-001) — the caller did nothing wrong.
            $this->logger->error('Login refused: rate-limit store unavailable (failing closed)');
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
                'retryable' => true,
            ], 503);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            // Known validation/auth errors - safe to expose
            $statusCode = str_contains($e->getMessage(), 'Too many login attempts') ? 429 : 401;
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], $statusCode);
        } catch (\Exception $e) {
            $this->logger->error('Login error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ], 500);
        }
    }

    /**
     * Get client IP address from request securely.
     *
     * Uses IpResolver which only trusts X-Forwarded-For headers when the
     * request comes from a configured trusted proxy. This prevents IP spoofing
     * attacks where attackers send fake X-Forwarded-For headers to bypass
     * rate limiting.
     *
     * To configure trusted proxies, set the TRUSTED_PROXIES environment variable
     * to a comma-separated list of IP addresses or CIDR ranges.
     * Example: TRUSTED_PROXIES=10.0.0.0/8,172.16.0.1
     */
    private function getClientIp(Request $request): string
    {
        return $this->ipResolver->getClientIp($request);
    }

    /**
     * Get current user profile
     * GET /api/auth/me
     */
    public function me(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');

        if (!$user) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Not authenticated',
            ], 401);
        }

        // A returning browser can retain its HttpOnly session after the readable cookie is lost.
        // Repair the companion only for the exact cookie AuthMiddleware authenticated on this read.
        $response = $response->withHeader('Cache-Control', 'no-store');
        $cookies = $request->getCookieParams();
        $auth = $cookies[$this->cookieConfig['name']] ?? null;
        $csrf = $cookies[$this->cookieConfig['csrfName']] ?? null;
        $session = $request->getAttribute(HostedActorContext::SESSION_ATTRIBUTE);
        $domainSession = $request->getAttribute(AppDomainSession::ATTRIBUTE) !== null;
        if (!$request->hasHeader('Authorization') && $this->csrfSecret !== '' && is_string($auth) && $auth !== ''
            && is_string($session) && hash_equals($session, HostedActorContext::sessionId($auth))
            && (!is_string($csrf) || !hash_equals(CsrfMiddleware::tokenForAuth($auth, $this->csrfSecret), $csrf))) {
            $response = $this->setCsrfCookie($response, $auth, $domainSession);
        }

        // Returning demo sessions restore via /auth/me (never hitting /demo/start), so the seed
        // epoch rides along here too — otherwise a reopened demo tab keeps a stale local overlay.
        $decorated = $this->decorateUser($user);
        if (!empty($decorated['isDemo'])) {
            return $this->jsonResponse($response, [
                'user' => $decorated,
                'seedEpoch' => $this->readDemoSeedEpoch(),
            ]);
        }

        if ($domainSession) {
            $decorated = $this->domainUser($decorated);
        }
        return $this->jsonResponse($response, [
            'user' => $decorated,
        ]);
    }

    /** The shared public demo account's email (also used to detect demo sessions). */
    private function demoEmail(): string
    {
        $email = $_ENV['DEMO_EMAIL'] ?? 'demo@formlogic.local';
        return is_string($email) && $email !== '' ? $email : 'demo@formlogic.local';
    }

    /** The public workspace demo is independent of the types of packs listed in the catalogue. */
    public static function demoEnabled(): bool
    {
        // Preserve the documented default on existing installations. An explicit
        // negative or invalid value must disable both discovery and sign-in.
        return filter_var(Environment::get('DEMO_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN);
    }

    /** User payload + `isDemo` (demo banner) and `isAdmin` (admin panel access) flags.
     *  Login/register decorate through the same AuthService helper, so every
     *  endpoint that hands the SPA a user agrees on these computed flags. */
    private function decorateUser($user): array
    {
        return $this->authService->userPayload($user);
    }

    /** Current demo seed epoch (bumped by provisioning whenever the shared demo data is
     *  regenerated) — clients purge their browser-local overlay on mismatch. */
    private function readDemoSeedEpoch(): ?string
    {
        if ($this->db === null) {
            return null;
        }
        try {
            $stmt = $this->db->getConnection()->query("SELECT meta_value FROM system_meta WHERE meta_key = 'demo_seed_epoch'");
            $val = $stmt ? $stmt->fetchColumn() : false;
            return ($val !== false && $val !== null && $val !== '') ? (string) $val : null;
        } catch (\Throwable $e) {
            return null; // table may not exist yet — epoch purging is best-effort
        }
    }

    /**
     * Start (or resume) the public no-signup demo: mint a session cookie for the shared
     * "Demo" account without a password, so a visitor lands in the full product with the
     * demo apps + sample data already there.
     * POST /api/demo/start
     */
    public function demoStart(Request $request, Response $response): Response
    {
        if (!self::demoEnabled()) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'The live demo is not available right now.'], 403);
        }

        $user = $this->authService->ensureDemoUser($this->demoEmail());
        $token = $this->authService->issueToken($user);
        $response = $this->setAuthCookie($response, $token);

        if ($this->auditService) {
            try {
                $this->auditService->log('demo.start', 'user', $user->id, $user->id, $this->ipResolver->getClientIp($request), []);
            } catch (\Throwable $e) {
                // best-effort audit only
            }
        }

        // The seed epoch bumps whenever provisioning (re)generates the demo data. Clients compare
        // it to their stored value and purge their IndexedDB overlay on mismatch — browser-local
        // records referencing a replaced dataset would otherwise dangle forever.
        return $this->jsonResponse($response, ['user' => $this->decorateUser($user), 'seedEpoch' => $this->readDemoSeedEpoch()]);
    }

    /**
     * Public list of the demoable apps (published apps owned by the Demo account),
     * so the landing page can render cards that deep-link into each one.
     * GET /api/demo/apps
     */
    public function demoApps(Request $request, Response $response): Response
    {
        if (!self::demoEnabled() || $this->appService === null || \FormLogic\Services\SoftnPackCatalog::softnOnly()) {
            return $this->jsonResponse($response, ['apps' => []]);
        }

        $user = $this->authService->ensureDemoUser($this->demoEmail());
        $apps = $this->appService->getAllApps($user->id);
        // Pack name + tags per app, so the landing browser can search by them too.
        $packInfo = $this->appService->getPackInfoByApp($user->id);
        $out = [];
        foreach ($apps as $app) {
            if (($app['status'] ?? '') !== 'published') {
                continue;
            }
            $info = $packInfo[$app['id'] ?? ''] ?? ['packName' => '', 'catalogSlug' => '', 'tags' => []];
            $settings = is_array($app['settings'] ?? null) ? $app['settings'] : [];
            // Companion SoftN apps are surfaced alongside their paired Form Apps (and inside the Demo
            // workspace /apps list), so the landing demo grid stays 1 card per business pack and every
            // entry in GET /api/demo/apps exposes forms + its linked SoftN app slug.
            if (!empty($settings['softnApp']) && !empty($settings['demoSandboxPackSlug'])) {
                continue;
            }
            $theme = is_array($app['theme'] ?? null) ? $app['theme'] : [];
            $out[] = [
                'slug' => $app['slug'] ?? null,
                'name' => $app['name'] ?? 'App',
                'description' => $app['description'] ?? '',
                'logoUrl' => $app['logoUrl'] ?? null,
                'icon' => is_string($settings['icon'] ?? null) ? $settings['icon'] : null,
                'accent' => is_string($theme['primaryColor'] ?? null) ? $theme['primaryColor'] : null,
                'packName' => $info['packName'],
                'catalogSlug' => $info['catalogSlug'] ?? '',
                'tags' => $info['tags'],
                'softnAppId' => is_string($settings['linkedSoftnAppId'] ?? null) ? $settings['linkedSoftnAppId'] : null,
                'softnAppSlug' => is_string($settings['linkedSoftnAppSlug'] ?? null) ? $settings['linkedSoftnAppSlug'] : null,
                'softnAppName' => is_string($settings['linkedSoftnAppName'] ?? null) ? $settings['linkedSoftnAppName'] : null,
                'companionSoftnPackSlug' => is_string($settings['companionSoftnPackSlug'] ?? null) ? $settings['companionSoftnPackSlug'] : null,
            ];
        }

        return $this->jsonResponse($response, ['apps' => $out]);
    }

    /**
     * Public list of demoable STANDALONE forms (published, owned by the Demo
     * account, not attached to any app — the public /form/{id} runtime only
     * serves those), so the landing page can render try-it-now form examples
     * with QR codes. GET /api/demo/forms
     */
    public function demoForms(Request $request, Response $response): Response
    {
        if (!self::demoEnabled() || $this->db === null) {
            return $this->jsonResponse($response, ['forms' => []]);
        }

        $user = $this->authService->ensureDemoUser($this->demoEmail());
        try {
            $stmt = $this->db->getConnection()->prepare(
                "SELECT f.id, f.title, f.description, f.icon,
                        (f.logic_script IS NOT NULL AND f.logic_script != '') AS has_logic
                 FROM forms f
                 WHERE f.user_id = :uid AND f.status = 'published'
                   AND NOT EXISTS (SELECT 1 FROM app_forms af WHERE af.form_id = f.id)
                 ORDER BY f.created_at ASC"
            );
            $stmt->execute(['uid' => $user->id]);
            $out = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[] = [
                    'id' => $row['id'],
                    'title' => $row['title'],
                    'description' => $row['description'] ?? '',
                    'icon' => $row['icon'] ?? null,
                    'hasLogic' => (bool) $row['has_logic'],
                ];
            }
            return $this->jsonResponse($response, ['forms' => $out]);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['forms' => []]);
        }
    }

    /**
     * Update user profile
     * PUT /api/auth/me
     */
    public function updateProfile(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $data = $request->getParsedBody();

        if (!$user) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Not authenticated',
            ], 401);
        }

        try {
            // Only allow known fields to prevent mass-assignment
            $allowedFields = ['name', 'email', 'password', 'currentPassword', 'timezone'];
            $filteredData = array_intersect_key($data ?? [], array_flip($allowedFields));
            $updatedUser = $this->authService->updateUser($user->id, $filteredData);

            // Audit security-critical profile changes
            $auditDetails = [];
            if (isset($filteredData['password'])) {
                $auditDetails['passwordChanged'] = true;
            }
            if (isset($filteredData['email']) && $filteredData['email'] !== $user->email) {
                $auditDetails['emailChanged'] = true;
                $auditDetails['previousEmail'] = $user->email;
            }
            if (!empty($auditDetails)) {
                $this->audit($request, 'auth.profile_update', 'user', $user->id, $auditDetails);
            }

            // A credential change (email or password) bumps token_version, which
            // revokes the current JWT. Re-issue a fresh cookie so the user stays
            // signed in on this device instead of being silently 401'd on the
            // next request.
            $credentialChanged = isset($filteredData['password'])
                || (isset($filteredData['email']) && strtolower((string) $filteredData['email']) !== strtolower((string) $user->email));
            if ($credentialChanged && $updatedUser) {
                $response = $this->setAuthCookie($response, $this->authService->issueToken($updatedUser));
            }

            return $this->jsonResponse($response, [
                'user' => $this->decorateUser($updatedUser),
            ]);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            $this->logger->error('Profile update error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ], 500);
        }
    }

    /**
     * Request a password reset link.
     * POST /api/auth/forgot-password
     */
    public function forgotPassword(Request $request, Response $response): Response
    {
        $data = $request->getParsedBody();
        $email = trim(self::field($data, 'email'));

        // Always respond success regardless of whether the email exists, to avoid
        // account enumeration.
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            try {
                // Count before trusted-link resolution. A missing APP_URL must
                // not silently disable the enumeration-safe per-email limit.
                $this->authService->consumePasswordResetAttempt($email);
                // SECURITY: the reset-link host must be server-trusted only — never
                // from the request body (would let an attacker point a victim's
                // valid reset token at their own domain = account takeover).
                $base = AppUrl::frontendBase($request) . '/reset-password';
                // Finding the account, making the token and sending the mail all happen after
                // the answer: up to here an address with an account and one without take the same
                // path, so the time this takes says nothing about which it is. The floor is for
                // servers that hold the connection open while this runs.
                AfterResponse::runWithFloor(function () use ($email, $base): void {
                    try {
                        $this->authService->requestPasswordReset($email, $base, false);
                    } catch (\Throwable $e) {
                        $this->logger->error('Password reset request error', ['exception' => $e->getMessage()]);
                    }
                });
            } catch (\FormLogic\Services\RateLimiterUnavailableException $e) {
                // High-risk limiter outage: fail closed, retryable (audit RATE-001).
                // Safe to surface distinctly — it reveals an OPERATIONAL state,
                // nothing about whether an account exists.
                $this->logger->error('Password reset refused: rate-limit store unavailable (failing closed)');
                return $this->jsonResponse($response, [
                    'error' => true,
                    'message' => $e->getMessage(),
                    'retryable' => true,
                ], 503);
            } catch (\RuntimeException $e) {
                // The per-email rate limit is the ONE exception safe to surface distinctly:
                // it only reveals "this email string was submitted too many times", a fact
                // the caller already knows since they're the one submitting it — never
                // whether an account exists. Every other error (including "no account",
                // which never throws in the first place) falls through to the same generic
                // 200 below, exactly as before.
                if (str_contains($e->getMessage(), 'Too many password reset requests')) {
                    return $this->jsonResponse($response, [
                        'error' => true,
                        'message' => $e->getMessage(),
                    ], 429);
                }
                $this->logger->error('Password reset request error', ['exception' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('Password reset request error', ['exception' => $e->getMessage()]);
            }
        }

        return $this->jsonResponse($response, [
            'message' => 'If an account exists for that email, a reset link has been sent.',
        ]);
    }

    /**
     * Complete a password reset with a token.
     * POST /api/auth/reset-password
     */
    public function resetPassword(Request $request, Response $response): Response
    {
        $data = $request->getParsedBody();
        $token = self::field($data, 'token');
        $password = self::field($data, 'password');

        if ($token === '' || $password === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Token and new password are required'], 400);
        }

        try {
            $this->authService->resetPassword($token, $password);
            return $this->jsonResponse($response, ['message' => 'Your password has been reset. You can now sign in.']);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        } catch (\Exception $e) {
            $this->logger->error('Password reset error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'An unexpected error occurred'], 500);
        }
    }

    /**
     * Export the authenticated user's account data (GDPR portability).
     * GET /api/auth/me/export
     */
    public function exportData(Request $request, Response $response): Response
    {
        $userId = $request->getAttribute('userId');
        $user = $request->getAttribute('user');
        if (!$userId || !$user) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not authenticated'], 401);
        }

        // Paginate to completion — getAllForms defaults to 50, which would
        // silently omit forms beyond the first page from this GDPR export.
        $forms = [];
        if ($this->formService) {
            $offset = 0;
            do {
                $batch = $this->formService->getAllForms($userId, ['limit' => 1000, 'offset' => $offset]);
                $forms = array_merge($forms, $batch);
                $offset += 1000;
            } while (count($batch) === 1000);
        }
        // Apps the user owns or belongs to, and API-key metadata (never the secret). Both are
        // small, bounded sets — no need to stream. An app the user is a member of comes as the
        // app list gives it to them (AppMemberView): only one they can open, narrowed to the
        // forms they can use. Its owner's config is not the member's data.
        $apps = [];
        foreach ($this->appService ? $this->appService->getAllApps($userId) : [] as $app) {
            if (($app['ownerId'] ?? null) !== $userId) {
                $app = \FormLogic\Helpers\AppMemberView::forMember($app, (string) $userId, $this->appService, $this->appUserService);
                if ($app === null) {
                    continue;
                }
            }
            $apps[] = $app;
        }
        $apiKeys = $this->apiKeyService ? $this->apiKeyService->listKeys($userId) : [];

        $payload = [
            'exportedAt' => date('c'),
            'user' => $user->toArray(),
            'forms' => $forms,
            'apps' => $apps,
            'apiKeys' => $apiKeys,
            'included' => ['account profile', 'forms you own', 'apps you own or belong to', 'API key metadata (no secret values)'],
            'excluded' => [
                "per-form responses — export them from each form's analytics page (CSV / JSON / SQLite)",
                'secrets (API key values, passwords, webhook signing secrets) are never included',
            ],
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
        $response->getBody()->write($json);
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Content-Disposition', 'attachment; filename="formlogic-my-data.json"');
    }

    /**
     * Delete the authenticated user's account and owned resources (GDPR erasure).
     * DELETE /api/auth/me
     */
    public function deleteAccount(Request $request, Response $response): Response
    {
        if ($blocked = $this->blockIfDemo($request, $response, 'This is a shared live demo — the demo account can\'t be deleted.')) {
            return $blocked;
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not authenticated'], 401);
        }

        $data = $request->getParsedBody();
        $password = self::field($data, 'password');
        if ($password === '' || !$this->authService->verifyPassword($userId, $password)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Your current password is required to delete your account'], 400);
        }

        try {
            // The one erasure engine (shared with the admin panel's delete-user):
            // constructed from THIS controller's deps so tests that stub them
            // exercise the same flow.
            $result = (new \FormLogic\Services\AccountErasureService(
                $this->authService,
                $this->formService,
                $this->appService,
                $this->trashService,
                $this->logger,
                $this->db?->getConnection()
            ))->erase($userId);

            if (!$result['completed']) {
                $this->audit($request, 'auth.account_delete_incomplete', 'user', $userId);
                return $this->jsonResponse($response, [
                    'error' => true,
                    'status' => 'failed',
                    'retryable' => true,
                    'failedApps' => $result['failedApps'],
                    'failedForms' => $result['failedForms'],
                    'pendingCleanup' => $result['pendingCleanup'],
                    'pendingTrash' => $result['pendingTrash'],
                    'pendingEncryption' => $result['pendingEncryption'],
                    'message' => 'Some of your data could not be deleted, so your account was NOT closed. Nothing is lost — please retry; deletion resumes where it left off.',
                ], 503);
            }

            $this->audit($request, 'auth.account_delete', 'user', $userId);

            $response = $this->clearAuthCookie($response);
            return $this->jsonResponse($response, ['status' => 'completed', 'message' => 'Your account has been deleted.']);
        } catch (\Exception $e) {
            $this->logger->error('Account deletion error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, ['error' => true, 'status' => 'failed', 'retryable' => true, 'message' => 'Failed to delete account — nothing was finalized; please retry.'], 500);
        }
    }

    /**
     * Logout user
     * POST /api/auth/logout
     */
    public function logout(Request $request, Response $response): Response
    {
        $userId = $request->getAttribute('userId');
        $this->audit($request, 'auth.logout', 'user', $userId);

        // Invalidate the user's outstanding JWTs (sign out everywhere), so a token
        // that was captured before logout can no longer be used.
        // Exception: the shared public demo account. Every visitor shares this one
        // user row, so bumping its token_version here would sign out every OTHER
        // concurrent demo visitor too (trivial platform-wide DoS on the live demo).
        // A real "everywhere" revoke is unnecessary anyway for a shared/ephemeral
        // identity — the cookie clear below already ends this visitor's session.
        $user = $request->getAttribute('user');
        $isDemo = $user && $user->email === $this->demoEmail();
        // Another exception: a session on an app's connected domain ends here alone. It is the
        // one session a domain's owner could be holding, and it must not sign the member out
        // of the platform and every other device for them.
        $signIn = $request->getAttribute(AppDomainSession::ATTRIBUTE);
        $domainSession = is_array($signIn);
        if ($domainSession) {
            $this->domainSignIns?->end($signIn['signInId']);
        } elseif ($userId && !$isDemo) {
            $this->authService->revokeTokens($userId);
        }

        // Clear the auth cookie by setting it to expire in the past
        $response = $this->clearAuthCookie($response, $domainSession);

        return $this->jsonResponse($response, [
            'message' => 'Logged out successfully',
        ]);
    }

    /**
     * Whether support may edit code in this account, and what administrators have done in it.
     * GET /api/auth/support-access
     */
    public function supportAccess(Request $request, Response $response): Response
    {
        $userId = (string) $request->getAttribute('userId');
        return $this->jsonResponse($response->withHeader('Cache-Control', 'no-store'), [
            'until' => $this->authService->supportAccessUntil($userId),
            'activity' => $this->adminActivity?->recentFor($userId) ?? [],
        ]);
    }

    /** PUT /api/auth/support-access {allow}: for a day, or ended now. */
    public function setSupportAccess(Request $request, Response $response): Response
    {
        if ($blocked = $this->blockIfDemo($request, $response)) {
            return $blocked;
        }
        $userId = (string) $request->getAttribute('userId');
        $allow = ($request->getParsedBody()['allow'] ?? null) === true;
        $until = $this->authService->setSupportAccess($userId, $allow);
        $this->audit($request, 'auth.support_access', 'user', $userId, ['allow' => $allow]);
        return $this->jsonResponse($response, ['until' => $until]);
    }

    /**
     * A one-time code for an app's connected domain, for the member signed in here who agreed to
     * continue there. POST /api/auth/app-domain/code {origin}
     */
    public function appDomainCode(Request $request, Response $response): Response
    {
        if ($this->appDomains === null || $this->domainSignIns === null) {
            return $this->jsonError($response, 'Custom domains are not available', 503);
        }
        if ($blocked = $this->blockIfDemo($request, $response, 'The demo cannot sign in to other sites.')) {
            return $blocked;
        }
        $data = $request->getParsedBody();
        $origin = SessionOriginPolicy::normalizeOrigin(is_string($data['origin'] ?? null) ? $data['origin'] : '');
        $host = $origin === null ? null : parse_url($origin, PHP_URL_HOST);
        $app = is_string($host) ? $this->appDomains->resolveAppSlugByHost($host) : null;
        // The member is shown the host, so a code goes to that host's own HTTPS and no other port.
        $secure = Environment::get('APP_ENV') === 'development'
            || (str_starts_with((string) $origin, 'https://') && parse_url((string) $origin, PHP_URL_PORT) === null);
        if ($app === null || !$secure) {
            return $this->jsonError($response, 'That domain is not connected to an app', 404);
        }
        $code = $this->domainSignIns->issueCode((string) $request->getAttribute('userId'), $app['id'], (string) $host);
        $this->audit($request, 'auth.app_domain.code', 'app', $app['id'], ['host' => $host]);
        return $this->jsonResponse($response->withHeader('Cache-Control', 'no-store'), ['code' => $code]);
    }

    /**
     * The domain's half of the above: its code for a session limited to its app, in a cookie that
     * never takes the platform's Domain (a browser drops one that names another site). Admitted by
     * CsrfMiddleware for a connected domain alone. POST /api/auth/app-domain/exchange {code}
     */
    public function appDomainExchange(Request $request, Response $response): Response
    {
        $domain = $request->getAttribute(AppDomainSession::SIGN_IN_ATTRIBUTE);
        $data = $request->getParsedBody();
        $code = is_string($data['code'] ?? null) ? $data['code'] : '';
        $signIn = is_array($domain) && $code !== ''
            ? $this->domainSignIns?->exchange($code, $domain['appId'], $domain['host'], $this->jwtExpiry)
            : null;
        $user = $signIn !== null ? $this->authService->getUserById($signIn['userId']) : null;
        if ($user === null) {
            return $this->jsonError($response, 'This sign-in has expired. Please try again.', 400);
        }
        $response = $this->setAuthCookie($response, $this->authService->issueAppDomainToken($user->id, $domain['appId'], $domain['host'], $signIn['id']), true);
        $this->audit($request, 'auth.app_domain.signed_in', 'app', $domain['appId'], ['host' => $domain['host'], 'userId' => $user->id]);
        return $this->jsonResponse($response, ['user' => $this->domainUser($this->authService->userPayload($user))]);
    }

    /**
     * What a domain is told about who signed in: what the member agreed to on the way there. Whether
     * they are an administrator or have two-factor on is no business of an app's owner.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function domainUser(array $user): array
    {
        return array_intersect_key($user, ['id' => true, 'email' => true, 'name' => true]) + ['domainSession' => true];
    }

    /**
     * Set the authentication cookie with the JWT token
     */
    private function setAuthCookie(Response $response, string $token, bool $hostOnly = false): Response
    {
        $cookieParts = [
            $this->cookieConfig['name'] . '=' . urlencode($token),
            'Path=' . $this->cookieConfig['path'],
            'HttpOnly',
            'SameSite=' . $this->cookieConfig['sameSite'],
            'Max-Age=' . $this->jwtExpiry,
        ];

        if ($this->cookieConfig['secure']) {
            $cookieParts[] = 'Secure';
        }

        if (!$hostOnly && !empty($this->cookieConfig['domain'])) {
            $cookieParts[] = 'Domain=' . $this->cookieConfig['domain'];
        }

        $response = $response->withAddedHeader('Set-Cookie', implode('; ', $cookieParts));

        // Set CSRF token (bound to this auth token) as a non-HttpOnly cookie so JS can read it
        $response = $this->setCsrfCookie($response, $token, $hostOnly);

        return $response;
    }

    /**
     * Clear the authentication cookie
     */
    private function clearAuthCookie(Response $response, bool $hostOnly = false): Response
    {
        $cookieParts = [
            $this->cookieConfig['name'] . '=',
            'Path=' . $this->cookieConfig['path'],
            'HttpOnly',
            'SameSite=' . $this->cookieConfig['sameSite'],
            'Max-Age=0',
            'Expires=Thu, 01 Jan 1970 00:00:00 GMT',
        ];

        if ($this->cookieConfig['secure']) {
            $cookieParts[] = 'Secure';
        }

        if (!$hostOnly && !empty($this->cookieConfig['domain'])) {
            $cookieParts[] = 'Domain=' . $this->cookieConfig['domain'];
        }

        $response = $response->withAddedHeader('Set-Cookie', implode('; ', $cookieParts));

        // Clear the CSRF cookie too
        $response = $this->clearCsrfCookie($response, $hostOnly);

        return $response;
    }

    /**
     * Set CSRF token cookie (non-HttpOnly so frontend JS can read it)
     */
    private function setCsrfCookie(Response $response, string $authToken, bool $hostOnly = false): Response
    {
        // Bind the CSRF token to this session's auth token (HMAC) so it can't be
        // replayed against a different session. The middleware recomputes + verifies.
        $csrfToken = CsrfMiddleware::tokenForAuth($authToken, $this->csrfSecret);

        $cookieParts = [
            $this->cookieConfig['csrfName'] . '=' . $csrfToken,
            'Path=' . $this->cookieConfig['path'],
            'SameSite=' . $this->cookieConfig['sameSite'],
            'Max-Age=' . $this->jwtExpiry,
        ];

        if ($this->cookieConfig['secure']) {
            $cookieParts[] = 'Secure';
        }

        if (!$hostOnly && !empty($this->cookieConfig['domain'])) {
            $cookieParts[] = 'Domain=' . $this->cookieConfig['domain'];
        }

        return $response->withAddedHeader('Set-Cookie', implode('; ', $cookieParts));
    }

    /**
     * Clear the CSRF cookie
     */
    private function clearCsrfCookie(Response $response, bool $hostOnly = false): Response
    {
        $cookieParts = [
            $this->cookieConfig['csrfName'] . '=',
            'Path=' . $this->cookieConfig['path'],
            'SameSite=' . $this->cookieConfig['sameSite'],
            'Max-Age=0',
            'Expires=Thu, 01 Jan 1970 00:00:00 GMT',
        ];

        if ($this->cookieConfig['secure']) {
            $cookieParts[] = 'Secure';
        }

        if (!$hostOnly && !empty($this->cookieConfig['domain'])) {
            $cookieParts[] = 'Domain=' . $this->cookieConfig['domain'];
        }

        return $response->withAddedHeader('Set-Cookie', implode('; ', $cookieParts));
    }

    private function audit(Request $request, string $action, string $resourceType, ?string $resourceId, array $details = []): void
    {
        if ($this->auditService === null) return;
        $ip = $this->getClientIp($request);
        $this->auditService->log($action, $resourceType, $resourceId, $request->getAttribute('userId'), $ip, $details);
    }

    // ── Multi-factor authentication (TOTP) ──────────────────────────────────

    /**
     * Finish a two-step login: exchange the pending token from login() plus a
     * TOTP (or recovery) code for the real session cookie. Public + rate
     * limited; listed in CsrfMiddleware's cookie-setting routes (JSON guard).
     * POST /api/auth/mfa/verify { mfaToken, code, rememberBrowser? }
     */
    public function mfaVerify(Request $request, Response $response): Response
    {
        if ($this->mfaService === null) {
            return $this->jsonError($response, 'Two-factor authentication is not available', 503);
        }
        $data = $request->getParsedBody();
        $mfaToken = self::field($data, 'mfaToken');
        $code = self::field($data, 'code');
        if ($mfaToken === '' || $code === '') {
            return $this->jsonError($response, 'A verification code is required', 400);
        }
        $pending = $this->authService->consumeMfaPendingToken($mfaToken);
        if ($pending === null) {
            return $this->jsonError($response, 'Your sign-in expired — enter your password again', 401);
        }
        $user = $pending['user'];
        // One-time challenge gate (audit MFA-001): every answer burns an attempt
        // from the per-token budget, and a consumed/expired/unknown challenge —
        // including a replayed token that already minted a session — refuses.
        if (!$this->mfaService->challengeAttempt($pending['jti'])) {
            $this->audit($request, 'auth.mfa.failed', 'user', $user->id, ['reason' => 'challenge_spent']);
            return $this->jsonError($response, 'Your sign-in expired — enter your password again', 401);
        }
        // The account's own budget, across every prompt and address: a prompt's five answers
        // bound nobody who can sign in with the password again for a fresh one. Counted before
        // the code is read, and refused if it cannot be counted.
        $withinBudget = $this->mfaService->secondFactorAttempt($user->id);
        if ($withinBudget !== true) {
            return $this->codeNotRead($request, $response, $user->id, $withinBudget === null
                ? new RateLimiterUnavailableException()
                : new SecondFactorLockedException($this->mfaService->secondFactorMinutesLeft()));
        }
        if (!$this->mfaService->verifyChallenge($user->id, $code)) {
            $this->audit($request, 'auth.mfa.failed', 'user', $user->id);
            return $this->jsonError($response, 'That code didn\'t match — check your authenticator app and try again', 401);
        }
        // Correct code — atomically claim the challenge; exactly one exchange of
        // this pending token can win, however the requests race.
        if (!$this->mfaService->claimChallenge($pending['jti'])) {
            $this->audit($request, 'auth.mfa.failed', 'user', $user->id, ['reason' => 'challenge_replayed']);
            return $this->jsonError($response, 'Your sign-in expired — enter your password again', 401);
        }
        // The sign-in is whole: both counts against the account end.
        $this->mfaService->secondFactorPassed($user->id);
        $this->authService->signInCompleted($user);

        $response = $this->setAuthCookie($response, $this->authService->issueToken($user));
        $remember = !empty($data['rememberBrowser']);
        if ($remember) {
            $trustToken = $this->mfaService->mintTrust($user->id, $request->getHeaderLine('User-Agent'));
            $response = $this->setMfaTrustCookie($response, $trustToken);
        }
        $this->audit($request, 'auth.login', 'user', $user->id, ['mfa' => true, 'rememberedBrowser' => $remember]);
        return $this->jsonResponse($response, ['user' => $this->authService->userPayload($user)]);
    }

    /**
     * The answer to a code that was not read, wherever it was asked for: the account is over its
     * budget of code answers (429, the wait in the message), or the answer could not be counted
     * (a retryable 503 — the caller did nothing wrong, and an outage is not a free run at the code).
     */
    private function codeNotRead(Request $request, Response $response, string $userId, SecondFactorLockedException|RateLimiterUnavailableException $refusal): Response
    {
        if ($refusal instanceof RateLimiterUnavailableException) {
            $this->logger->error('Two-factor code refused: rate-limit store unavailable (failing closed)');
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $refusal->getMessage(),
                'retryable' => true,
            ], 503);
        }
        $this->audit($request, 'auth.mfa.failed', 'user', $userId, ['reason' => 'account_budget']);
        return $this->jsonError($response, $refusal->getMessage(), 429);
    }

    /** Settings payload: enabled/pending state, recovery-code count, trusted browsers. GET /api/auth/mfa */
    public function mfaStatus(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || $this->mfaService === null) {
            return $this->jsonError($response, 'Not authenticated', 401);
        }
        $trust = $request->getCookieParams()[\FormLogic\Services\MfaService::TRUST_COOKIE] ?? null;
        return $this->jsonResponse($response, $this->mfaService->status($user->id, is_string($trust) ? $trust : null));
    }

    /**
     * Start enrollment: fresh secret + otpauth URI (QR rendered client-side). A session alone must
     * not choose the second factor: a stolen one would lock its owner out, and on an administrator
     * it would pass the admin gate. POST /api/auth/mfa/setup { password }
     */
    public function mfaSetup(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || $this->mfaService === null) {
            return $this->jsonError($response, 'Not authenticated', 401);
        }
        if ($blocked = $this->blockIfDemo($request, $response)) {
            return $blocked;
        }
        $body = $request->getParsedBody();
        // A page from before setup needed a password sends none. "Incorrect password" had an
        // administrator looking for what was wrong with a password nobody had asked them for.
        if (!is_array($body) || !array_key_exists('password', $body)) {
            return $this->jsonError($response, 'This page is out of date, so it did not ask for your password. Reload it and try again.', 403, 'password_required');
        }
        if (!$this->authService->verifyPassword($user->id, (string) $body['password'])) {
            return $this->jsonError($response, 'Incorrect password', 403, 'password_required');
        }
        try {
            return $this->jsonResponse($response, $this->mfaService->beginSetup($user->id, $user->email));
        } catch (\RuntimeException $e) {
            return $this->jsonError($response, $e->getMessage(), 400);
        }
    }

    /** Prove the authenticator + switch MFA on. Returns the one-time recovery codes. POST /api/auth/mfa/enable { code } */
    public function mfaEnable(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || $this->mfaService === null) {
            return $this->jsonError($response, 'Not authenticated', 401);
        }
        if ($blocked = $this->blockIfDemo($request, $response)) {
            return $blocked;
        }
        $data = $request->getParsedBody();
        try {
            $codes = $this->mfaService->enable($user->id, self::field($data, 'code'));
            // A session from before two-factor mustn't pass as one from after it: any other ends.
            $this->authService->revokeTokens($user->id);
            $fresh = $this->authService->getUserById($user->id);
            if ($fresh !== null) {
                $response = $this->setAuthCookie($response, $this->authService->issueToken($fresh));
            }
            $this->audit($request, 'auth.mfa.enabled', 'user', $user->id);
            return $this->jsonResponse($response, ['enabled' => true, 'recoveryCodes' => $codes]);
        } catch (SecondFactorLockedException | RateLimiterUnavailableException $e) {
            // The setup's code is counted against the account like any other (MfaService::enable).
            return $this->codeNotRead($request, $response, $user->id, $e);
        } catch (\RuntimeException $e) {
            return $this->jsonError($response, $e->getMessage(), 400);
        }
    }

    /** Switch MFA off (password and code both, or a recovery code). POST /api/auth/mfa/disable { password, code } */
    public function mfaDisable(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || $this->mfaService === null) {
            return $this->jsonError($response, 'Not authenticated', 401);
        }
        if ($blocked = $this->blockIfDemo($request, $response)) {
            return $blocked;
        }
        $data = $request->getParsedBody();
        if (!$this->authService->verifyPassword($user->id, self::field($data, 'password'))) {
            // Not 401: the client takes that to mean the session has gone, and tears it down.
            return $this->jsonError($response, 'Incorrect password', 403, 'password_incorrect');
        }
        // A page from before this took a code sends none. "That code didn't match" had its owner
        // checking an authenticator nothing had asked them for, in a dialog with no box for a code.
        if (!is_array($data) || !array_key_exists('code', $data)) {
            return $this->jsonError($response, 'This page is out of date, so it did not ask for your code. Reload it and try again.', 403, 'mfa_code_required');
        }
        // Counted against the account's budget of code answers, as at sign-in: the password this
        // route also takes is no bound on whoever knows it.
        try {
            $matched = $this->mfaService->verifySessionCode($user->id, self::field($data, 'code'));
        } catch (SecondFactorLockedException | RateLimiterUnavailableException $e) {
            return $this->codeNotRead($request, $response, $user->id, $e);
        }
        if (!$matched) {
            return $this->jsonError($response, 'That code didn\'t match — check your authenticator app and try again', 403, 'mfa_code_required');
        }
        $this->mfaService->disable($user->id);
        // disable() bumps token_version, revoking every OTHER session, pending
        // MFA token and remembered browser (audit MFA-001) — re-issue this
        // session's cookie so the user who made the change stays signed in.
        $fresh = $this->authService->getUserById($user->id);
        if ($fresh !== null) {
            $response = $this->setAuthCookie($response, $this->authService->issueToken($fresh));
        }
        $this->audit($request, 'auth.mfa.disabled', 'user', $user->id);
        return $this->jsonResponse($response, ['enabled' => false]);
    }

    /** Fresh recovery codes (current TOTP code required; old set invalidated). POST /api/auth/mfa/recovery-codes { code } */
    public function mfaRegenerateRecoveryCodes(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || $this->mfaService === null) {
            return $this->jsonError($response, 'Not authenticated', 401);
        }
        if ($blocked = $this->blockIfDemo($request, $response)) {
            return $blocked;
        }
        $data = $request->getParsedBody();
        // The code is all this route asks of a session, so its answers are counted against the
        // account's budget as at sign-in: a session someone else holds gets no more guesses.
        try {
            $matched = $this->mfaService->verifySessionCode($user->id, self::field($data, 'code'));
        } catch (SecondFactorLockedException | RateLimiterUnavailableException $e) {
            return $this->codeNotRead($request, $response, $user->id, $e);
        }
        if (!$matched) {
            return $this->jsonError($response, 'That code didn\'t match — check your authenticator app and try again', 403, 'mfa_code_required');
        }
        $codes = $this->mfaService->regenerateRecoveryCodes($user->id);
        $this->audit($request, 'auth.mfa.recovery_codes_regenerated', 'user', $user->id);
        return $this->jsonResponse($response, ['recoveryCodes' => $codes]);
    }

    /** Forget a remembered browser (it re-prompts for a code next login). DELETE /api/auth/mfa/trusted-browsers/{id} */
    public function mfaRevokeTrustedBrowser(Request $request, Response $response, string $id): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || $this->mfaService === null) {
            return $this->jsonError($response, 'Not authenticated', 401);
        }
        if ($blocked = $this->blockIfDemo($request, $response)) {
            return $blocked;
        }
        $ok = $this->mfaService->revokeTrust($user->id, $id);
        if ($ok) {
            $this->audit($request, 'auth.mfa.trusted_browser_revoked', 'user', $user->id, ['trustId' => $id]);
        }
        return $this->jsonResponse($response, ['revoked' => $ok], $ok ? 200 : 404);
    }

    /** The long-lived remembered-browser cookie (same attributes as the auth cookie). */
    private function setMfaTrustCookie(Response $response, string $token): Response
    {
        $cookieParts = [
            \FormLogic\Services\MfaService::TRUST_COOKIE . '=' . urlencode($token),
            'Path=' . $this->cookieConfig['path'],
            'HttpOnly',
            'SameSite=' . $this->cookieConfig['sameSite'],
            'Max-Age=' . (\FormLogic\Services\MfaService::TRUST_DAYS * 86400),
        ];
        if ($this->cookieConfig['secure']) {
            $cookieParts[] = 'Secure';
        }
        if (!empty($this->cookieConfig['domain'])) {
            $cookieParts[] = 'Domain=' . $this->cookieConfig['domain'];
        }
        return $response->withAddedHeader('Set-Cookie', implode('; ', $cookieParts));
    }

}
