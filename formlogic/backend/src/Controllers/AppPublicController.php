<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Services\SubmissionIdempotencyService;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Helpers\AnswerText;
use FormLogic\Helpers\AppMemberView;
use FormLogic\Helpers\CustomLogicSanitizer;
use FormLogic\Helpers\RelatedRecords;
use FormLogic\Services\AppService;
use FormLogic\Services\AppDomainService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\AppResponseService;
use FormLogic\Services\ResponseService;
use FormLogic\Services\FormService;
use FormLogic\Services\Flows\FlowLogicLanguages;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Constants\AppPermissions;
use FormLogic\Helpers\IpResolver;
use FormLogic\Support\SqlErrorText;
use FormLogic\Services\RateLimiter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use PDO;

class AppPublicController
{
    use JsonResponseTrait;

    private AppService $appService;
    private AppUserService $appUserService;
    private AppResponseService $appResponseService;
    private FormService $formService;
    private ResponseService $responseService;
    private PDO $mysql;
    private SQLiteConnection $sqlite;
    private AppDomainService $appDomains;

    private ?RateLimiter $rateLimiter = null;

    /** How long one sync batch may run, and how many items an account may send a minute. */
    private const SYNC_BATCH_SECONDS = 15.0;
    private const SYNC_ITEMS_PER_MINUTE = 60;

    public function __construct(
        AppService $appService,
        AppUserService $appUserService,
        AppResponseService $appResponseService,
        FormService $formService,
        ResponseService $responseService,
        MySQLConnection $mysql,
        SQLiteConnection $sqlite,
        AppDomainService $appDomains,
        ?RateLimiter $rateLimiter = null,
        private ?\FormLogic\Services\AccessGateService $gate = null,
        private ?\FormLogic\Services\AppLookService $look = null
    ) {
        $this->appService = $appService;
        $this->appUserService = $appUserService;
        $this->appResponseService = $appResponseService;
        $this->formService = $formService;
        $this->responseService = $responseService;
        $this->mysql = $mysql->getConnection();
        $this->sqlite = $sqlite;
        $this->appDomains = $appDomains;
        $this->rateLimiter = $rateLimiter;
    }

    /**
     * Validate app slug format to avoid unnecessary DB queries.
     */
    private function validateSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $slug);
    }

    /** See AppMemberView::canSeeForm. */
    private function memberCanSeeForm(array $permissions, string $formId): bool
    {
        return AppMemberView::canSeeForm($permissions, $formId);
    }

    public function getApp(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        // Check user is a member
        $appUser = $this->appUserService->getAppUser($app['id'], $userId);
        if (!$appUser || $appUser['status'] !== 'active') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not a member of this app'], 403);
        }

        // formlogic-python/1: the app-logic script languages this client runs. A tab still on a
        // bundle from before Python sends none and would run a Python script as JavaScript, so
        // it receives JavaScript scripts only; the current client sends javascript,python. Only
        // this runtime config is filtered — the owner's editing reads (GET /api/apps/{id},
        // /api/forms/{id}) always carry every script.
        try {
            $logicLanguages = FlowLogicLanguages::fromCaller($request->getQueryParams()['languages'] ?? null);
        } catch (\InvalidArgumentException) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'languages must be a comma-separated list of language ids, e.g. javascript,python'], 400);
        }

        $forms = $this->appService->getAppForms($app['id']);
        $permissions = $this->appUserService->getUserPermissions($app['id'], $userId);

        // Build runtime forms with form field data. A member only receives the schema (fields/
        // settings/custom screen) of forms they have SOME permission on — not every visible form —
        // so a limited role can't inspect the operational structure of forms it can't use.
        $runtimeForms = [];
        foreach ($forms as $form) {
            if (!$form['isVisible']) {
                continue;
            }
            if (!$this->memberCanSeeForm($permissions, $form['formId'])) {
                continue;
            }
            $formData = $this->formService->getForm($form['formId']);
            if ($formData) {
                // Don't leak the owner's private notification settings (e.g.
                // notificationEmail) to app members.
                if (isset($formData['settings']) && is_array($formData['settings'])) {
                    unset($formData['settings']['notifications']);
                }
                $afSettings = is_array($form['settings'] ?? null) ? $form['settings'] : [];
                $runtimeForms[] = [
                    'formId' => $form['formId'],
                    'displayName' => $form['displayName'],
                    // Stable machine alias from pack import (audit FL-007) —
                    // app-logic formKey resolution prefers it over labels.
                    'packFormId' => $afSettings['packFormId'] ?? null,
                    // Data-only form: stays in the runtime config so custom-screen
                    // SDK reads/writes keep resolving it, but the client renders no
                    // menu entry and blocks direct navigation. Distinct from
                    // is_visible=false, which drops the form from the config
                    // entirely (and from the SDK with it).
                    'hidden' => ($afSettings['hidden'] ?? false) === true,
                    // Unlisted: no menu entry, but the form stays openable by URL
                    // and from screens (the softer sibling of `hidden`).
                    'menuHidden' => ($afSettings['menuHidden'] ?? false) === true,
                    'sortOrder' => $form['sortOrder'],
                    'fields' => $formData['fields'],
                    'settings' => $formData['settings'],
                    'theme' => $formData['theme'],
                    'icon' => $formData['icon'] ?? null,
                    'description' => $formData['description'] ?? null,
                    'customScreen' => $formData['customScreen'] ?? null,
                    // Form-scoped app-logic (runs only for this form) — owner-authored, sandboxed;
                    // only the scripts in a language this client runs.
                    'customLogic' => (!empty($formData['customLogic'])) ? CustomLogicSanitizer::forLanguages($formData['customLogic'], $logicLanguages) : null,
                ];
            }
        }

        // Explicit management capability so the client doesn't have to infer ownership from the
        // presence of the (stripped-for-members) ownerId. Owner-only today, matching the server-side
        // update/save checks (AppController gates writes on owner_id).
        $safeApp = $app;
        if (!empty($safeApp['customLogic'])) {
            $safeApp['customLogic'] = CustomLogicSanitizer::forLanguages($safeApp['customLogic'], $logicLanguages);
        }
        $isOwner = ($userId === ($app['ownerId'] ?? null));
        $safeApp['canManage'] = $isOwner;
        // Strip internal fields + narrow the app payload for non-owner members: the nav, dashboard
        // widgets, saved report specs, and landing page must not reveal the structure (form ids, field
        // names, queries) of forms the member can't see. Owners get the full app.
        if (!$isOwner) {
            unset($safeApp['ownerId']);
            // Navigable = forms a member can actually OPEN (hidden data-only forms
            // stay out of nav targets and the landing page, though their data is
            // still SDK-reachable via the full runtimeForms list).
            $navigable = array_column(
                array_values(array_filter($runtimeForms, fn($f) => !$f['hidden'])),
                'formId'
            );
            $safeApp = $this->filterAppForMember($safeApp, $navigable);
        }

        return $this->jsonResponse($response, [
            'app' => $safeApp,
            'forms' => $runtimeForms,
            'user' => $appUser,
            'permissions' => $permissions,
        ]);
    }

    /** See AppMemberView::narrow. */
    private function filterAppForMember(array $safeApp, array $accessible): array
    {
        return AppMemberView::narrow($safeApp, $accessible);
    }

    /**
     * Report the caller's membership status + whether they can self-register.
     * Does NOT require existing membership (so non-members can discover joinability).
     * GET /api/app/{slug}/membership
     */
    public function membership(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $appUser = $this->appUserService->getAppUser($app['id'], $userId);
        $status = $appUser ? (string) $appUser['status'] : 'none';
        $settings = $app['settings'] ?? [];
        return $this->jsonResponse($response, [
            'appName' => $app['name'],
            'status' => $status,
            'isMember' => $appUser && $status === 'active',
            'canSelfRegister' => !$appUser && !empty($settings['allowSelfRegistration']),
            // The passes the app requires, if any: what each asks, whether this member meets it, and where to.
            'requirements' => $this->gate?->statusFor($app, $userId),
        ]);
    }

    /**
     * Self-register the caller into the app (when allowed).
     * POST /api/app/{slug}/join
     */
    public function join(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $settings = $app['settings'] ?? [];
        if (empty($settings['allowSelfRegistration'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'This app does not allow self-registration'], 403);
        }

        try {
            $result = $this->appUserService->selfRegister(
                $app['id'],
                $userId,
                $settings['defaultRoleId'] ?? null,
                !empty($settings['requireApproval'])
            );
            return $this->jsonResponse($response, ['success' => true, 'status' => $result['status']]);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, ['error' => true, 'message' => $e->getMessage()], 400);
        }
    }

    public function getMyPermissions(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        // Verify user is an active member of the app
        $appUser = $this->appUserService->getAppUser($app['id'], $userId);
        if (!$appUser || $appUser['status'] !== 'active') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not a member of this app'], 403);
        }

        $permissions = $this->appUserService->getUserPermissions($app['id'], $userId);
        return $this->jsonResponse($response, ['permissions' => $permissions]);
    }

    /**
     * GET /api/app/{slug}/activity?limit=N — the most recent submissions across every form the
     * CALLER can view, newest-first (an app-wide activity feed). Server-side permission
     * filtering: a form contributes rows only if it passes the SAME runtime-config gate as
     * getApp (visible + memberCanSeeForm) AND the caller holds a view permission on it —
     * view_all → everyone's rows, view_own → only the caller's (a submit-only member must
     * never see other members' records). Per-form reads are capped at the requested limit
     * (newest-first in SQL), so a big app never scans whole response stores.
     */
    public function activity(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }
        $appUser = $this->appUserService->getAppUser($app['id'], $userId);
        if (!$appUser || $appUser['status'] !== 'active') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not a member of this app'], 403);
        }

        $limit = max(1, min((int) ($request->getQueryParams()['limit'] ?? 8), 25));

        // Accessible forms: the runtime-config gate + a view permission (scope per form).
        $permissions = $this->appUserService->getUserPermissions($app['id'], $userId);
        $accessible = []; // formId => ['displayName' => string, 'scope' => 'all'|'own']
        foreach ($this->appService->getAppForms($app['id']) as $form) {
            $formId = $form['formId'];
            if (!$form['isVisible'] || !$this->memberCanSeeForm($permissions, $formId)) {
                continue;
            }
            $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
            $canViewOwn = $canViewAll
                || $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $formId);
            if (!$canViewOwn) {
                continue; // submit-only: no record visibility
            }
            $accessible[$formId] = [
                'displayName' => (string) $form['displayName'],
                'scope' => $canViewAll ? 'all' : 'own',
            ];
        }

        // ONE batched MySQL read for the field definitions used to label records.
        $formsById = $this->formService->getFormsByIds(array_keys($accessible));

        $activity = [];
        foreach ($accessible as $formId => $meta) {
            // Newest ~limit rows per form (SQL-ordered submitted_at DESC), merged + re-sliced below.
            $rows = $this->appResponseService->getResponses($formId, $meta['scope'], $userId, ['limit' => $limit]);
            $fields = is_array($formsById[$formId]['fields'] ?? null) ? $formsById[$formId]['fields'] : [];
            foreach ($rows as $row) {
                $recordId = (string) ($row['id'] ?? '');
                $answers = is_array($row['answers'] ?? null) ? $row['answers'] : [];
                $activity[] = [
                    'formId' => $formId,
                    'formName' => $meta['displayName'],
                    'recordId' => $recordId,
                    'title' => $this->recordLabel($fields, $answers, $recordId),
                    'submittedAt' => (string) ($row['submittedAt'] ?? ''),
                ];
            }
        }

        // Global newest-first across all accessible forms ('Y-m-d H:i:s' sorts lexicographically).
        usort($activity, static fn (array $a, array $b): int => strcmp($b['submittedAt'], $a['submittedAt']));

        return $this->jsonResponse($response, ['activity' => array_slice($activity, 0, $limit)]);
    }

    /**
     * Best-effort human label for a record — the same default the linked-record lookup uses:
     * the first two non-empty text-ish answers joined with " - ", else "Record <id-prefix>".
     */
    private function recordLabel(array $fields, array $answers, string $responseId): string
    {
        $parts = [];
        foreach ($fields as $field) {
            if (count($parts) >= 2) {
                break;
            }
            if (!is_array($field) || !in_array($field['type'] ?? '', ['short_text', 'long_text', 'email', 'phone', 'number', 'url'], true)) {
                continue;
            }
            $val = $answers[$field['id'] ?? ''] ?? null;
            if ($val !== null && $val !== '') {
                $parts[] = is_array($val) ? implode(', ', $val) : (string) $val;
            }
        }
        return implode(' - ', $parts) ?: ('Record ' . substr($responseId, 0, 8));
    }

    public function getForm(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        // Check user is a member
        $appUser = $this->appUserService->getAppUser($app['id'], $userId);
        if (!$appUser || $appUser['status'] !== 'active') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not a member of this app'], 403);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        // Schema access requires SOME permission on this form — mere app membership isn't enough, so a
        // member can't fetch the fields/settings/screen of a form they can't use (mirrors getApp's
        // per-form filter). 404 (not 403) so it's indistinguishable from a form not in the app.
        $permissions = $this->appUserService->getUserPermissions($app['id'], $userId);
        if (!$this->memberCanSeeForm($permissions, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $form = $this->formService->getForm($formId);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        // formlogic-python/1: the form's app-logic scripts this client runs, as in getApp (this
        // is where the app runtime reads the form-level scripts it runs).
        try {
            $logicLanguages = FlowLogicLanguages::fromCaller($request->getQueryParams()['languages'] ?? null);
        } catch (\InvalidArgumentException) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'languages must be a comma-separated list of language ids, e.g. javascript,python'], 400);
        }

        // Record a view for analytics (best-effort; never blocks form serving).
        $this->responseService->recordView($formId);

        // Strip sensitive fields from runtime response (incl. the owner's private
        // notification settings, e.g. notificationEmail).
        unset($form['logicScript'], $form['logicPrompt'], $form['userId']);
        if (isset($form['settings']) && is_array($form['settings'])) {
            unset($form['settings']['notifications']);
        }
        if (!empty($form['customLogic'])) {
            $form['customLogic'] = CustomLogicSanitizer::forLanguages($form['customLogic'], $logicLanguages);
        }

        return $this->jsonResponse($response, ['form' => $form]);
    }

    public function createResponse(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::SUBMIT_RESPONSES, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $data = $request->getParsedBody() ?? [];
        if ($request->getAttribute('demoSandboxVerified') === true) {
            if (!$this->isFormBoundToDemoSandbox($formId, $request)) {
                return $this->jsonResponse($response, [
                    'error' => true,
                    'code' => 'demo_readonly',
                    'message' => 'This is a shared live demo — your changes stay in your browser and aren\'t saved to the server.',
                ], 403);
            }
            // Visitor sandbox writes live solely in their ephemeral SQLite copy; never write MySQL ledger rows.
            unset($data['idempotencyKey']);
        }
        $data['ipAddress'] = IpResolver::fromEnvironment()->getClientIp($request);
        $data['userAgent'] = $request->getHeaderLine('User-Agent');
        $data['language'] = substr($request->getHeaderLine('Accept-Language'), 0, 120) ?: null;

        $result = $this->processSubmission($app, $formId, $data, $userId);
        $answer = $this->jsonResponse($response, $result['payload'], $result['status']);
        return $result['status'] === 503 ? $answer->withHeader('Retry-After', '2') : $answer;
    }

    /**
     * The full server-authoritative submission pipeline, shared by the single-submit endpoint and the
     * offline sync-batch endpoint. Returns ['status'=>int, 'payload'=>array] instead of a Response so
     * the batch caller can collect per-item results. Idempotent: when the caller supplies
     * data['idempotencyKey'], a replay returns the original response instead of creating a duplicate.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $data
     * @return array{status:int, payload:array<string,mixed>}
     */
    private function processSubmission(array $app, string $formId, array $data, string $userId): array
    {
        $key = (isset($data['idempotencyKey']) && is_string($data['idempotencyKey']) && $data['idempotencyKey'] !== '')
            ? $data['idempotencyKey'] : null;

        // No key: run the pipeline directly (no idempotency guarantees).
        if ($key === null) {
            return $this->runSubmissionPipeline($app, $formId, $data, $userId);
        }

        // Reserve the key BEFORE any work, using the table's UNIQUE(app_id, form_id, idempotency_key)
        // constraint as the atomic gate. This closes the check-then-act race (two concurrent replays
        // both passing a prior SELECT and each creating a duplicate response) and makes the ledger
        // payload-hash aware. The hash is over the RAW client answers so an exact replay matches and a
        // reused key with a different body is detected as a conflict.
        $payloadHash = hash('sha256', (string) json_encode($data['answers'] ?? []));
        $scope = ['app_id' => (string) $app['id'], 'form_id' => $formId];
        $reserved = $this->idem()->reserve('app_submission_idempotency', $scope, $userId, $key, $payloadHash);
        if ($reserved['state'] === 'existing') {
            // A row already exists for this (app, form, key).
            if (($reserved['payload_hash'] ?? '') !== $payloadHash) {
                return ['status' => 409, 'payload' => ['error' => true, 'conflict' => true,
                    'message' => 'This idempotency key was already used with a different submission.']];
            }
            if (is_string($reserved['response_id'] ?? null) && $reserved['response_id'] !== '') {
                // Completed replay — return the original response, create nothing new.
                return ['status' => 200, 'payload' => ['response' => ['id' => $reserved['response_id']], 'idempotent' => true]];
            }
            if (($reserved['status'] ?? '') === SubmissionIdempotencyService::SCRIPT_RAN) {
                return ['status' => 409, 'payload' => ['error' => true, 'scriptRan' => true, 'message' => SubmissionIdempotencyService::SCRIPT_RAN_MESSAGE]];
            }
            // Same payload, reservation still 'pending'. A YOUNG row means a concurrent submit is
            // genuinely in flight — ask the caller to retry. A STALE row is an ABANDONED reservation
            // (the owning request died between reserve and complete/release — crash, OOM, timeout);
            // without a takeover the client would loop on 409 processing forever (the offline queues
            // deliberately keep 'processing' items attempt-neutral). Retake it atomically: the DELETE
            // is guarded on status='pending' + age entirely DB-side, so two racers can't both win —
            // only the one whose DELETE removed the row (or who subsequently wins the re-reserve)
            // proceeds as owner.
            $newLease = $this->idem()->takeOver('app_submission_idempotency', $scope, $userId, $key, $payloadHash);
            if ($newLease === null) {
                return ['status' => 409, 'payload' => ['error' => true, 'processing' => true,
                    'message' => 'This submission is already being processed. Please retry in a moment.']];
            }
            $reserved = ['state' => 'owner', 'lease' => $newLease];
        }
        if ($reserved['state'] === 'unavailable') {
            // Audit FL-004/C-11: the ledger is the ONLY duplicate gate for replayed
            // submissions (service-worker background sync + manual retries carry the
            // same key). Failing open during a ledger outage could persist the same
            // submission twice — fail CLOSED and retryable instead; the offline
            // queues treat a 5xx as retry-later.
            return ['status' => 503, 'payload' => ['error' => true, 'retryable' => true,
                'message' => 'The submission ledger is temporarily unavailable — please retry.']];
        }
        $ownsReservation = ($reserved['state'] === 'owner');
        $lease = $ownsReservation ? $reserved['lease'] : '';

        try {
            $result = $this->runSubmissionPipeline($app, $formId, $data, $userId);
        } catch (\Throwable $e) {
            // Nothing was stored: held, the reservation refused every retry for ten minutes. And
            // the items after this one in a batch are answered for too.
            error_log('Submission to form ' . $formId . ' failed: ' . $e::class . ': ' . $e->getMessage());
            $result = ['status' => 500, 'payload' => ['error' => true, 'message' => 'Failed to save response']];
        }

        if ($ownsReservation) {
            $respId = ($result['status'] === 201) ? ($result['payload']['response']['id'] ?? null) : null;
            if (is_string($respId) && $respId !== '') {
                $this->idem()->complete('app_submission_idempotency', $scope, $key, $lease, $respId);
            } elseif (($result['payload']['scriptRan'] ?? false) === true) {
                $this->idem()->holdAfterScript('app_submission_idempotency', $scope, $key, $lease);
            } else {
                // Validation / quota / rejection / error: release the reservation so a legitimate retry
                // of a genuinely-failed submit isn't poisoned by a stale 'pending' row.
                $this->idem()->release('app_submission_idempotency', $scope, $key, $lease);
            }
        }
        return $result;
    }

    /**
     * The server-authoritative submission pipeline (validation, quota, persistence, onSubmit script),
     * independent of idempotency. Returns ['status'=>int, 'payload'=>array] so both the wrapper above
     * and the sync-batch caller can collect per-item results.
     *
     * @param array<string,mixed> $app
     * @param array<string,mixed> $data
     * @return array{status:int, payload:array<string,mixed>}
     */
    private function runSubmissionPipeline(array $app, string $formId, array $data, string $userId): array
    {
        // A flow run's write names the run (flowRunId): only a running run of this member's own,
        // and the runs the record starts become its children, so a flow writing into the form
        // it is bound to stops at the lineage depth ceiling.
        try {
            $sourceRunId = $this->responseService->runForRecordWrite($data['flowRunId'] ?? null, $userId);
        } catch (\InvalidArgumentException $e) {
            return ['status' => 400, 'payload' => ['error' => true, 'message' => $e->getMessage(), 'code' => 'unknown_flow_run']];
        }
        // A new record's status is the server's, or its script's, to set. Kept in an app's table,
        // the record took the one a member sent, and a submitter could approve their own.
        unset($data['flowRunId'], $data['status']);

        // Get form's logic script if any
        $form = $this->formService->getForm($formId);
        $script = $form ? ($form['logicScript'] ?? null) : null;
        $settings = $form['settings'] ?? [];

        if ($form) {
            // In an app the APP is the unit of publication: the form is reachable
            // only through the published app (checked above) and gated by the user's
            // SUBMIT permission. So — unlike the standalone/public + external-API
            // paths — we do NOT require the form's own status to be 'published';
            // app forms are commonly drafts that are never shared standalone, and
            // requiring per-form publishing silently rejected every submission with
            // "This form is not accepting responses." Only an explicitly archived
            // (retired) form is refused; use the form's isClosed setting (below) to
            // stop collecting without archiving.
            if (($form['status'] ?? '') === 'archived') {
                return ['status' => 403, 'payload' => ['error' => true, 'message' => 'This form is no longer accepting responses.']];
            }

            // Drop answers for non-input/unknown fields (e.g. forged calculated
            // values or arbitrary field IDs) before validating and persisting.
            $data['answers'] = $this->sanitizeAnswers($form['fields'] ?? [], is_array($data['answers'] ?? null) ? $data['answers'] : []);
            // An answer past ResponseService::MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES is refused
            // by name before anything is evaluated: the sandbox refuses a whole batch for one
            // such value, which read as "no rule could be evaluated" and let the submission
            // past its conditional rules.
            if ($refusal = $this->answerShapeRefusal($form['fields'] ?? [], $data['answers'])) {
                return ['status' => 422, 'payload' => $refusal];
            }
            // Re-derive file URLs server-side (don't trust client-supplied url) — parity
            // with the standalone path; prevents stored reviewer-facing phishing links.
            $data['answers'] = $this->responseService->normalizeAnswers($form['fields'] ?? [], $data['answers'], (string) ($form['id'] ?? ''));
            // Recompute calculated fields server-side (sanitize just stripped any
            // client-sent values) so app-runtime submissions persist them too —
            // parity with the standalone and External API submission paths.
            $data['answers'] = $this->responseService->applyCalculatedFields($form['fields'] ?? [], $data['answers']);
            // Attachment ownership (FILE-PRIV-001): a member may only attach files THEY
            // uploaded (uploader binding / claim token); the form owner may attach any.
            $__fe = $this->responseService->validateFileAnswers($form['fields'] ?? [], $data['answers'], (string) ($form['id'] ?? ''), [
                'submitterUserId' => $userId,
                'isOwner' => ($form['userId'] ?? null) === $userId,
            ]);
            if (!empty($__fe)) {
                return ['status' => 400, 'payload' => ['error' => true, 'message' => 'Validation failed', 'errors' => $__fe]];
            }
            if ($this->responseService->answersTooLarge($data['answers'])) {
                return ['status' => 413, 'payload' => ['error' => true, 'message' => 'Submission is too large.']];
            }

            // Validate answers against form fields
            $validationErrors = $this->validateAnswers($form['fields'] ?? [], $data['answers'] ?? []);
            if (!empty($validationErrors)) {
                return ['status' => 400, 'payload' => ['error' => true, 'message' => 'Validation failed', 'errors' => $validationErrors]];
            }

            // Check if form is closed
            if (!empty($settings['isClosed'])) {
                $closedMessage = $settings['closedMessage'] ?? 'This form is no longer accepting responses.';
                return ['status' => 403, 'payload' => ['error' => true, 'message' => $closedMessage]];
            }

            // Check quota limit
            if (!empty($settings['quotaLimit'])) {
                $responseCount = $this->responseService->getResponseCount($formId);
                if ($responseCount >= (int) $settings['quotaLimit']) {
                    $closedMessage = $settings['closedMessage'] ?? 'This form has reached its maximum number of responses.';
                    return ['status' => 403, 'payload' => ['error' => true, 'message' => $closedMessage]];
                }
            }
        }

        try {
            // Atomic quota enforcement: the count is checked again around the insert, under a
            // per-form lock, so concurrent submissions cannot both pass the earlier check and
            // overshoot quotaLimit.
            $quotaLimit = $form ? ((int) ($settings['quotaLimit'] ?? 0) ?: null) : null;
            $result = $this->appResponseService->createResponse($app['id'], $formId, $data, $userId, $script, $sourceRunId, $quotaLimit);

            if ($result instanceof \FormLogic\Services\ScriptRejection) {
                $payload = [
                    'error' => true, 'message' => $result->message,
                    'rejected' => $result->isRejected(), 'code' => $result->code,
                ] + ($result->scriptActed ? ['scriptRan' => true] : []);
                // Why the script could not run goes to the app's or the form's owner and to no
                // other member: it is the script's internals.
                if ($result->detail !== null && ($userId === ($app['ownerId'] ?? null) || $userId === ($form['userId'] ?? null))) {
                    $payload['detail'] = $result->detail;
                }
                return ['status' => $result->status, 'payload' => $payload];
            }

            return ['status' => 201, 'payload' => ['response' => $result]];
        } catch (\FormLogic\Services\FormQuotaRefused $e) {
            // Audit FL-004/C-11: without the mutex, concurrent submissions can both pass the
            // re-check and overshoot a HARD cap — fail closed.
            if ($e->busy) {
                return ['status' => 503, 'payload' => ['error' => true, 'retryable' => true, 'message' => $e->getMessage()]];
            }
            return ['status' => 403, 'payload' => ['error' => true, 'message' => $settings['closedMessage'] ?? $e->getMessage()]];
        } catch (\FormLogic\Services\NotStoredAfterScript $e) {
            return ['status' => 409, 'payload' => ['error' => true, 'scriptRan' => true, 'message' => $e->getMessage()]];
        } catch (\FormLogic\Services\EncryptionEnablingException $e) {
            // Enable-race gate: mid-enable submissions fail closed with 409.
            return ['status' => 409, 'payload' => ['error' => true, 'message' => $e->getMessage(), 'code' => \FormLogic\Services\EncryptionEnablingException::ERROR_CODE]];
        } catch (\FormLogic\Services\PrivateFormEncryptedException $e) {
            // §9.2 (defense-in-depth — a private form can never be app-attached in P3):
            // never let the plaintext pipeline touch a private form, typed refusal.
            return ['status' => 400, 'payload' => ['error' => true, 'message' => $e->getMessage(), 'code' => \FormLogic\Services\PrivateFormEncryptedException::ERROR_CODE]];
        } catch (\Throwable $e) {
            // \Throwable (not \Exception): an \Error escaping here would skip processSubmission's
            // reservation release and strand a 'pending' idempotency row (forever-409-processing until
            // the stale-takeover window). Returning a result keeps the release path on every failure.
            // The guard can't tell from what goes out below. Nothing was stored and no script acted
            // (that is NotStoredAfterScript), so this can go again.
            if ($e instanceof \PDOException && SqlErrorText::isBusy($e->getMessage())) {
                return ['status' => 503, 'payload' => ['error' => true, 'retryable' => true,
                    'message' => 'The server is busy. Please try again in a moment.']];
            }
            return ['status' => 500, 'payload' => ['error' => true, 'message' => 'Failed to save response']];
        }
    }

    /**
     * Offline sync: submit a batch of queued responses in one request. Each item runs the SAME
     * server-authoritative pipeline as a single submit and is idempotent by its key.
     * POST /api/app/{slug}/sync/batch  { items: [{ idempotencyKey, formId, answers }] }
     */
    private function syncItemAllowed(string $userId): bool
    {
        if ($this->rateLimiter === null) {
            return true;
        }
        $count = $this->rateLimiter->hit('sync_batch_item:' . hash('sha256', $userId), 60);
        return $count !== RateLimiter::UNAVAILABLE && $count <= self::SYNC_ITEMS_PER_MINUTE;
    }

    public function syncBatch(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $body = $request->getParsedBody() ?? [];
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];
        if (count($items) > 100) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Too many items (max 100 per batch)'], 400);
        }

        $ip = IpResolver::fromEnvironment()->getClientIp($request);
        $ua = $request->getHeaderLine('User-Agent');
        $lang = substr($request->getHeaderLine('Accept-Language'), 0, 120) ?: null;
        $results = [];
        $until = microtime(true) + self::SYNC_BATCH_SECONDS;
        foreach ($items as $item) {
            $key = is_array($item) ? ($item['idempotencyKey'] ?? null) : null;
            // Each item can run a form's scripts, so one request could hold a PHP worker for
            // minutes. What doesn't fit is handed back as still to do, and a later flush sends it.
            if (microtime(true) >= $until || !$this->syncItemAllowed((string) $userId)) {
                $results[] = [
                    'idempotencyKey' => $key, 'success' => false, 'responseId' => null,
                    'error' => 'Try again in a moment', 'status' => 429,
                    'conflict' => false, 'processing' => true, 'idempotent' => false,
                ];
                continue;
            }
            $formId = is_array($item) ? (string) ($item['formId'] ?? '') : '';
            if ($formId === '' || !$this->verifyFormBelongsToApp($app['id'], $formId)) {
                $results[] = [
                    'idempotencyKey' => $key, 'success' => false, 'responseId' => null,
                    'error' => 'Unknown form', 'status' => 404,
                    'conflict' => false, 'processing' => false, 'idempotent' => false,
                ];
                continue;
            }
            if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::SUBMIT_RESPONSES, $formId)) {
                $results[] = [
                    'idempotencyKey' => $key, 'success' => false, 'responseId' => null,
                    'error' => 'Permission denied', 'status' => 403,
                    'conflict' => false, 'processing' => false, 'idempotent' => false,
                ];
                continue;
            }
            $data = [
                'answers' => (is_array($item) && is_array($item['answers'] ?? null)) ? $item['answers'] : [],
                'idempotencyKey' => is_string($key) ? $key : null,
                'ipAddress' => $ip,
                'userAgent' => $ua,
                'language' => $lang,
            ];
            $r = $this->processSubmission($app, $formId, $data, $userId);
            $status = (int) $r['status'];
            $payload = is_array($r['payload'] ?? null) ? $r['payload'] : [];
            // 200 = idempotent replay of an already-persisted response; 201 = freshly created. Both mean
            // the server holds this submission, so the client queue can drop the item.
            $ok = $status === 201 || $status === 200;
            // Surface processSubmission's idempotency distinctions verbatim so the native offline queue
            // can act on them precisely (see nativeOfflineQueue.flushNativeQueue): ACK success/idempotent,
            // terminally FAIL a `conflict` (a reused key with a different body — never succeeds on retry),
            // and KEEP a `processing` item (an in-flight duplicate a later flush should retry, not fail).
            $results[] = [
                'idempotencyKey' => $key,
                'success' => $ok,
                'responseId' => $ok ? ($payload['response']['id'] ?? null) : null,
                'error' => $ok ? null : ($payload['message'] ?? 'Failed'),
                'status' => $status,
                'conflict' => ($payload['conflict'] ?? false) === true,
                'processing' => ($payload['processing'] ?? false) === true,
                'idempotent' => ($payload['idempotent'] ?? false) === true,
                'scriptRan' => ($payload['scriptRan'] ?? false) === true,
            ];
        }

        return $this->jsonResponse($response, ['results' => $results]);
    }


    /** Lazily built — the shared submission-idempotency ledger (audit FL-IDEM-001). */
    private ?SubmissionIdempotencyService $idempotencyLedger = null;

    // Deliberately outside the offline submission queue. A timed-out phone
    // command must not be delivered hours after the customer hung up.
    public function phoneAppointment(Request $request, Response $response, array $args, \FormLogic\Services\NativeAppService $native): Response
    {
        $slug = $args['slug'];
        $app = $this->validateSlug($slug) ? $this->appService->getAppBySlug($slug) : null;
        $user = $request->getAttribute('userId');
        if (!$app || !$user || $user !== ($app['ownerId'] ?? null) || $request->getAttribute('demoSandboxVerified') ||
            !$this->appService->isRuntimeVisible($app, $user)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Owner access required.'], 403);
        }
        $service = new \FormLogic\Services\PhoneAppointmentService(
            $this->appService, $this->appUserService, $this->formService, $this->responseService, $native
        );
        $submit = fn(string $form, array $answers, string $key) => $this->processSubmission($app, $form, [
            'answers' => $answers, 'idempotencyKey' => $key,
            'userAgent' => $request->getHeaderLine('User-Agent'), 'ipAddress' => IpResolver::fromEnvironment()->getClientIp($request),
        ], $user);
        try {
            $result = $service->handle($app, $user, (array)$request->getParsedBody(), $submit);
        } catch (\Throwable $e) {
            error_log('Phone appointment could not be verified: ' . $e::class . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            $result = ['status' => 'unknown'];
        }
        return $this->jsonResponse($response, $result)->withHeader('Cache-Control', 'no-store');
    }

    private function idem(): SubmissionIdempotencyService
    {
        return $this->idempotencyLedger ??= new SubmissionIdempotencyService($this->mysql);
    }

    private function uuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public function listResponses(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        // Determine scope based on permissions
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        $canViewOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $formId);

        if (!$canViewAll && !$canViewOwn) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $scope = $canViewAll ? 'all' : 'own';
        $queryParams = $request->getQueryParams();
        // Server-side answer-equality filters (audit AOK-FLOW-001):
        // ?answers.<fieldId>=<value>, ANDed. PHP parses '.' in query keys
        // to '_', so both spellings arrive here.
        $answersEq = [];
        $answersPhoneEq = [];
        $answersGte = [];
        $answersLte = [];
        foreach ($queryParams as $qk => $qv) {
            if (!is_string($qv)) {
                continue;
            }
            // ?answersPhone.<fieldId>=<number> — phone-normalized lookup (flow
            // filter op phone_eq): digits-only last-9 suffix match server-side.
            if (str_starts_with((string) $qk, 'answersPhone.') || str_starts_with((string) $qk, 'answersPhone_')) {
                $answersPhoneEq[substr((string) $qk, 13)] = $qv;
            // ?answersGte.<fieldId> / ?answersLte.<fieldId> — range bounds
            // (flow filter ops gte/lte): filtered server-side BEFORE the limit.
            } elseif (str_starts_with((string) $qk, 'answersGte.') || str_starts_with((string) $qk, 'answersGte_')) {
                $answersGte[substr((string) $qk, 11)] = $qv;
            } elseif (str_starts_with((string) $qk, 'answersLte.') || str_starts_with((string) $qk, 'answersLte_')) {
                $answersLte[substr((string) $qk, 11)] = $qv;
            } elseif (str_starts_with((string) $qk, 'answers.') || str_starts_with((string) $qk, 'answers_')) {
                $answersEq[substr((string) $qk, 8)] = $qv;
            }
        }
        $options = [
            'answersEq' => $answersEq,
            'answersPhoneEq' => $answersPhoneEq,
            'answersGte' => $answersGte,
            'answersLte' => $answersLte,
            'limit' => max(1, min((int)($queryParams['limit'] ?? 100), 200)),
            'offset' => max(0, (int)($queryParams['offset'] ?? 0)),
        ];
        // Server-side column sorting: ?sort=<fieldKey|submittedAt|status>&dir=asc|desc.
        // Sorting composes with LIMIT/OFFSET in the database (never a client-side
        // sort of one page); the key is allowlist-validated in buildResponsesOrderBy.
        if (is_string($queryParams['sort'] ?? null) && $queryParams['sort'] !== '') {
            $options['sort'] = (string) $queryParams['sort'];
            $options['sortDir'] = (string) ($queryParams['dir'] ?? 'desc');
        }
        // Own-scope callers only see their own rows — pushed into SQL for correct pagination + count.
        if ($scope === 'own') {
            $options['submittedByUserId'] = $userId;
        }

        // Server-side search + total (so the records grid paginates + searches across ALL rows, fast).
        // Empty search field list → the searchable query falls back to matching the whole answers JSON.
        $search = trim((string)($queryParams['search'] ?? ''));

        // Make linked-record DISPLAY text + choice-field LABELS searchable too (not just raw stored
        // ids/option values): resolve the term to matching values and OR them into the query.
        $extraMatches = [];
        if ($search !== '') {
            $form = $this->formService->getForm($formId);
            $fields = is_array($form['fields'] ?? null) ? $form['fields'] : [];
            $appFormIds = [];
            foreach ($this->appService->getAppForms($app['id']) as $af) {
                $appFormIds[$af['formId']] = true;
            }
            $foldedSearch = AnswerText::fold($search);
            $choiceTypes = ['dropdown', 'multiple_choice', 'checkbox', 'checkboxes', 'radio'];
            $multiTypes = ['multiple_choice', 'checkbox', 'checkboxes'];
            foreach ($fields as $field) {
                $fid = (string) ($field['id'] ?? '');
                $type = (string) ($field['type'] ?? '');
                if ($fid === '') { continue; }

                if ($type === 'linked_record') {
                    $tf = $field['properties']['targetFormId'] ?? null;
                    // Cross-tenant guard: only search a target form that belongs to this app + the caller can view.
                    if (!$tf || empty($appFormIds[$tf])) { continue; }
                    $tCanAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $tf);
                    $tCanOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $tf);
                    if (!$tCanAll && !$tCanOwn) { continue; }
                    $ids = $this->responseService->findMatchingResponseIds($tf, $search, $tCanAll ? null : $userId);
                    if ($ids) {
                        $extraMatches[] = ['field' => $fid, 'values' => $ids, 'multi' => ($field['properties']['allowMultiple'] ?? false) === true];
                    }
                } elseif (in_array($type, $choiceTypes, true)) {
                    $vals = [];
                    foreach (($field['properties']['options'] ?? []) as $o) {
                        if (!is_array($o)) { continue; }
                        $label = (string) ($o['label'] ?? '');
                        if (isset($o['value']) && $label !== '' && str_contains(AnswerText::fold($label), $foldedSearch)) {
                            $vals[] = (string) $o['value'];
                        }
                    }
                    if ($vals) {
                        $extraMatches[] = ['field' => $fid, 'values' => $vals, 'multi' => in_array($type, $multiTypes, true)];
                    }
                }
            }
        }

        try {
            $result = $this->responseService->getFormResponsesSearchable($formId, $search, [], $options, $extraMatches);
        } catch (\FormLogic\Services\PrivateFormEncryptedException $e) {
            // §9.2: answer filters/sort/search over ciphertext refuse loudly.
            return $this->jsonError($response, $e->getMessage(), 400, \FormLogic\Services\PrivateFormEncryptedException::ERROR_CODE);
        } catch (\FormLogic\Services\ResponseListRefused $e) {
            // A form kept in an app's table, asked for a list that table cannot give.
            return $this->jsonError($response, $e->getMessage(), 400, $e->errorCode);
        }
        $responses = $result['responses'];
        $total = (int) ($result['total'] ?? count($responses));

        // Resolve linked records if requested (only for the current page).
        if (($queryParams['resolve'] ?? '') === 'linked') {
            $form = $this->formService->getForm($formId);
            if ($form) {
                $responses = $this->resolveLinkedRecords($responses, $form, $app['id'], $userId);
            }
        }

        $isAppOwner = ($app['ownerId'] ?? null) === $userId;
        $responses = array_map(fn (array $r) => $this->stripSensitiveMetadata($r, $isAppOwner), $responses);
        return $this->jsonResponse($response, ['responses' => $responses, 'count' => count($responses), 'total' => $total, 'scope' => $scope]);
    }

    /**
     * Export an app form's responses as CSV — gated on the EXPORT_RESPONSES permission
     * (this is what makes that role permission actually enforce something in the runtime).
     */
    public function exportResponses(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }
        if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::EXPORT_RESPONSES, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }
        // An export is a read: the caller gets the rows the record list gives them (listResponses),
        // every row with view-all, their own with view-own, none without either.
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        if (!$canViewAll && !$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }
        $form = $this->formService->getForm($formId);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $safeTitle = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($form['title'] ?? 'form')) ?: 'form';
        $filename = trim($safeTitle, '-') . '-responses.csv';
        $stream = fopen('php://temp', 'r+');
        try {
            $this->responseService->exportResponsesStreaming($formId, $form['fields'] ?? [], $stream, $canViewAll ? null : $userId, $this->readableLinkTargets($app, $form, (string) $userId));
        } catch (\FormLogic\Services\PrivateFormEncryptedException $e) {
            // §9.2: server-side CSV assembly is impossible over ciphertext.
            fclose($stream);
            return $this->jsonError($response, $e->getMessage(), 400, \FormLogic\Services\PrivateFormEncryptedException::ERROR_CODE);
        }
        rewind($stream);

        return $response
            ->withBody(new \Slim\Psr7\Stream($stream))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /**
     * The linked-record targets whose labels a member's export may read, as the record list
     * resolves them (resolveLinkedRecords): forms of this app they may view, every record with
     * view-all, their own with view-own (mapped to their user id). Null for the app owner, whose
     * export resolves their own forms as before.
     *
     * @return array<string, ?string>|null
     */
    private function readableLinkTargets(array $app, array $form, string $userId): ?array
    {
        if (($app['ownerId'] ?? null) === $userId) {
            return null;
        }
        $appFormIds = array_column($this->appService->getAppForms($app['id']), 'formId');
        $readable = [];
        foreach ($form['fields'] ?? [] as $field) {
            $target = (string) ($field['properties']['targetFormId'] ?? '');
            if (($field['type'] ?? '') !== 'linked_record' || $target === '' || array_key_exists($target, $readable) || !in_array($target, $appFormIds, true)) {
                continue;
            }
            if ($this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $target)) {
                $readable[$target] = null;
            } elseif ($this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $target)) {
                $readable[$target] = $userId;
            }
        }
        return $readable;
    }

    /**
     * Aggregate analytics for an app form — gated on the VIEW_ANALYTICS permission (so that
     * role permission enforces something). Returns aggregates only, never individual answers.
     */
    public function analytics(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }
        if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ANALYTICS, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }
        $queryParams = $request->getQueryParams();
        try {
            $analytics = $this->responseService->getFormAnalytics($formId, [
                'from' => $queryParams['from'] ?? null,
                'to' => $queryParams['to'] ?? null,
            ]);
        } catch (\FormLogic\Services\ResponseListRefused $e) {
            return $this->jsonError($response, $e->getMessage(), 400, $e->errorCode);
        }
        return $this->jsonResponse($response, ['analytics' => $analytics]);
    }

    public function getResponseById(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $responseId = $args['id'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $resp = $this->appResponseService->getResponse($formId, $responseId);
        if (!$resp) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }

        // Check permission: own response or view_all
        $isOwn = ($resp['metadata']['submittedByUserId'] ?? null) === $userId;
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        $canViewOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $formId);

        if (!$canViewAll && !($isOwn && $canViewOwn)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        // Resolve linked records if requested
        $queryParams = $request->getQueryParams();
        if (($queryParams['resolve'] ?? '') === 'linked') {
            $form = $this->formService->getForm($formId);
            if ($form) {
                $resolved = $this->resolveLinkedRecords([$resp], $form, $app['id'], $userId);
                $resp = $resolved[0];
            }
        }

        $resp = $this->stripSensitiveMetadata($resp, ($app['ownerId'] ?? null) === $userId);
        return $this->jsonResponse($response, ['response' => $resp]);
    }

    public function updateResponseById(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $responseId = $args['id'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::EDIT_RESPONSES, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        // Ownership check: users can only edit their own responses unless they have VIEW_ALL_RESPONSES
        if ($request->getAttribute('demoSandboxVerified') === true && !$this->isFormBoundToDemoSandbox($formId, $request)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'code' => 'demo_readonly',
                'message' => 'This is a shared live demo — your changes stay in your browser and aren\'t saved to the server.',
            ], 403);
        }

        $existingResp = $this->appResponseService->getResponse($formId, $responseId);
        if (!$existingResp) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }
        $isOwn = ($existingResp['metadata']['submittedByUserId'] ?? null) === $userId;
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        if (!$isOwn && !$canViewAll) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        // Normalize: an empty/non-JSON body parses to null, which would raise an
        // uncaught \TypeError (HTTP 500) when passed to the array-typed service.
        $data = $request->getParsedBody() ?? [];

        // Review-workflow status (approve/reject/review/archive) is a REVIEWER
        // action — gate it on VIEW_ALL_RESPONSES so a submitter with edit rights
        // on their own records can't self-approve. Editors without VIEW_ALL keep
        // their answer-edit ability; the status field is just dropped for them.
        if (isset($data['status'])) {
            if (!$canViewAll || !in_array($data['status'], ['submitted', 'reviewed', 'approved', 'rejected', 'archived'], true)) {
                unset($data['status']);
            }
        }

        // Validate answers against form fields if answers are being updated
        $form = null;
        if (isset($data['answers'])) {
            if (!is_array($data['answers'])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'Answers must be an object'], 422);
            }
            $form = $this->formService->getForm($formId);
        }

        // Runs again over the record as it then is if another edit lands first (mergeEdit), so
        // that $data here stays what the caller sent.
        $edit = function (array $stored, ?string $version) use ($data, $form, $formId, $responseId, $userId, $response): array|Response|null {
            if ($form) {
                // PATCH semantics: callers (record editors, app-logic effects, flow output
                // actions) may send only the fields they change. Merge over the STORED
                // answers before validating, so a partial update like {status, ended_at}
                // isn't rejected for omitting an unrelated required field. Required fields
                // can still only be cleared by an explicit empty value, never by omission.
                // The answers being changed are held to the shape a submission is (see
                // runSubmissionPipeline). Only those: a record stored before the limits
                // must stay editable, and the evaluation below withholds what it holds.
                if ($refusal = $this->answerShapeRefusal($form['fields'] ?? [], $data['answers'])) {
                    return $this->jsonResponse($response, $refusal, 422);
                }
                $existingAnswers = is_array($stored['answers'] ?? null) ? $stored['answers'] : [];
                $given = $data['answers'];
                $data['answers'] = array_merge($existingAnswers, $given);
                // Drop non-input/unknown field answers before validating/persisting
                $data['answers'] = $this->sanitizeAnswers($form['fields'] ?? [], $data['answers']);
                $data['answers'] = $this->responseService->normalizeAnswers($form['fields'] ?? [], $data['answers'], $formId);
                $data['answers'] = $this->responseService->applyCalculatedFields($form['fields'] ?? [], $data['answers'], $existingAnswers);
                // Attachment ownership (FILE-PRIV-001): files already on THIS response stay
                // valid (PATCH merge above); NEW files must be the editor's own uploads.
                $__fe = $this->responseService->validateFileAnswers($form['fields'] ?? [], $data['answers'], (string) ($form['id'] ?? ''), [
                    'submitterUserId' => $userId,
                    'isOwner' => ($form['userId'] ?? null) === $userId,
                    'existingResponseId' => $responseId,
                ]);
                if (!empty($__fe)) {
                    return $this->jsonResponse($response, ['error' => true, 'message' => 'Validation failed', 'errors' => $__fe], 400);
                }
                if ($this->responseService->answersTooLarge($data['answers'])) {
                    return $this->jsonResponse($response, ['error' => true, 'message' => 'Submission is too large.'], 413);
                }
                $validationErrors = ResponseService::errorsOfEdit(
                    $this->validateAnswers($form['fields'] ?? [], $data['answers']),
                    $given,
                    fn (): array => $this->validateAnswers($form['fields'] ?? [], $existingAnswers)
                );
                if (!empty($validationErrors)) {
                    return $this->jsonResponse($response, [
                        'error' => true,
                        'message' => 'Validation failed',
                        'errors' => $validationErrors,
                    ], 400);
                }
            }
            return $this->appResponseService->updateResponse($formId, $responseId, $data, $version);
        };

        try {
            $updated = $form
                ? $this->responseService->mergeEdit($formId, $responseId, $edit)
                : $edit($existingResp, null);
        } catch (\FormLogic\Services\ResponseVersionConflict) {
            // Others got in first on every attempt. Nothing is wrong with this edit.
            return $this->jsonResponse($response->withHeader('Retry-After', '2'), ['error' => true, 'retryable' => true,
                'message' => 'This record is being changed by others. Please try again.'], 503);
        } catch (\FormLogic\Services\PrivateFormEncryptedException $e) {
            // §9.2: PATCH-merge over ciphertext is impossible — typed refusal.
            return $this->jsonError($response, $e->getMessage(), 400, \FormLogic\Services\PrivateFormEncryptedException::ERROR_CODE);
        }

        if ($updated instanceof Response) {
            return $updated;
        }
        if (!$updated) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }

        $updated = $this->stripSensitiveMetadata($updated, ($app['ownerId'] ?? null) === $userId);
        return $this->jsonResponse($response, ['response' => $updated]);
    }

    /**
     * DELETE /api/app/{slug}/forms/{formId}/responses — clear EVERY record of
     * one form (the Device Setup 'start fresh' testing reset). Requires BOTH
     * delete_responses AND view_all_responses on the form: this removes other
     * members' rows, so own-rows-only deleters don't qualify. One backend
     * operation replaces the hundreds of per-row requests the UI used to send.
     */
    public function clearFormResponses(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }
        if (
            !$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::DELETE_RESPONSES, $formId)
            || !$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId)
        ) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }
        if ($request->getAttribute('demoSandboxVerified') === true) {
            return $this->jsonResponse($response, [
                'error' => true,
                'code' => 'demo_readonly',
                'message' => 'Bulk clearing responses is disabled in the live demo.',
            ], 403);
        }
        $deleted = $this->appResponseService->deleteAllResponses($formId);
        return $this->jsonResponse($response, ['success' => true, 'deleted' => $deleted]);
    }

    /** True only when `$formId` binds directly to the request's verified ephemeral demo sandbox app. */
    private function isFormBoundToDemoSandbox(string $formId, Request $request): bool
    {
        $sandboxAppId = $request->getAttribute('demoSandboxAppId');
        if (!is_string($sandboxAppId) || $sandboxAppId === '') {
            return false;
        }
        $form = $this->formService->getForm($formId);
        if (!is_array($form)) {
            return false;
        }
        $settings = is_array($form['settings'] ?? null) ? $form['settings'] : [];
        $binding = is_array($settings['nativeTableBinding'] ?? null) ? $settings['nativeTableBinding'] : null;
        return is_array($binding) && is_string($binding['appId'] ?? null) && trim($binding['appId']) === $sandboxAppId;
    }

    public function deleteResponseById(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $responseId = $args['id'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::DELETE_RESPONSES, $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        // Ownership check: users can only delete their own responses unless they have VIEW_ALL_RESPONSES
        if ($request->getAttribute('demoSandboxVerified') === true && !$this->isFormBoundToDemoSandbox($formId, $request)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'code' => 'demo_readonly',
                'message' => 'This is a shared live demo — your changes stay in your browser and aren\'t saved to the server.',
            ], 403);
        }

        $existingResp = $this->appResponseService->getResponse($formId, $responseId);
        if (!$existingResp) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }
        $isOwn = ($existingResp['metadata']['submittedByUserId'] ?? null) === $userId;
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        if (!$isOwn && !$canViewAll) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $deleted = $this->appResponseService->deleteResponse($formId, $responseId);
        if (!$deleted) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }

        return $this->jsonResponse($response, ['success' => true, 'message' => 'Response deleted']);
    }

    public function manifest(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        // The manifest is served from the API origin, but the app runs on the FRONTEND
        // origin. Per the manifest spec, relative start_url/scope/icons resolve against
        // the manifest's (API) origin — which puts the installing document out of scope
        // and makes Chrome refuse to install. Resolve everything to the frontend origin.
        $base = null;
        try { $base = rtrim(\FormLogic\Helpers\AppUrl::frontendBase($request), '/'); } catch (\Throwable $e) { $base = null; }
        $appPath = '/app/' . $slug;

        $manifest = $this->buildPwaManifest($app, $base ?? '', $appPath, $appPath);

        $json = json_encode($manifest);
        if ($json === false) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Failed to build manifest'], 500);
        }
        $response->getBody()->write($json);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/manifest+json');
    }

    /**
     * GET /api/app/{slug}/welcome: what the site's sign-in and sign-up pages show of the app a visitor is signing in to
     * use (AppService::welcome). Public, as its web app manifest is, and for the same apps; any other is not found.
     */
    public function welcome(Request $request, Response $response, array $args): Response
    {
        $slug = (string) ($args['slug'] ?? '');
        $app = $this->validateSlug($slug) ? $this->appService->getAppBySlug($slug) : null;
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $welcome = AppService::welcome($app);
        // A SoftN app with no logo of the owner's shows its icon (AppLookService), as its tab and home screen do.
        if ($welcome['app']['logo'] === null && ($look = $this->lookOf($app)) !== null && $look['iconKind'] !== null) {
            $welcome['app']['logo'] = \FormLogic\Services\AppLookService::imagePath((string) $app['slug'], $look['iconKind'] === 'svg' ? 'icon.svg' : 'icon-192.png', $look['version']);
        }
        return $this->jsonResponse($response, $welcome)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * PWA manifest served at a CUSTOM DOMAIN root: GET /manifest.json. Resolves the request Host
     * (or ?host=) to a connected+active domain of a PUBLISHED app and returns a same-origin
     * installable manifest rooted at "/" (the branded launch page). Chrome refuses a cross-origin
     * scope, so start_url/scope/icons are built from the request scheme + verified Host — NOT
     * AppUrl::frontendBase (which deliberately ignores the Host). On a platform host (no custom
     * domain) this 404s; the VitePWA /manifest.webmanifest stays the platform default.
     */
    public function manifestByHost(Request $request, Response $response): Response
    {
        $hostHeader = $request->getHeaderLine('Host');
        $resolveHost = trim((string) ($request->getQueryParams()['host'] ?? ''));
        if ($resolveHost === '') {
            $resolveHost = $hostHeader;
        }
        $resolved = $resolveHost !== '' ? $this->appDomains->resolveAppSlugByHost($resolveHost) : null;
        if (!$resolved) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not found'], 404);
        }
        $app = $this->appService->getAppBySlug($resolved['slug']);
        if (!$app || ($app['status'] ?? '') !== 'published') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Not found'], 404);
        }

        // Same-origin base from the request scheme + canonical verified custom domain (never an
        // attacker-controlled Host header paired with `?host=`).
        $canonicalDomain = is_string($resolved['domain'] ?? null) && $resolved['domain'] !== ''
            ? $resolved['domain']
            : ($hostHeader !== '' ? $hostHeader : $resolveHost);
        $base = $this->sameOriginBase($request, $canonicalDomain);
        // The custom-domain PWA installs at the branded root ("/").
        $manifest = $this->buildPwaManifest($app, $base, '/', '/');

        $json = json_encode($manifest);
        if ($json === false) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Failed to build manifest'], 500);
        }
        $response->getBody()->write($json);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/manifest+json');
    }

    /**
     * Build a PWA web-app manifest for $app. $base is the ABSOLUTE origin that start_url/scope/icons
     * resolve against (the server-trusted frontend origin for the platform slug route; the same-origin
     * custom domain for the by-host route); pass '' when no trusted base is available. $startPath and
     * $scopePath are document paths within that origin. Never includes any form schema/field data.
     *
     * @param array<string,mixed> $app
     * @return array<string,mixed>
     */
    private function buildPwaManifest(array $app, string $base, string $startPath, string $scopePath): array
    {
        $theme = is_array($app['theme'] ?? null) ? $app['theme'] : [];
        $settings = is_array($app['settings'] ?? null) ? $app['settings'] : [];
        $base = rtrim($base, '/');

        // Defense-in-depth: a malformed stored hex would produce an invalid manifest
        // (browsers reject it). Fall back to a safe default if it isn't a valid hex.
        $hex = static fn(?string $v, string $default): string =>
            (is_string($v) && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $v)) ? $v : $default;

        $manifest = [
            'name' => $app['name'],
            // mb_substr (not substr): a byte-cut multibyte name would be invalid UTF-8,
            // which makes json_encode() return false -> an empty/broken manifest.
            'short_name' => $settings['pwaShortName'] ?? mb_substr((string) $app['name'], 0, 12),
            'description' => $app['description'] ?? '',
            'start_url' => $base . $startPath,
            'scope' => $base . $scopePath,
            'display' => 'standalone',
            'background_color' => $hex($theme['backgroundColor'] ?? null, '#ffffff'),
            'theme_color' => $hex($settings['pwaThemeColor'] ?? $theme['primaryColor'] ?? null, '#6366f1'),
            'icons' => [],
        ];

        // A SoftN app's own look (AppLookService): its icon, drawn at the sizes an installed app needs,
        // its description, and its loading background as the splash an installed app opens on.
        $look = $this->lookOf($app);
        if ($look !== null) {
            if ($look['description'] !== '') $manifest['description'] = $look['description'];
            if ($look['background'] !== null) $manifest['background_color'] = $look['background'];
            if ($look['themeColor'] !== null) $manifest['theme_color'] = $look['themeColor'];
            // Beside this manifest (/api/app/<slug>/manifest.json), wherever the API is; from a domain's root, its own /api.
            $own = \FormLogic\Services\AppLookService::manifestIcons($look, $startPath === '/' ? '/api/app/' . rawurlencode((string) $app['slug']) . '/look/' : 'look/');
            // A raster icon is all an installed app needs, so FormLogic's own are left out: an app
            // installed from its address shows its own icon. An SVG one keeps them beside it, for a
            // browser that wants a PNG.
            if ($own !== [] && $look['iconKind'] === 'raster') {
                $manifest['icons'] = $own;
                return $manifest;
            }
            if ($own !== []) {
                $own[] = ['src' => $base . '/pwa-192x192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'];
                $own[] = ['src' => $base . '/pwa-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'];
                $manifest['icons'] = $own;
                return $manifest;
            }
        }

        $icons = [];
        // The app's own logo first (branding), when set.
        if (!empty($app['logoUrl'])) {
            $icons[] = ['src' => $app['logoUrl'], 'sizes' => '192x192', 'type' => 'image/png'];
            $icons[] = ['src' => $app['logoUrl'], 'sizes' => '512x512', 'type' => 'image/png'];
        }
        // ALWAYS include the platform icons (absolute) so the manifest carries the 192 + 512 +
        // maskable icons Chrome requires to be installable — without these an app with no logo is
        // silently un-installable, even though the Deploy UI offers "Add to Home Screen".
        if ($base !== '') {
            $icons[] = ['src' => $base . '/pwa-192x192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => $base . '/pwa-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => $base . '/pwa-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
        }
        $manifest['icons'] = $icons;

        return $manifest;
    }

    /** A SoftN app's look (AppLookService), or null for any other app and where it cannot be read. */
    private function lookOf(array $app): ?array
    {
        if ($this->look === null) return null;
        try { return $this->look->resolve($app); } catch (\Throwable) { return null; }
    }

    /**
     * Same-origin absolute base (scheme://authority) for a custom-domain manifest. The authority is the
     * verified Host; the scheme comes from X-Forwarded-Proto when proxied, else the request URI scheme,
     * defaulting to https (custom domains require HTTPS in production).
     */
    private function sameOriginBase(Request $request, string $host): string
    {
        // Upgrade-only: X-Forwarded-Proto is honored only to CONFIRM https (a proxy forwarding http on the
        // wire); a spoofed "X-Forwarded-Proto: http" must not downgrade a same-origin manifest to cleartext.
        $proto = strtolower(trim(explode(',', $request->getHeaderLine('X-Forwarded-Proto'))[0]));
        if ($proto === 'https') {
            return 'https://' . $host;
        }
        // Production default-https (hardening #4): a TLS-terminating proxy that does NOT set
        // X-Forwarded-Proto shows the backend plain http, but a live custom domain is always served over
        // TLS in production — so only development may ever emit http (keeps http://formlogic.local
        // working). Mirrors config/settings.php's safe-by-default env read: anything other than an
        // explicit APP_ENV=development counts as production.
        if (($_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: 'production')) !== 'development') {
            return 'https://' . $host;
        }
        return (strtolower($request->getUri()->getScheme()) === 'http' ? 'http' : 'https') . '://' . $host;
    }

    public function lookupRecords(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $queryParams = $request->getQueryParams();
        foreach (['targetFormId', 'displayFieldIds', 'searchFieldIds', 'q', 'ids'] as $name) {
            if (isset($queryParams[$name]) && !is_string($queryParams[$name])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => "`$name` is one value"], 400);
            }
        }
        $targetFormId = $queryParams['targetFormId'] ?? '';

        if (!$targetFormId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'targetFormId is required'], 400);
        }

        // Verify target form belongs to same app
        if (!$this->verifyFormBelongsToApp($app['id'], $targetFormId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Target form not found in this app'], 404);
        }

        // Check permission on target form
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $targetFormId);
        $canViewOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $targetFormId);

        if (!$canViewAll && !$canViewOwn) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        $displayFieldIds = !empty($queryParams['displayFieldIds']) ? explode(',', $queryParams['displayFieldIds']) : [];
        $searchFieldIds = !empty($queryParams['searchFieldIds']) ? explode(',', $queryParams['searchFieldIds']) : [];
        $searchQuery = $queryParams['q'] ?? '';
        $idsParam = $queryParams['ids'] ?? '';
        $limit = max(1, min((int)($queryParams['limit'] ?? 20), 100));
        $offset = max(0, (int)($queryParams['offset'] ?? 0));

        // Get target form to know field structure
        $targetForm = $this->formService->getForm($targetFormId);
        if (!$targetForm) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Target form not found'], 404);
        }

        // Validate that requested field IDs actually belong to the target form
        $validFieldIds = array_column($targetForm['fields'] ?? [], 'id');
        if (!empty($displayFieldIds)) {
            $displayFieldIds = array_intersect($displayFieldIds, $validFieldIds);
        }
        if (!empty($searchFieldIds)) {
            $searchFieldIds = array_intersect($searchFieldIds, $validFieldIds);
        }

        // Use SQL-level search when a query is provided
        $scope = $canViewAll ? 'all' : 'own';

        // Resolve specific IDs mode — fetch records by explicit ID list
        if ($idsParam !== '') {
            $requestedIds = array_filter(array_map('trim', explode(',', $idsParam)), fn($id) => $id !== '');
            // Cap the number of IDs to prevent memory exhaustion
            $requestedIds = array_slice($requestedIds, 0, 500);
            $matchedResponses = $this->responseService->getResponsesByIds($targetFormId, $requestedIds);
            // Apply scope filtering: if user can only view own, filter out others' responses
            if ($scope === 'own') {
                $matchedResponses = array_filter($matchedResponses, function ($r) use ($userId) {
                    return ($r['metadata']['submittedByUserId'] ?? null) === $userId;
                });
                $matchedResponses = array_values($matchedResponses);
            }
            $totalCount = count($matchedResponses);
        } elseif ($searchQuery !== '') {
            // Push search to SQL via json_extract
            $effectiveSearchFields = !empty($searchFieldIds) ? $searchFieldIds : [];
            $searchOptions = ['limit' => $limit, 'offset' => $offset];
            // Push scope filtering into SQL to avoid post-pagination filtering
            if ($scope === 'own') {
                $searchOptions['submittedByUserId'] = $userId;
            }
            try {
                $result = $this->responseService->getFormResponsesSearchable(
                    $targetFormId,
                    $searchQuery,
                    $effectiveSearchFields,
                    $searchOptions
                );
            } catch (\FormLogic\Services\ResponseListRefused $e) {
                // A target kept in an app's table, asked for rows past where it is read by offset.
                return $this->jsonError($response, $e->getMessage(), 400, $e->errorCode);
            }
            $matchedResponses = $result['responses'];
            $totalCount = $result['total'];
        } else {
            // No search — use existing pagination at SQL level
            try {
                $matchedResponses = $this->appResponseService->getResponses($targetFormId, $scope, $userId, [
                    'limit' => $limit,
                    'offset' => $offset,
                ]);
            } catch (\FormLogic\Services\ResponseListRefused $e) {
                return $this->jsonError($response, $e->getMessage(), 400, $e->errorCode);
            }
            // Get total count for pagination (scoped to user if scope=own)
            $totalCount = $this->responseService->getResponseCount(
                $targetFormId,
                $scope === 'own' ? $userId : null
            );
        }

        // Build display labels for results
        $records = [];
        foreach ($matchedResponses as $resp) {
            $answers = $resp['answers'] ?? [];

            $displayParts = [];
            if (!empty($displayFieldIds)) {
                foreach ($displayFieldIds as $fieldId) {
                    $val = $answers[$fieldId] ?? null;
                    if ($val !== null && $val !== '') {
                        $displayParts[] = is_array($val) ? implode(', ', $val) : (string)$val;
                    }
                }
            } else {
                $count = 0;
                foreach ($targetForm['fields'] as $field) {
                    if ($count >= 2) break;
                    if (in_array($field['type'], ['short_text', 'long_text', 'email', 'phone', 'number', 'url'])) {
                        $val = $answers[$field['id']] ?? null;
                        if ($val !== null && $val !== '') {
                            $displayParts[] = is_array($val) ? implode(', ', $val) : (string)$val;
                            $count++;
                        }
                    }
                }
            }

            $fieldData = [];
            foreach ($displayFieldIds as $fid) {
                $fieldData[$fid] = $answers[$fid] ?? null;
            }

            $records[] = [
                'id' => $resp['id'],
                'display' => implode(' - ', $displayParts) ?: ('Record ' . substr($resp['id'], 0, 8)),
                'fields' => $fieldData,
                'submittedAt' => $resp['submittedAt'] ?? '',
            ];
        }

        return $this->jsonResponse($response, [
            'records' => array_values($records),
            'count' => $totalCount,
        ]);
    }

    /**
     * POST /api/app/{slug}/reports/run
     * Run a no-code report spec against one of the app's forms. Read-only (a scoped SELECT); the spec
     * is data, never SQL. Permission-scoped per form (view-all → all rows, view-own → the caller's).
     */
    public function runReport(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'] ?? '';
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $body = $request->getParsedBody() ?? [];
        $spec = is_array($body['spec'] ?? null) ? $body['spec'] : (is_array($body) ? $body : []);
        if (!isset($spec['formId']) && isset($body['formId'])) { $spec['formId'] = $body['formId']; }
        $r = $this->resolveAndRunSpec($app, (string) $userId, is_array($spec) ? $spec : []);
        return $this->jsonResponse($response, $r['body'], $r['status']);
    }

    /**
     * POST /api/app/{slug}/reports/run-batch
     * Run several report specs in one round (one request per dashboard, not one per widget). Same
     * permission scoping as run; a spec that fails individually yields an {error:true} entry rather
     * than failing the whole batch, so one broken widget can't blank the dashboard.
     */
    public function runReportBatch(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'] ?? '';
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $app = $this->appService->getAppBySlug($slug);
        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }
        $body = $request->getParsedBody() ?? [];
        $specs = is_array($body['specs'] ?? null) ? array_slice($body['specs'], 0, 40) : [];
        $results = [];
        foreach ($specs as $spec) {
            if (!is_array($spec)) { $results[] = ['error' => true]; continue; }
            $r = $this->resolveAndRunSpec($app, (string) $userId, $spec);
            $results[] = $r['status'] === 200 ? $r['body'] : ['viz' => (string) ($spec['viz'] ?? 'kpi'), 'error' => true];
        }
        return $this->jsonResponse($response, ['results' => $results]);
    }

    /**
     * Shared per-spec resolve → permission-check → join-authorise → run. Returns
     * ['status' => int, 'body' => array] so both the single and batch endpoints reuse identical
     * scoping (joins re-derived server-side; the spec's declared joins are never trusted).
     */
    private function resolveAndRunSpec(array $app, string $userId, array $spec): array
    {
        $formId = (string) ($spec['formId'] ?? '');
        if ($formId === '') {
            return ['status' => 400, 'body' => ['error' => true, 'message' => 'formId is required']];
        }
        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return ['status' => 404, 'body' => ['error' => true, 'message' => 'Form not found in this app']];
        }

        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        $canViewOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $formId);
        if (!$canViewAll && !$canViewOwn) {
            return ['status' => 403, 'body' => ['error' => true, 'message' => 'Permission denied']];
        }

        $form = $this->formService->getForm($formId);
        if (!$form) {
            return ['status' => 404, 'body' => ['error' => true, 'message' => 'Form not found']];
        }

        // Resolve + authorise cross-form joins. A join is only allowed ALONG a real linked_record
        // relationship on the base form (via field → target form), and the joined form must be in this
        // app and viewable by the caller. Anything not meeting that is silently dropped (no error).
        $baseLinked = [];
        foreach ($form['fields'] ?? [] as $f) {
            if (($f['type'] ?? '') === 'linked_record' && !empty($f['properties']['targetFormId'])) {
                $baseLinked[$f['id']] = (string) $f['properties']['targetFormId'];
            }
        }
        $resolvedJoins = [];
        $seenJoinForms = [];
        foreach ($spec['joins'] ?? [] as $j) {
            if (!is_array($j)) { continue; }
            $via = (string) ($j['via'] ?? '');
            $jFormId = (string) ($j['formId'] ?? '');
            if (!isset($baseLinked[$via]) || $baseLinked[$via] !== $jFormId) { continue; } // must be a real link
            if (isset($seenJoinForms[$jFormId])) { continue; } // one join per target form (MVP)
            if (!$this->verifyFormBelongsToApp($app['id'], $jFormId)) { continue; }
            $jViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $jFormId);
            $jViewOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $jFormId);
            if (!$jViewAll && !$jViewOwn) { continue; }
            $jForm = $this->formService->getForm($jFormId);
            if (!$jForm) { continue; }
            $seenJoinForms[$jFormId] = true;
            $resolvedJoins[] = [
                'formId' => $jFormId,
                'via' => $via,
                'type' => (($j['type'] ?? 'left') === 'inner') ? 'inner' : 'left',
                // A view-own caller must only see their own rows of the joined form too.
                'scope' => $jViewAll ? 'all' : 'own',
                'fields' => $jForm['fields'] ?? [],
                'path' => $this->sqlite->getFormDbPath($jFormId),
            ];
        }

        // Linked-record labels in table cells may only reveal target forms this member can view (else
        // the label leaks a hidden record's name). Build that allowlist from the member's permissions.
        $perms = $this->appUserService->getUserPermissions($app['id'], $userId);
        $appLevel = $perms['appLevel'] ?? [];
        $viewAppWide = in_array(AppPermissions::VIEW_ALL_RESPONSES, $appLevel, true)
            || in_array(AppPermissions::VIEW_OWN_RESPONSES, $appLevel, true)
            || in_array(AppPermissions::MANAGE_APP, $appLevel, true);
        $resolvableFormIds = [];
        $ownOnlyFormIds = [];
        foreach ($this->appService->getAppForms($app['id']) as $af) {
            $fid = (string) ($af['formId'] ?? '');
            $fl = $perms['formLevel'][$fid] ?? [];
            if ($fid !== '' && ($viewAppWide
                || in_array(AppPermissions::VIEW_ALL_RESPONSES, $fl, true)
                || in_array(AppPermissions::VIEW_OWN_RESPONSES, $fl, true))) {
                $resolvableFormIds[] = $fid;
                if (!$this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $fid)) {
                    $ownOnlyFormIds[] = $fid;
                }
            }
        }

        try {
            // Relative date filters are evaluated in the app's timezone (falls back to UTC).
            $tz = (string) ($app['settings']['timezone'] ?? 'UTC') ?: 'UTC';
            $svc = new \FormLogic\Services\ReportService($this->sqlite, $this->formService, $this->mysql);
            $result = $svc->runReport($spec, $form['fields'] ?? [], $formId, $canViewAll ? 'all' : 'own', $userId, $resolvedJoins, $tz, $resolvableFormIds, $ownOnlyFormIds);
            return ['status' => 200, 'body' => $result];
        } catch (\FormLogic\Services\PrivateFormEncryptedException $e) {
            // §9.2: reports over ciphertext refuse loudly (typed), never empty charts.
            return ['status' => 400, 'body' => ['error' => true, 'message' => $e->getMessage(), 'code' => \FormLogic\Services\PrivateFormEncryptedException::ERROR_CODE]];
        } catch (\Throwable $e) {
            return ['status' => 500, 'body' => ['error' => true, 'message' => 'Failed to run report']];
        }
    }

    public function getRelatedRecords(Request $request, Response $response, array $args): Response
    {
        $slug = $args['slug'];
        if (!$this->validateSlug($slug)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }
        $formId = $args['formId'];
        $responseId = $args['id'];
        $app = $this->appService->getAppBySlug($slug);

        if (!$app || !$this->appService->isRuntimeVisible($app, $request->getAttribute('userId'))) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'App not found'], 404);
        }

        if (!$this->verifyFormBelongsToApp($app['id'], $formId)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }

        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        // Verify the response actually belongs to this form
        $targetResp = $this->responseService->getResponse($formId, $responseId);
        if (!$targetResp) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }

        // Check view permission and ownership
        $canViewAll = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $formId);
        $canViewOwn = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $formId);
        if (!$canViewAll && !$canViewOwn) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
        }

        // If user only has VIEW_OWN, verify this response belongs to them
        if (!$canViewAll) {
            $isOwn = ($targetResp['metadata']['submittedByUserId'] ?? null) === $userId;
            if (!$isOwn) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'Permission denied'], 403);
            }
        }

        // Inverse lookup: fetch this record's inbound links in ONE bounded pass and group by
        // the RELATIONSHIP (source form + field), so two links from the same form via different
        // linked_record fields become distinct grids with their own config. No cross-group
        // offset paging — each group returns its full deduped record set and the UI caps the
        // per-relationship display. (A single record realistically has far fewer inbound links
        // than the cap; the client no longer sends limit/offset.)
        $linkCap = 2000;
        $stmt = $this->mysql->prepare(
            "SELECT source_form_id, source_response_id, field_id FROM response_links WHERE target_form_id = :tf AND target_response_id = :tr ORDER BY source_form_id, field_id, source_response_id LIMIT :lim"
        );
        $stmt->bindValue('tf', $formId);
        $stmt->bindValue('tr', $responseId);
        $stmt->bindValue('lim', $linkCap, PDO::PARAM_INT);
        $stmt->execute();
        $links = $stmt->fetchAll();

        // Group by (source form, field); dedup source response ids within each group.
        $groups = [];
        foreach ($links as $link) {
            $key = $link['source_form_id'] . '|' . $link['field_id'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['formId' => $link['source_form_id'], 'fieldId' => $link['field_id'], 'ids' => []];
            }
            $groups[$key]['ids'][$link['source_response_id']] = true;
        }

        $appForms = $this->appService->getAppForms($app['id']);
        $appFormMap = [];
        foreach ($appForms as $af) {
            $appFormMap[$af['formId']] = $af;
        }

        // Cache each distinct source form + its per-form view permission across relationships.
        $formCache = [];
        $permCache = [];

        // Match-based relations (RelatedRecords::matchRelations): scan the app's forms for
        // linked_record fields that join this form by a shared answer key and fold the
        // matching records into the same groups the explicit links produced.
        $targetAnswers = $targetResp['answers'] ?? [];
        foreach ($appFormMap as $sfId => $af) {
            if (!array_key_exists($sfId, $formCache)) {
                $formCache[$sfId] = $this->formService->getForm($sfId) ?: null;
            }
            $sourceForm = $formCache[$sfId];
            if (!$sourceForm) {
                continue;
            }
            RelatedRecords::mergeMatchGroups(
                $groups,
                $sourceForm,
                (string) $sfId,
                $formId,
                $responseId,
                is_array($targetAnswers) ? $targetAnswers : [],
                fn (string $fid, string $field, string $value) =>
                    $this->responseService->getFormResponses($fid, ['answersEq' => [$field => $value], 'limit' => 500])
            );
        }

        if (empty($groups)) {
            return $this->jsonResponse($response, ['related' => []]);
        }
        $related = [];
        foreach ($groups as $key => $g) {
            $sourceFormId = $g['formId'];
            $fieldId = $g['fieldId'];
            if (!isset($appFormMap[$sourceFormId])) continue;

            if (!array_key_exists($sourceFormId, $permCache)) {
                $all = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_ALL_RESPONSES, $sourceFormId);
                $own = $this->appUserService->hasPermission($app['id'], $userId, AppPermissions::VIEW_OWN_RESPONSES, $sourceFormId);
                $permCache[$sourceFormId] = ($all || $own) ? ['all' => $all, 'own' => $own] : false;
            }
            $perm = $permCache[$sourceFormId];
            if ($perm === false) continue;

            if (!array_key_exists($sourceFormId, $formCache)) {
                $formCache[$sourceFormId] = $this->formService->getForm($sourceFormId) ?: null;
            }
            $sourceForm = $formCache[$sourceFormId];
            if (!$sourceForm) continue;

            [$cfg, $columns] = RelatedRecords::fieldConfig($sourceForm, (string) $fieldId);
            if ($cfg['hidden']) continue;

            $sourceResponses = $this->responseService->getResponsesByIds($sourceFormId, array_map('strval', array_keys($g['ids'])));
            if (!$perm['all']) {
                $sourceResponses = array_filter($sourceResponses, fn($r) => ($r['metadata']['submittedByUserId'] ?? null) === $userId);
            }
            $records = RelatedRecords::buildRecords($sourceResponses, $sourceForm, $cfg['displayFieldIds'], $cfg['columnFieldIds']);
            if (empty($records)) continue;

            $appForm = $appFormMap[$sourceFormId];
            $related[$key] = [
                'key' => $key,
                'formId' => $sourceFormId,
                'displayName' => $appForm['displayName'] ?? $sourceForm['title'],
                'fieldLabel' => $cfg['fieldLabel'],
                'fieldId' => $fieldId,
                'allowMultiple' => $cfg['allowMultiple'],
                'allowAdd' => $cfg['allowAdd'],
                'allowDelete' => $cfg['allowDelete'],
                'pageSize' => $cfg['pageSize'],
                'columns' => $columns,
                'records' => $records,
                'count' => count($records),
            ];
        }

        return $this->jsonResponse($response, ['related' => $related]);
    }

    private function verifyFormBelongsToApp(string $appId, string $formId): bool
    {
        // Cheap boolean check (indexed) instead of fetching + scanning the full
        // getAppForms JOIN just to test membership.
        return $this->appService->formBelongsToApp($appId, $formId);
    }

    /**
     * Resolve linked record fields in responses by batch-loading display values.
     */
    private function resolveLinkedRecords(array $responses, array $form, string $appId, string $userId): array
    {
        // Find linked_record fields
        $linkedFields = [];
        foreach ($form['fields'] as $field) {
            if ($field['type'] === 'linked_record' && !empty($field['properties']['targetFormId'])) {
                $linkedFields[] = $field;
            }
        }

        if (empty($linkedFields)) {
            return $responses;
        }

        // Build set of forms that belong to this app (cross-tenant guard)
        $appForms = $this->appService->getAppForms($appId);
        $appFormIds = [];
        foreach ($appForms as $af) {
            $appFormIds[$af['formId']] = true;
        }

        // Collect all referenced response IDs grouped by target form
        $refsByForm = []; // targetFormId => [responseId => true]
        foreach ($responses as $resp) {
            $answers = $resp['answers'] ?? [];
            foreach ($linkedFields as $field) {
                $targetFormId = $field['properties']['targetFormId'] ?? null;
                if (!$targetFormId) continue;
                $val = $answers[$field['id']] ?? null;
                if ($val === null) continue;

                if (!isset($refsByForm[$targetFormId])) {
                    $refsByForm[$targetFormId] = [];
                }

                if (is_array($val)) {
                    foreach ($val as $id) {
                        if (is_string($id) && $id !== '') {
                            $refsByForm[$targetFormId][$id] = true;
                        }
                    }
                } elseif (is_string($val) && $val !== '') {
                    $refsByForm[$targetFormId][$val] = true;
                }
            }
        }

        // Match-based FORWARD resolution (single-record detail only, to keep list payloads
        // cheap): a linked_record field with properties.matchField whose answer is EMPTY —
        // flow-/logic-written rows never set the picker value — resolves its target by the
        // shared join key (e.g. a transcript turn's call_id → its Call). Newest match wins.
        // The synthesized target goes into _resolved only; the stored answer stays empty.
        // The lookup itself is guarded like the batch load below (a form of this app the caller
        // may view; only their own records under view-own): the target id is whatever the form's
        // author wrote, and even an unresolved match used to hand back the matched record's id.
        $matchResolved = []; // respIndex => fieldId => targetResponseId
        if (count($responses) === 1) {
            foreach ($responses as $ri => $resp) {
                $answers = $resp['answers'] ?? [];
                foreach ($linkedFields as $field) {
                    $props = $field['properties'] ?? [];
                    $targetFormId = $props['targetFormId'] ?? null;
                    $matchField = $props['matchField'] ?? null;
                    if (!$targetFormId || !is_string($matchField) || $matchField === '') continue;
                    if (!isset($appFormIds[$targetFormId])) continue;
                    $existing = $answers[$field['id']] ?? null;
                    if ($existing !== null && $existing !== '' && $existing !== []) continue;
                    $tmf = $props['targetMatchField'] ?? null;
                    $tmf = is_string($tmf) && $tmf !== '' ? $tmf : $matchField;
                    $key = $answers[$matchField] ?? null;
                    if (!is_scalar($key)) continue;
                    $key = trim((string) $key);
                    if ($key === '') continue;
                    $matchOptions = ['answersEq' => [$tmf => $key], 'limit' => 1];
                    if (!$this->appUserService->hasPermission($appId, $userId, AppPermissions::VIEW_ALL_RESPONSES, $targetFormId)) {
                        if (!$this->appUserService->hasPermission($appId, $userId, AppPermissions::VIEW_OWN_RESPONSES, $targetFormId)) continue;
                        $matchOptions['submittedByUserId'] = $userId;
                    }
                    $matches = $this->responseService->getFormResponses($targetFormId, $matchOptions);
                    $mid = $matches[0]['id'] ?? null;
                    if (!is_string($mid) || $mid === '') continue;
                    $matchResolved[$ri][$field['id']] = $mid;
                    $refsByForm[$targetFormId][$mid] = true; // label loads through the normal batch
                }
            }
        }

        // Batch-load referenced records
        $resolvedCache = []; // fieldId => responseId => { id, display }
        foreach ($refsByForm as $targetFormId => $idMap) {
            // Cross-tenant guard: only resolve forms that belong to this app
            if (!isset($appFormIds[$targetFormId])) {
                continue;
            }

            $targetForm = $this->formService->getForm($targetFormId);
            if (!$targetForm) continue;


            // Check permissions before loading target responses
            $canViewAllTarget = $this->appUserService->hasPermission($appId, $userId, AppPermissions::VIEW_ALL_RESPONSES, $targetFormId);
            $canViewOwnTarget = $this->appUserService->hasPermission($appId, $userId, AppPermissions::VIEW_OWN_RESPONSES, $targetFormId);

            if (!$canViewAllTarget && !$canViewOwnTarget) {
                // User has no permission on target form — skip resolving these records
                continue;
            }

            $targetResponses = $this->responseService->getResponsesByIds($targetFormId, array_map('strval', array_keys($idMap)));

            // Filter by ownership if user only has VIEW_OWN_RESPONSES
            if (!$canViewAllTarget) {
                $targetResponses = array_filter($targetResponses, fn($r) => ($r['metadata']['submittedByUserId'] ?? null) === $userId);
            }

            // Two fields can link to one form and name its records by other answers of theirs.
            foreach ($linkedFields as $field) {
                if ($field['properties']['targetFormId'] !== $targetFormId) continue;
                $displayFieldIds = $field['properties']['displayFieldIds'] ?? [];
                foreach ($targetResponses as $tr) {
                    $answers = $tr['answers'] ?? [];
                    $parts = [];
                    if (!empty($displayFieldIds)) {
                        foreach ($displayFieldIds as $dfid) {
                            $val = $answers[$dfid] ?? null;
                            if ($val !== null && $val !== '') {
                                $parts[] = is_array($val) ? implode(', ', $val) : (string)$val;
                            }
                        }
                    } else {
                        // No display fields configured — derive a smart label (prefers name fields,
                        // first+last concat, etc.), falling back to the first text field.
                        $guess = \FormLogic\Helpers\RecordLabel::guess($targetForm['fields'], $answers);
                        if ($guess !== null && $guess !== '') { $parts[] = $guess; }
                    }

                    $resolvedCache[$field['id']][$tr['id']] = [
                        'id' => $tr['id'],
                        'display' => implode(' - ', $parts) ?: ('Record ' . substr($tr['id'], 0, 8)),
                    ];
                }
            }
        }

        // Inject _resolved into each response
        foreach ($responses as $ri => &$resp) {
            $answers = $resp['answers'] ?? [];
            $resolved = [];

            foreach ($linkedFields as $field) {
                $targetFormId = $field['properties']['targetFormId'] ?? null;
                if (!$targetFormId) continue;
                $val = $answers[$field['id']] ?? null;
                // Empty answer resolved through the match join (detail view only, above).
                if (($val === null || $val === '' || $val === []) && isset($matchResolved[$ri][$field['id']])) {
                    $val = $matchResolved[$ri][$field['id']];
                }
                if ($val === null) continue;

                if (is_array($val)) {
                    $resolvedItems = [];
                    foreach ($val as $id) {
                        if (!is_scalar($id)) {
                            continue;
                        }
                        $resolvedItems[] = $resolvedCache[$field['id']][$id] ?? [
                            'id' => $id,
                            'display' => 'Record not found',
                        ];
                    }
                    $resolved[$field['id']] = $resolvedItems;
                } else {
                    $resolved[$field['id']] = $resolvedCache[$field['id']][$val] ?? [
                        'id' => $val,
                        'display' => 'Record not found',
                    ];
                }
            }

            if (!empty($resolved)) {
                $resp['_resolved'] = $resolved;
            }
        }
        unset($resp);

        return $responses;
    }

    /**
     * The refusal for answers past ResponseService::MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES (a
     * 422 body: the usual validation shape, the first field's sentence as the message, so an
     * offline batch's per-item error names the field too), or null when none is.
     *
     * @return array<string, mixed>|null
     */
    private function answerShapeRefusal(array $fields, array $answers): ?array
    {
        $errors = $this->responseService->answerShapeErrors($fields, $answers);
        if ($errors === []) {
            return null;
        }
        $problems = ResponseService::answerShapeProblems($answers);
        return [
            'error' => true,
            'code' => (string) reset($problems),
            'message' => (string) reset($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Validate answers against form field definitions
     */
    private function validateAnswers(array $fields, array $answers): array
    {
        $errors = [];

        // Resolve conditional visibility from the submitted answers so we don't
        // enforce required (or type validation) on fields the user couldn't see —
        // and so 'require' actions are honored. Parity with the standalone + external
        // API paths; without it a conditionally-hidden required field makes an
        // app form permanently unsubmittable.
        $visibility = $this->responseService->computeFieldVisibility($fields, $answers);

        foreach ($fields as $field) {
            $fieldId = $field['id'] ?? null;
            if (!$fieldId) {
                continue;
            }

            $fieldType = $field['type'] ?? 'short_text';

            // Skip validation for non-input field types
            if (in_array($fieldType, ['section', 'statement', 'welcome_screen', 'thank_you', 'calculated', 'hidden'], true)) {
                continue;
            }

            // Skip fields hidden by conditional logic (can't be filled -> dead-end);
            // use the logic-derived effective-required (honors 'require' actions).
            // Hidden-by-logic fields lose only their REQUIRED status; an answer that
            // arrives for one is still type-checked (see ResponseController).
            $fieldVis = $visibility[$fieldId] ?? ['visible' => true, 'required' => (bool)($field['required'] ?? false)];
            $isRequired = $fieldVis['visible'] && $fieldVis['required'];

            $value = $answers[$fieldId] ?? null;

            // Check required fields
            if ($isRequired && ($value === null || $value === '' || $value === [] || (is_string($value) && trim($value) === ''))) {
                $errors[$fieldId] = 'This field is required';
                continue;
            }

            // Skip further validation if empty and not required
            if ($value === null || $value === '' || $value === [] || (is_string($value) && trim($value) === '')) {
                continue;
            }

            // Type-specific validation
            $typeError = $this->validateFieldType($field, $value);
            if ($typeError) {
                $errors[$fieldId] = $typeError;
                continue;
            }
            // Builder-configured rules (min/maxLength, min/max, pattern, number bounds, date format)
            $ruleError = $this->responseService->validateFieldRules($field, $value);
            if ($ruleError) {
                $errors[$fieldId] = $ruleError;
            }
        }

        return $errors;
    }

    /**
     * Drop answers that don't correspond to a real input field (calculated /
     * statement / welcome / thank-you fields and unknown ids), so clients can't
     * persist forged computed values or arbitrary keys. Mirrors ResponseController.
     */
    private function sanitizeAnswers(array $fields, array $answers): array
    {
        if (!is_array($answers)) {
            return [];
        }
        $inputFieldIds = [];
        $nonInputTypes = ['calculated', 'section', 'statement', 'welcome_screen', 'thank_you', 'hidden'];
        foreach ($fields as $field) {
            $id = $field['id'] ?? null;
            if (!$id) {
                continue;
            }
            if (!in_array($field['type'] ?? 'short_text', $nonInputTypes, true)) {
                $inputFieldIds[$id] = true;
            }
        }
        $sanitized = [];
        foreach ($answers as $fieldId => $value) {
            if (isset($inputFieldIds[$fieldId])) {
                $sanitized[$fieldId] = $value;
            }
        }
        return $sanitized;
    }

    /**
     * Validate a field value against its type
     */
    private function validateFieldType(array $field, $value): ?string
    {
        $type = $field['type'] ?? 'short_text';

        // Scalar-typed fields must receive a scalar value. A client submitting an
        // array/object for e.g. a phone field would otherwise reach preg_match()
        // and throw an uncaught TypeError (HTTP 500). Reject it cleanly as a 400.
        // (Mirrors the standalone and External API validators.)
        $scalarTypes = ['short_text', 'long_text', 'email', 'url', 'number', 'phone', 'date', 'datetime', 'time'];
        if (in_array($type, $scalarTypes, true) && !is_scalar($value)) {
            return 'Invalid value';
        }

        switch ($type) {
            case 'email':
                if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    return 'Invalid email address';
                }
                break;
            case 'url':
                if (!filter_var($value, FILTER_VALIDATE_URL)) {
                    return 'Invalid URL';
                }
                break;
            case 'number':
                if (!is_numeric($value)) {
                    return 'Must be a number';
                }
                break;
            case 'phone':
                if (!is_string($value)) {
                    return 'Invalid phone number format';
                }
                if (!preg_match('/^\+[1-9]\d{6,14}$/', $value) &&
                    !preg_match('/^[\d\s\-\+\(\)\.]+$/', $value)) {
                    return 'Invalid phone number format';
                }
                if (!preg_match('/^\+[1-9]\d{6,14}$/', $value)) {
                    $digitCount = preg_match_all('/\d/', $value);
                    if ($digitCount < 6) {
                        return 'Phone number must contain at least 6 digits';
                    }
                }
                break;
            case 'date':
            case 'datetime':
            case 'time':
                if (is_string($value) && strlen($value) > 100) {
                    return 'Invalid date/time format';
                }
                break;
            case 'rating':
                $properties = $field['properties'] ?? [];
                $maxStars = $properties['maxStars'] ?? 5;
                if (!is_numeric($value) || $value < 1 || $value > $maxStars) {
                    return "Rating must be between 1 and {$maxStars}";
                }
                break;
            case 'scale':
                [$min, $max] = ResponseService::scaleRange($field);
                if (!is_numeric($value) || $value < $min || $value > $max) {
                    return "Value must be between {$min} and {$max}";
                }
                break;
            case 'dropdown':
            case 'multiple_choice':
                $properties = $field['properties'] ?? [];
                $options = $properties['options'] ?? [];
                $allowedValues = array_column($options, 'value');
                if (!in_array($value, $allowedValues, true)) {
                    return 'Invalid selection';
                }
                break;
            case 'checkboxes':
                if (!is_array($value)) {
                    return 'Invalid selection format';
                }
                $properties = $field['properties'] ?? [];
                $options = $properties['options'] ?? [];
                $allowedValues = array_column($options, 'value');
                if (count($value) > max(count($allowedValues), 1)) {
                    return 'Too many selections';
                }
                foreach ($value as $selected) {
                    if (!in_array($selected, $allowedValues, true)) {
                        return 'Invalid selection';
                    }
                }
                break;
            case 'short_text':
            case 'long_text':
                if (is_string($value)) {
                    $maxLength = $type === 'short_text' ? 1000 : 50000;
                    if (mb_strlen($value) > $maxLength) {
                        return "Text exceeds maximum length of {$maxLength} characters";
                    }
                }
                break;
            case 'location':
                if (!is_array($value)) {
                    return 'Invalid location format';
                }
                if (!isset($value['latitude']) || !isset($value['longitude'])) {
                    return 'Location must include latitude and longitude';
                }
                if (!is_numeric($value['latitude']) || !is_numeric($value['longitude'])) {
                    return 'Latitude and longitude must be numbers';
                }
                if ($value['latitude'] < -90 || $value['latitude'] > 90) {
                    return 'Latitude must be between -90 and 90';
                }
                if ($value['longitude'] < -180 || $value['longitude'] > 180) {
                    return 'Longitude must be between -180 and 180';
                }
                break;
            case 'linked_record':
                // A reference is a record id, or a list of them. Nested arrays used
                // to be stored verbatim and then crashed every reader that indexed
                // a cache with the value (TypeError → 500 on the owner's responses
                // list, the CSV export and the app record list — permanently).
                foreach ((is_array($value) ? $value : [$value]) as $ref) {
                    if (is_int($ref)) {
                        continue; // stored as text, see ResponseService::beforeCalculation()
                    }
                    if (!is_string($ref) || $ref === '' || strlen($ref) > 64 || !preg_match('/^[A-Za-z0-9_-]+$/', $ref)) {
                        return 'Invalid linked record reference';
                    }
                }
                if (is_array($value) && count($value) > 200) {
                    return 'Too many linked records';
                }
                break;

            case 'file_upload':
                if (!is_array($value)) {
                    return 'Invalid file upload format';
                }
                // Honor the field's allowMultiple setting server-side.
                if (empty($field['properties']['allowMultiple']) && count($value) > 1) {
                    return 'Only one file is allowed for this field';
                }
                // Cap the file count (mirrors the standalone submission path).
                $maxFiles = $field['properties']['maxFiles'] ?? 20;
                if (count($value) > $maxFiles) {
                    return "Maximum of {$maxFiles} files allowed";
                }
                // Validate each file metadata entry
                foreach ($value as $item) {
                    if (!is_array($item) || !isset($item['id']) || !isset($item['originalFilename'])) {
                        return 'Invalid file metadata';
                    }
                    if (!is_string($item['originalFilename']) || mb_strlen($item['originalFilename']) > 255) {
                        return 'Invalid file name';
                    }
                }
                break;
        }

        return null;
    }

    /**
     * Strip sensitive metadata (IP, user agent, referrer, browser language) from response
     * data. App MEMBERS never see another submitter's network/browser trail; the APP OWNER
     * (the data controller — same person who sees it in the builder's response views) keeps
     * it, so pass $isOwner from the app row when the caller is the owner.
     */
    private function stripSensitiveMetadata(array $resp, bool $isOwner = false): array
    {
        if ($isOwner) {
            return $resp;
        }
        if (isset($resp['metadata']) && is_array($resp['metadata'])) {
            unset(
                $resp['metadata']['ipAddress'],
                $resp['metadata']['userAgent'],
                $resp['metadata']['referrer'],
                $resp['metadata']['language']
            );
        }
        return $resp;
    }
}
