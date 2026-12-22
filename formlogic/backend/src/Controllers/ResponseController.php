<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Services\SubmissionIdempotencyService;

use FormLogic\Helpers\RelatedRecords;
use FormLogic\Services\DuplicateResponseIdException;
use FormLogic\Services\EnvelopeValidator;
use FormLogic\Services\EncryptionEnablingException;
use FormLogic\Services\FormEncryptionService;
use FormLogic\Services\PrivateFormEncryptedException;
use FormLogic\Services\ResponseListRefused;
use FormLogic\Services\ResponseService;
use FormLogic\Services\FormService;
use FormLogic\Services\AppService;
use FormLogic\Services\EmailService;
use FormLogic\Services\ScriptRejection;
use FormLogic\Services\AuditService;
use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Database\SqliteSnapshot;
use FormLogic\Helpers\IpResolver;
use FormLogic\Support\AfterResponse;
use FormLogic\Support\CsvEncodingRefused;
use FormLogic\Support\CsvUpload;
use FormLogic\Support\SqlErrorText;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use PDO;

class ResponseController
{
    use JsonResponseTrait;

    // Hard ceiling on the serialized answers of a single submission, so an
    // unauthenticated client can't write arbitrarily large blobs into the per-form
    // SQLite store (disk-exhaustion DoS). Generous for any real form.
    private const MAX_ANSWER_BYTES = 2_000_000; // ~2 MB

    private ResponseService $responseService;
    private FormService $formService;
    private SQLiteConnection $sqlite;
    private IpResolver $ipResolver;
    private LoggerInterface $logger;
    private ?AuditService $auditService;
    private ?EmailService $emailService;
    private ?AppService $appService;
    // Idempotency ledger connection for the classic public submission endpoint (create()). Nullable
    // so a caller that can't supply a MySQLConnection (e.g. a narrow unit test) still gets a working
    // controller — the idempotency ledger (SubmissionIdempotencyService) fails open when null.
    private ?PDO $mysql;

    public function __construct(ResponseService $responseService, FormService $formService, SQLiteConnection $sqlite, ?LoggerInterface $logger = null, ?AuditService $auditService = null, ?EmailService $emailService = null, ?AppService $appService = null, ?MySQLConnection $mysql = null)
    {
        $this->responseService = $responseService;
        $this->formService = $formService;
        $this->sqlite = $sqlite;
        $this->ipResolver = IpResolver::fromEnvironment();
        $this->logger = $logger ?? new NullLogger();
        $this->auditService = $auditService;
        $this->emailService = $emailService;
        $this->appService = $appService;
        $this->mysql = $mysql?->getConnection();
    }

    // ── E2EE Private Forms (docs/E2EE_PRIVATE_FORMS_PLAN.md §6/§8/§9.2) ─────────

    /** Lazily built from the controller's own connections (no DI churn). */
    private ?FormEncryptionService $formEncryptionService = null;

    private function formEncryption(): ?FormEncryptionService
    {
        if ($this->mysql === null) {
            return null;
        }
        return $this->formEncryptionService ??= new FormEncryptionService($this->mysql, $this->sqlite);
    }

    /**
     * Private-form dispatch check. When the controller has no MySQL connection
     * (narrow unit tests) this reports false — ResponseService carries its own
     * always-on §9.2 gates, so a private form still cannot take the plaintext
     * pipeline; it would be refused one layer down instead of dispatched.
     */
    private function isPrivateForm(string $formId): bool
    {
        $enc = $this->formEncryption();
        return $enc !== null && $enc->isPrivate($formId);
    }

    /** Map the §9.2 typed refusal onto the canonical error shape. */
    private function privateFormError(Response $response, PrivateFormEncryptedException $e): Response
    {
        return $this->jsonError($response, $e->getMessage(), 400, PrivateFormEncryptedException::ERROR_CODE);
    }

    /** Enable-race gate: true while the form's encryption row is mid-transition. */
    private function isEncryptionEnabling(string $formId): bool
    {
        $enc = $this->formEncryption();
        return $enc !== null && $enc->encryptionState($formId) === 'enabling';
    }

    /**
     * Send a best-effort "new response" email to the form's configured
     * notification address when the Notifications tab has it enabled. Never
     * throws — a notification failure must not affect the submission, and the
     * visitor doesn't wait for the mail server: it goes after their answer.
     */
    private function maybeNotifyNewResponse(array $form): void
    {
        if ($this->emailService === null) {
            return;
        }
        $notifications = $form['settings']['notifications'] ?? [];
        if (empty($notifications['emailNotifications']) || empty($notifications['notificationEmail'])) {
            return;
        }
        AfterResponse::run(function () use ($form, $notifications): void {
            try {
                $to = (string) $notifications['notificationEmail'];
                $rawTitle = (string) ($form['title'] ?? 'your form');
                $title = htmlspecialchars($rawTitle, ENT_QUOTES); // for the HTML body only
                $formId = (string) ($form['id'] ?? '');
                $html = "<p>You've received a new response on <strong>{$title}</strong>.</p>"
                    . "<p>Sign in to FormLogic to view it in the form's responses.</p>"
                    . ($formId !== '' ? "<p style=\"color:#888;font-size:12px\">Form ID: {$formId}</p>" : '');
                // Subject is plaintext (EmailService strips CR/LF) — use the raw title so HTML entities
                // don't show literally (e.g. "Tom &amp; Jerry").
                // Within the per-account and per-address limits on mail to an address a user chose.
                $this->emailService->sendResponseNotification($this->mysql, $form, $to, "New response: {$rawTitle}", $html);
            } catch (\Throwable $e) {
                $this->logger->warning('New-response notification failed', ['error' => $e->getMessage()]);
            }
        });
    }

    /**
     * Check if the current user owns the form
     * Returns the form if authorized, null otherwise
     */
    private function authorizeFormAccess(Request $request, string $formId): ?array
    {
        $form = $this->formService->getForm($formId);
        if (!$form) {
            return null;
        }

        $userId = $request->getAttribute('userId');

        // If no user is authenticated, deny access
        if (!$userId) {
            return null;
        }

        // Check ownership
        if ($form['userId'] !== $userId) {
            return null;
        }

        return $form;
    }

    /**
     * Resolve linked_record fields into human-readable display labels for the owner-scoped
     * responses view. Injects `_resolved[fieldId] = {id, display}` (or an array for multi-link)
     * so the UI can show the referenced record's name instead of a raw UUID / "[linked record]".
     *
     * Owner-scoped: the target form must belong to the SAME user (a cross-tenant guard in case a
     * field's targetFormId was tampered) — no app RBAC applies here since the owner sees all their
     * own data. Records are batch-loaded per target form to avoid an N+1.
     *
     * @param array<int,array<string,mixed>> $responses
     * @param array<string,mixed> $form
     * @return array<int,array<string,mixed>>
     */
    private function resolveLinkedRecords(array $responses, array $form, string $userId): array
    {
        $linkedFields = [];
        foreach ($form['fields'] ?? [] as $field) {
            if (($field['type'] ?? '') === 'linked_record' && !empty($field['properties']['targetFormId'])) {
                $linkedFields[] = $field;
            }
        }
        if (empty($linkedFields) || empty($responses)) {
            return $responses;
        }

        // Collect referenced response ids, grouped by target form.
        // A native foreign key can be an integer. Keep the string ID as the
        // value because PHP converts numeric array keys back to integers.
        $refsByForm = []; // targetFormId => [responseId => string responseId]
        foreach ($responses as $resp) {
            $answers = $resp['answers'] ?? [];
            foreach ($linkedFields as $field) {
                $targetFormId = $field['properties']['targetFormId'];
                $val = $answers[$field['id']] ?? null;
                if ($val === null || $val === '') {
                    continue;
                }
                foreach ((array) $val as $id) {
                    if ((is_string($id) && $id !== '') || is_int($id)) {
                        $refsByForm[$targetFormId][$id] = (string) $id;
                    }
                }
            }
        }

        // Match-based FORWARD resolution (single-record detail only, to keep list
        // payloads cheap — parity with the app runtime's resolver): a linked_record
        // field with properties.matchField whose stored answer is EMPTY — flow-/
        // logic-written rows never set the picker value — resolves its target by the
        // shared join key (e.g. a transcript turn's call_id → its Call), so the child
        // record links back to its parent. Newest match wins; the synthesized target
        // goes into _resolved only, the stored answer stays empty.
        $matchResolved = []; // respIndex => fieldId => targetResponseId
        if (count($responses) === 1) {
            foreach ($responses as $ri => $resp) {
                $answers = $resp['answers'] ?? [];
                foreach ($linkedFields as $field) {
                    $props = $field['properties'] ?? [];
                    $targetFormId = (string) $props['targetFormId'];
                    $matchField = $props['matchField'] ?? null;
                    if (!is_string($matchField) || $matchField === '') {
                        continue;
                    }
                    $existing = $answers[$field['id']] ?? null;
                    if ($existing !== null && $existing !== '' && $existing !== []) {
                        continue;
                    }
                    $key = $answers[$matchField] ?? null;
                    if (!is_scalar($key)) {
                        continue;
                    }
                    $key = trim((string) $key);
                    if ($key === '') {
                        continue;
                    }
                    // Cross-tenant guard BEFORE the lookup — never query a foreign form.
                    $targetForm = $this->formService->getForm($targetFormId);
                    if (!$targetForm || ($targetForm['userId'] ?? null) !== $userId) {
                        continue;
                    }
                    $tmf = $props['targetMatchField'] ?? null;
                    $tmf = is_string($tmf) && $tmf !== '' ? $tmf : $matchField;
                    $matches = $this->responseService->getFormResponses($targetFormId, ['answersEq' => [$tmf => $key], 'limit' => 1]);
                    $mid = $matches[0]['id'] ?? null;
                    if (!is_string($mid) || $mid === '') {
                        continue;
                    }
                    $matchResolved[$ri][$field['id']] = $mid;
                    $refsByForm[$targetFormId][$mid] = $mid; // label loads through the normal batch
                }
            }
        }

        // Batch-load + build a display string per referenced record.
        $displayCache = []; // fieldId => responseId => ['id' => .., 'display' => ..]
        foreach ($refsByForm as $targetFormId => $idMap) {
            $targetForm = $this->formService->getForm($targetFormId);
            // Cross-tenant guard: never resolve a form the requester doesn't own.
            if (!$targetForm || ($targetForm['userId'] ?? null) !== $userId) {
                continue;
            }

            $targetResponses = $this->responseService->getResponsesByIds($targetFormId, array_values($idMap));
            // Two fields can link to one form and name its records by other answers of theirs.
            foreach ($linkedFields as $field) {
                if ($field['properties']['targetFormId'] !== $targetFormId) {
                    continue;
                }
                $displayFieldIds = $field['properties']['displayFieldIds'] ?? [];
                foreach ($targetResponses as $tr) {
                    $answers = $tr['answers'] ?? [];
                    $parts = [];
                    if (!empty($displayFieldIds)) {
                        foreach ($displayFieldIds as $dfid) {
                            $v = $answers[$dfid] ?? null;
                            if ($v !== null && $v !== '') {
                                $parts[] = is_array($v) ? implode(', ', $v) : (string) $v;
                            }
                        }
                    } else {
                        // No display fields configured — derive a smart label (prefers name fields,
                        // first+last concat, etc.), falling back to the first text field.
                        $guess = \FormLogic\Helpers\RecordLabel::guess($targetForm['fields'], $answers);
                        if ($guess !== null && $guess !== '') {
                            $parts[] = $guess;
                        }
                    }
                    $displayCache[$field['id']][$tr['id']] = [
                        'id' => $tr['id'],
                        'display' => implode(' - ', $parts) ?: ('Record ' . substr($tr['id'], 0, 8)),
                    ];
                }
            }
        }

        // Inject _resolved into each response.
        foreach ($responses as $ri => &$resp) {
            $answers = $resp['answers'] ?? [];
            $resolved = [];
            foreach ($linkedFields as $field) {
                $targetFormId = $field['properties']['targetFormId'];
                $val = $answers[$field['id']] ?? null;
                // Empty answer resolved through the match join (detail view only, above).
                if (($val === null || $val === '' || $val === []) && isset($matchResolved[$ri][$field['id']])) {
                    $val = $matchResolved[$ri][$field['id']];
                }
                if ($val === null || $val === '') {
                    continue;
                }
                $miss = fn ($id) => ['id' => $id, 'display' => 'Record not found', 'targetFormId' => $targetFormId];
                if (is_array($val)) {
                    $resolved[$field['id']] = array_map(
                        fn ($id) => ($displayCache[$field['id']][$id] ?? $miss($id)) + ['targetFormId' => $targetFormId],
                        array_values(array_filter($val, 'is_scalar'))
                    );
                } else {
                    $resolved[$field['id']] = ($displayCache[$field['id']][$val] ?? $miss($val)) + ['targetFormId' => $targetFormId];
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
     * List all responses for a form
     * GET /api/forms/{formId}/responses
     */
    public function index(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form to view responses
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        $queryParams = $request->getQueryParams();
        // Server-side answer-equality filters (audit AOK-FLOW-001):
        // ?answers.<fieldId>=<value>, ANDed. PHP parses '.' in query keys
        // to '_', so both spellings arrive here.
        $answersEq = [];
        $answersGte = [];
        $answersLte = [];
        foreach ($queryParams as $qk => $qv) {
            if (!is_string($qv)) {
                continue;
            }
            // ?answersGte.<fieldId> / ?answersLte.<fieldId> — range bounds
            // (flow filter ops gte/lte): filtered server-side BEFORE the limit.
            if (str_starts_with((string) $qk, 'answersGte.') || str_starts_with((string) $qk, 'answersGte_')) {
                $answersGte[substr((string) $qk, 11)] = $qv;
            } elseif (str_starts_with((string) $qk, 'answersLte.') || str_starts_with((string) $qk, 'answersLte_')) {
                $answersLte[substr((string) $qk, 11)] = $qv;
            } elseif (str_starts_with((string) $qk, 'answers.') || str_starts_with((string) $qk, 'answers_')) {
                $answersEq[substr((string) $qk, 8)] = $qv;
            }
        }
        $options = [
            'status' => $queryParams['status'] ?? null,
            'from' => $queryParams['from'] ?? null,
            'to' => $queryParams['to'] ?? null,
            'answersEq' => $answersEq,
            'answersGte' => $answersGte,
            'answersLte' => $answersLte,
            'limit' => max(1, min((int)($queryParams['limit'] ?? 100), 1000)),
            'offset' => max(0, (int)($queryParams['offset'] ?? 0)),
        ];
        // Server-side column sorting (?sort=<fieldKey|submittedAt|status>&dir=asc|desc) —
        // owner-API parity with the app-scoped list; validated in buildResponsesOrderBy.
        if (is_string($queryParams['sort'] ?? null) && $queryParams['sort'] !== '') {
            $options['sort'] = (string) $queryParams['sort'];
            $options['sortDir'] = (string) ($queryParams['dir'] ?? 'desc');
        }

        try {
            $responses = $this->responseService->getFormResponses($formId, $options);
            $responses = $this->resolveLinkedRecords($responses, $form, $form['userId']);
        } catch (PrivateFormEncryptedException $e) {
            // §9.2: answer filters / answer-field sorting on a private form. Plain
            // listing (no content params) is allowed and never reaches here.
            return $this->privateFormError($response, $e);
        } catch (ResponseListRefused $e) {
            return $this->listRefused($response, $e);
        }

        return $this->jsonResponse($response, [
            'responses' => $responses,
            'count' => count($responses),
        ]);
    }

    /**
     * A form kept in an app's table was asked for a list that table cannot give (a filter it has
     * no column for, rows past where it is read by offset): the reason, never other rows.
     */
    private function listRefused(Response $response, ResponseListRefused $e): Response
    {
        return $this->jsonError($response, $e->getMessage(), 400, $e->errorCode);
    }

    /**
     * Get a single response
     * GET /api/forms/{formId}/responses/{id}
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];
        $responseId = $args['id'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        $formResponse = $this->responseService->getResponse($formId, $responseId);

        if (!$formResponse) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Response not found',
            ], 404);
        }

        $resolved = $this->resolveLinkedRecords([$formResponse], $form, $form['userId']);
        $formResponse = $resolved[0];

        return $this->jsonResponse($response, ['response' => $formResponse]);
    }

    /**
     * Submit a new response (public endpoint)
     * POST /api/forms/{formId}/responses
     *
     * Idempotency (additive, opt-in): mirrors AppPublicController::processSubmission's design —
     * reserve the client's idempotencyKey BEFORE doing any work, complete it on success, release it
     * on failure. See form_submission_idempotency (MySQLConnection::runMigrations) and the
     * idempotency* helpers below, which are a deliberate hand-kept duplicate of
     * AppPublicController's app_submission_idempotency pattern, scoped by form_id only (a standalone
     * form has no app_id). A request that omits idempotencyKey takes the exact same path as before
     * this feature existed — see runCreatePipeline(), extracted byte-for-byte from the prior body of
     * this method.
     */
    public function create(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Enable-race gate (§9.1): while the form is mid-enable, EVERY submission
        // shape (plaintext or envelope) fails closed with the same 409.
        if ($this->isEncryptionEnabling($formId)) {
            return $this->jsonError($response, 'Encryption is being enabled for this form — retry in a moment.', 409, EncryptionEnablingException::ERROR_CODE);
        }

        // E2EE dispatch (plan §6): the private branch is taken at the VERY TOP —
        // before sanitizeAnswers/normalizeAnswers or any other plaintext-shaped code
        // can touch the body. A plaintext-answers write to a private form is
        // rejected without ever entering the legacy pipeline.
        if ($this->isPrivateForm($formId)) {
            return $this->createPrivate($request, $response, $formId);
        }

        $data = $request->getParsedBody();

        $key = (is_array($data) && isset($data['idempotencyKey']) && is_string($data['idempotencyKey']) && $data['idempotencyKey'] !== '')
            ? $data['idempotencyKey'] : null;

        // No key: run the pipeline directly — no idempotency guarantees, and no behavior change
        // from before idempotency support existed.
        if ($key === null) {
            return $this->pipelineAnswer($response, $this->runCreatePipeline($request, $formId, $data));
        }

        // Reserve the key BEFORE any work, using the table's UNIQUE(form_id, idempotency_key)
        // constraint as the atomic gate (closes the check-then-act race). The hash is over the RAW
        // client answers so an exact replay matches and a reused key with a different body is a
        // conflict. Classic public submissions are almost always anonymous; userId is best-effort
        // metadata only (this route carries no auth middleware).
        $userId = $request->getAttribute('userId');
        $userId = (is_string($userId) && $userId !== '') ? $userId : null;
        $answersForHash = (is_array($data) && isset($data['answers'])) ? $data['answers'] : [];
        $payloadHash = hash('sha256', (string) json_encode($answersForHash));

        $scope = ['form_id' => $formId];
        $reserved = $this->idem()->reserve('form_submission_idempotency', $scope, $userId, $key, $payloadHash);
        if ($reserved['state'] === 'existing') {
            // A row already exists for this (form, key).
            if (($reserved['payload_hash'] ?? '') !== $payloadHash) {
                return $this->jsonResponse($response, ['error' => true, 'conflict' => true,
                    'message' => 'This idempotency key was already used with a different submission.'], 409);
            }
            if (is_string($reserved['response_id'] ?? null) && $reserved['response_id'] !== '') {
                // Completed replay — return the original response, create nothing new.
                return $this->jsonResponse($response, ['response' => ['id' => $reserved['response_id']], 'idempotent' => true], 200);
            }
            if (($reserved['status'] ?? '') === \FormLogic\Services\SubmissionIdempotencyService::SCRIPT_RAN) {
                return $this->jsonResponse($response, ['error' => true, 'scriptRan' => true,
                    'message' => \FormLogic\Services\SubmissionIdempotencyService::SCRIPT_RAN_MESSAGE], 409);
            }
            // Same payload, reservation still 'pending'. A YOUNG row means a concurrent submit is
            // genuinely in flight — ask the caller to retry. A STALE row is an ABANDONED reservation
            // (the owning request died between reserve and complete/release); the service retakes it
            // atomically and hands US a fresh lease when we win.
            $newLease = $this->idem()->takeOver('form_submission_idempotency', $scope, $userId, $key, $payloadHash);
            if ($newLease === null) {
                return $this->jsonResponse($response, ['error' => true, 'processing' => true,
                    'message' => 'This submission is already being processed. Please retry in a moment.'], 409);
            }
            $reserved = ['state' => 'owner', 'lease' => $newLease];
        }
        // 'owner' (we won the reservation) or 'unavailable' (the ledger write failed for a
        // non-duplicate reason, or no MySQL connection is available) — fail OPEN and submit without
        // idempotency rather than reject a real submission.
        $ownsReservation = ($reserved['state'] === 'owner');
        $lease = $ownsReservation ? $reserved['lease'] : '';

        try {
            $result = $this->runCreatePipeline($request, $formId, $data);
        } catch (\Throwable $e) {
            // Nothing was stored: held, the reservation refused every retry for ten minutes.
            if ($ownsReservation) {
                $this->idem()->release('form_submission_idempotency', $scope, $key, $lease);
            }
            throw $e;
        }

        if ($ownsReservation) {
            $respId = ($result['status'] === 201) ? ($result['payload']['response']['id'] ?? null) : null;
            if (is_string($respId) && $respId !== '') {
                $this->idem()->complete('form_submission_idempotency', $scope, $key, $lease, $respId);
            } elseif (($result['payload']['scriptRan'] ?? false) === true) {
                $this->idem()->holdAfterScript('form_submission_idempotency', $scope, $key, $lease);
            } else {
                // Validation / quota / rejection / error: release the reservation so a legitimate
                // retry of a genuinely-failed submit isn't poisoned by a stale 'pending' row.
                $this->idem()->release('form_submission_idempotency', $scope, $key, $lease);
            }
        }
        return $this->pipelineAnswer($response, $result);
    }

    /** @param array{status:int, payload:array<string,mixed>} $result */
    private function pipelineAnswer(Response $response, array $result): Response
    {
        $answer = $this->jsonResponse($response, $result['payload'], $result['status']);
        return $result['status'] === 503 ? $answer->withHeader('Retry-After', '2') : $answer;
    }

    /**
     * E2EE private-form submission (plan §6/§8): the RAW body is parsed with the
     * duplicate-key-aware EnvelopeValidator; the only accepted request shape is
     * {envelope, idempotencyKey?}; the envelope is validated STRUCTURALLY (no
     * decryption) against the form's currently-acceptable manifest tuples and
     * stored verbatim. Publication/closed/quota/rate-limit posture matches the
     * plaintext pipeline; sanitation, calculated fields, the onSubmit script,
     * webhooks, flow events and file commits are all skipped — none of them can
     * see plaintext, so none of them run.
     */
    private function createPrivate(Request $request, Response $response, string $formId): Response
    {
        $enc = $this->formEncryption();
        if ($enc === null) {
            // Unreachable through routing (isPrivateForm() gated the dispatch), but
            // fail closed rather than fall through to the plaintext pipeline.
            return $this->jsonError($response, 'Private-form storage is unavailable.', 503, 'encryption_unavailable');
        }
        $validator = new EnvelopeValidator();
        [$body, $errCode, $errMsg] = $validator->parseRequestBody((string) $request->getBody());
        if ($body === null) {
            $status = $errCode === 'payload_too_large' ? 413 : 400;
            return $this->jsonError($response, $errMsg ?? 'Invalid request body', $status, $errCode ?? 'envelope_invalid');
        }
        foreach (array_keys($body) as $key) {
            if (!in_array($key, ['envelope', 'idempotencyKey'], true)) {
                return $this->jsonError($response, "Unexpected request key '{$key}' — private forms accept {envelope, idempotencyKey} only.", 400, 'envelope_invalid');
            }
        }
        if (!array_key_exists('envelope', $body)) {
            return $this->jsonError($response, 'envelope is required', 400, 'envelope_invalid');
        }

        // Publication + closure + quota checks — identical posture to the plaintext
        // pipeline (rate limiting rides the route middleware unchanged).
        $form = $this->formService->getForm($formId);
        if (!$form) {
            return $this->jsonError($response, 'Form not found', 404);
        }
        if ($form['status'] !== 'published') {
            return $this->jsonError($response, 'Form is not accepting responses', 403);
        }
        if ($this->appService && $this->appService->isFormInAnyApp($formId)) {
            return $this->jsonError($response, 'Form not found', 404);
        }
        $settings = $form['settings'] ?? [];
        if (!empty($settings['isClosed'])) {
            return $this->jsonError($response, (string) ($settings['closedMessage'] ?? 'This form is no longer accepting responses.'), 403);
        }

        $result = $validator->validateEnvelope($body['envelope'], $formId, $enc->acceptableManifests($formId), null);
        if (!($result['ok'] ?? false)) {
            $code = $result['code'] ?? 'envelope_invalid';
            $status = match ($code) {
                'payload_too_large' => 413,
                'key_epoch_retired' => 409,
                default => 400,
            };
            return $this->jsonError($response, $result['message'] ?? 'Invalid envelope', $status, $code);
        }
        $envelope = $result['envelope'];
        if (array_key_exists('attachments', $envelope)) {
            // P4 gate (plan §13): the claim pipeline doesn't exist yet, and the §9.1
            // preflight blocks file fields — an attachment list has nothing to bind to.
            return $this->jsonError($response, 'File attachments are not available on private forms yet.', 400, 'envelope_invalid');
        }

        $userId = $request->getAttribute('userId');
        $userId = (is_string($userId) && $userId !== '') ? $userId : null;
        $ip = $this->getClientIp($request);

        // Idempotency: the same reserve-first ledger as the plaintext path, with
        // payload_hash over the CIPHERTEXT envelope (plan §4).
        $key = (isset($body['idempotencyKey']) && is_string($body['idempotencyKey']) && $body['idempotencyKey'] !== '')
            ? $body['idempotencyKey'] : null;
        $payloadHash = hash('sha256', (string) json_encode($envelope));
        $scope = ['form_id' => $formId];
        $ownsReservation = false;
        $lease = '';
        if ($key !== null) {
            $reserved = $this->idem()->reserve('form_submission_idempotency', $scope, $userId, $key, $payloadHash);
            if ($reserved['state'] === 'existing') {
                if (($reserved['payload_hash'] ?? '') !== $payloadHash) {
                    return $this->jsonResponse($response, ['error' => true, 'conflict' => true,
                        'message' => 'This idempotency key was already used with a different submission.'], 409);
                }
                if (is_string($reserved['response_id'] ?? null) && $reserved['response_id'] !== '') {
                    return $this->jsonResponse($response, ['response' => ['id' => $reserved['response_id']], 'idempotent' => true], 200);
                }
                $newLease = $this->idem()->takeOver('form_submission_idempotency', $scope, $userId, $key, $payloadHash);
                if ($newLease === null) {
                    return $this->jsonResponse($response, ['error' => true, 'processing' => true,
                        'message' => 'This submission is already being processed. Please retry in a moment.'], 409);
                }
                $reserved = ['state' => 'owner', 'lease' => $newLease];
            }
            $ownsReservation = ($reserved['state'] === 'owner');
            $lease = $ownsReservation ? $reserved['lease'] : '';
        }

        try {
            // Atomic quota enforcement — same lock discipline as the plaintext path
            // (row COUNTS are non-content and stay server-side, plan §9.2).
            $quotaLock = null;
            if (!empty($settings['quotaLimit'])) {
                $quotaLock = $this->responseService->acquireFormLock($formId);
                if ($quotaLock === null) {
                    if ($ownsReservation && $key !== null) {
                        $this->idem()->release('form_submission_idempotency', $scope, $key, $lease);
                    }
                    return $this->jsonResponse($response, ['error' => true, 'retryable' => true,
                        'message' => 'The form is busy — please retry in a moment.'], 503);
                }
                if ($this->responseService->getResponseCount($formId) >= (int) $settings['quotaLimit']) {
                    $this->responseService->releaseFormLock($quotaLock);
                    if ($ownsReservation && $key !== null) {
                        $this->idem()->release('form_submission_idempotency', $scope, $key, $lease);
                    }
                    return $this->jsonError($response, (string) ($settings['closedMessage'] ?? 'This form has reached its maximum number of responses.'), 403);
                }
            }
            try {
                $created = $this->responseService->createEncryptedResponse($formId, $envelope, $userId, $ip);
            } finally {
                $this->responseService->releaseFormLock($quotaLock);
            }
        } catch (DuplicateResponseIdException $e) {
            if ($ownsReservation && $key !== null) {
                $this->idem()->release('form_submission_idempotency', $scope, $key, $lease);
            }
            return $this->jsonError($response, $e->getMessage(), 409, DuplicateResponseIdException::ERROR_CODE);
        } catch (\Throwable $e) {
            if ($ownsReservation && $key !== null) {
                $this->idem()->release('form_submission_idempotency', $scope, $key, $lease);
            }
            $this->logger->error('Encrypted response creation error', ['formId' => $formId, 'exception' => $e->getMessage()]);
            return $this->jsonError($response, 'An unexpected error occurred', 500);
        }

        if ($ownsReservation && $key !== null) {
            $this->idem()->complete('form_submission_idempotency', $scope, $key, $lease, $created['id']);
        }
        $this->audit($request, 'response.create', 'response', $created['id'], ['formId' => $formId, 'stored' => true, 'private' => true]);
        return $this->jsonResponse($response, ['response' => $created], 201);
    }

    /**
     * E2EE private-form update (plan §6): {envelope, expectedRev} only; the swap is
     * ONE atomic conditional UPDATE gated on the stored envelope's current rev —
     * never read-then-write. The PATCH-merge plaintext path is bypassed entirely.
     */
    private function updatePrivate(Request $request, Response $response, string $formId, string $responseId): Response
    {
        $enc = $this->formEncryption();
        if ($enc === null) {
            return $this->jsonError($response, 'Private-form storage is unavailable.', 503, 'encryption_unavailable');
        }
        $validator = new EnvelopeValidator();
        [$body, $errCode, $errMsg] = $validator->parseRequestBody((string) $request->getBody());
        if ($body === null) {
            $status = $errCode === 'payload_too_large' ? 413 : 400;
            return $this->jsonError($response, $errMsg ?? 'Invalid request body', $status, $errCode ?? 'envelope_invalid');
        }
        foreach (array_keys($body) as $key) {
            if (!in_array($key, ['envelope', 'expectedRev', 'idempotencyKey'], true)) {
                return $this->jsonError($response, "Unexpected request key '{$key}' — private-form updates accept {envelope, expectedRev} only.", 400, 'envelope_invalid');
            }
        }
        if (!array_key_exists('envelope', $body)) {
            return $this->jsonError($response, 'envelope is required', 400, 'envelope_invalid');
        }
        $expectedRev = $body['expectedRev'] ?? null;
        if (!is_int($expectedRev) || $expectedRev < 1) {
            return $this->jsonError($response, 'expectedRev must be a positive integer', 400, 'envelope_invalid');
        }

        $result = $validator->validateEnvelope($body['envelope'], $formId, $enc->acceptableManifests($formId), $expectedRev);
        if (!($result['ok'] ?? false)) {
            $code = $result['code'] ?? 'envelope_invalid';
            $status = match ($code) {
                'payload_too_large' => 413,
                'key_epoch_retired' => 409,
                'revision_conflict' => 409,
                default => 400,
            };
            return $this->jsonError($response, $result['message'] ?? 'Invalid envelope', $status, $code);
        }
        $envelope = $result['envelope'];
        if (($envelope['recordId'] ?? null) !== $responseId) {
            return $this->jsonError($response, 'envelope recordId must match the response being updated', 400, 'envelope_invalid');
        }
        if (array_key_exists('attachments', $envelope)) {
            return $this->jsonError($response, 'File attachments are not available on private forms yet.', 400, 'envelope_invalid');
        }

        try {
            $swap = $this->responseService->updateEncryptedResponse($formId, $responseId, $envelope, $expectedRev);
        } catch (\Throwable $e) {
            $this->logger->error('Encrypted response update error', ['formId' => $formId, 'responseId' => $responseId, 'exception' => $e->getMessage()]);
            return $this->jsonError($response, 'An unexpected error occurred', 500);
        }
        if (!$swap['found']) {
            return $this->jsonError($response, 'Response not found', 404);
        }
        if (!$swap['ok']) {
            return $this->jsonError(
                $response,
                'The record changed since it was loaded — reload and re-encrypt against the current revision.',
                409,
                'revision_conflict',
                ['currentRev' => $swap['currentRev']]
            );
        }
        $this->audit($request, 'response.update', 'response', $responseId, ['formId' => $formId, 'private' => true]);
        return $this->jsonResponse($response, ['response' => ['id' => $responseId, 'rev' => $swap['currentRev']]]);
    }

    /**
     * The server-authoritative submission pipeline for the classic public endpoint (validation,
     * quota, persistence, onSubmit script) — independent of idempotency. This is the body that used
     * to live directly in create() before idempotency support was added, extracted verbatim (not
     * rewritten) so the no-idempotencyKey path is unaffected: same checks, same order, same
     * exception handling, same status codes and payload shapes.
     *
     * @param mixed $data
     * @return array{status:int, payload:array<string,mixed>}
     */
    private function runCreatePipeline(Request $request, string $formId, $data): array
    {
        // Check form exists and is published
        $form = $this->formService->getForm($formId);
        if (!$form) {
            return ['status' => 404, 'payload' => [
                'error' => true,
                'message' => 'Form not found',
            ]];
        }

        if ($form['status'] !== 'published') {
            return ['status' => 403, 'payload' => [
                'error' => true,
                'message' => 'Form is not accepting responses',
            ]];
        }

        // App-scoped forms must be submitted through the authenticated app runtime
        // (/api/app/{slug}/...), which enforces membership + the SUBMIT permission.
        // Mirror FileController::serve so the standalone public path can't bypass app
        // RBAC and poison app data anonymously.
        if ($this->appService && $this->appService->isFormInAnyApp($formId)) {
            return ['status' => 404, 'payload' => [
                'error' => true,
                'message' => 'Form not found',
            ]];
        }

        // Check if form is closed
        $settings = $form['settings'] ?? [];
        if (!empty($settings['isClosed'])) {
            $closedMessage = $settings['closedMessage'] ?? 'This form is no longer accepting responses.';
            return ['status' => 403, 'payload' => ['error' => true, 'message' => $closedMessage]];
        }

        // Check quota limit
        if (!empty($settings['quotaLimit'])) {
            $responseCount = $this->responseService->getResponseCount($formId);
            if ($responseCount >= (int)$settings['quotaLimit']) {
                $closedMessage = $settings['closedMessage'] ?? 'This form has reached its maximum number of responses.';
                return ['status' => 403, 'payload' => ['error' => true, 'message' => $closedMessage]];
            }
        }

        // A flow run's write names the run (flowRunId; the workspace runner writes here as the
        // signed-in owner): only a running run of the caller's own, never an anonymous caller's.
        // The runs the record starts become its children (lineage depth ceiling).
        $callerId = $request->getAttribute('userId');
        try {
            $sourceRunId = $this->responseService->runForRecordWrite(
                is_array($data) ? ($data['flowRunId'] ?? null) : null,
                is_string($callerId) && $callerId !== '' ? $callerId : null
            );
        } catch (\InvalidArgumentException $e) {
            return ['status' => 400, 'payload' => ['error' => true, 'message' => $e->getMessage(), 'code' => 'unknown_flow_run']];
        }
        unset($data['flowRunId']);

        // Sanitize answers: strip non-input fields and unknown field IDs
        $data['answers'] = $this->sanitizeAnswers($form['fields'] ?? [], is_array($data['answers'] ?? null) ? $data['answers'] : []);
        // The fields this submitter answered: calculated ones join the record below.
        $answered = $data['answers'];

        // An answer past ResponseService::MAX_ANSWER_DEPTH or MAX_ANSWER_VALUES is refused by name
        // before anything evaluates it, as the app runtime does.
        if ($refusal = $this->responseService->answerShapeRefusal($form['fields'] ?? [], $data['answers'])) {
            return ['status' => 422, 'payload' => $refusal];
        }

        // Re-derive file URLs server-side so a submitter can't store an attacker-chosen
        // link that later renders as a clickable anchor to reviewers.
        $data['answers'] = $this->responseService->normalizeAnswers($form['fields'] ?? [], $data['answers'], $formId);

        // Recompute calculated fields server-side and merge them in so they
        // round-trip into storage/export/analytics and are available to
        // conditional-logic evaluation during validation.
        $data['answers'] = $this->responseService->applyCalculatedFields($form['fields'] ?? [], $data['answers']);
        // Attachment ownership (FILE-PRIV-001): a public submitter may only attach files
        // they uploaded (claim token / same authenticated user); the owner may attach any.
        $submitterUserId = $request->getAttribute('userId');
        $__fe = $this->responseService->validateFileAnswers($form['fields'] ?? [], $data['answers'], (string) ($form['id'] ?? ''), [
            'submitterUserId' => is_string($submitterUserId) ? $submitterUserId : null,
            'isOwner' => is_string($submitterUserId) && $submitterUserId !== '' && ($form['userId'] ?? null) === $submitterUserId,
        ]);
        if (!empty($__fe)) {
            return ['status' => 400, 'payload' => ['error' => true, 'message' => 'Validation failed', 'errors' => $__fe]];
        }

        // Hard-cap the total serialized answer size before we persist it (defends the
        // unauthenticated endpoint against disk-exhaustion via oversized answers).
        if (strlen((string) json_encode($data['answers'])) > self::MAX_ANSWER_BYTES) {
            return ['status' => 413, 'payload' => [
                'error' => true,
                'message' => 'Submission is too large.',
            ]];
        }

        // Validate answers against form fields (honors conditional visibility)
        $validationErrors = $this->validateAnswers($form['fields'] ?? [], $data['answers']);
        if (!empty($validationErrors)) {
            return ['status' => 400, 'payload' => [
                'error' => true,
                'message' => 'Validation failed',
                'errors' => $validationErrors,
            ]];
        }

        // Add request metadata — the submission's identifying trail (IP, browser,
        // referrer, browser language) shown to the form owner on the record's
        // Details panel and carried by the JSON/SQLite exports.
        $serverParams = $request->getServerParams();
        $data['ipAddress'] = $this->getClientIp($request);
        $data['userAgent'] = htmlspecialchars(substr($request->getHeaderLine('User-Agent'), 0, 500), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $data['referrer'] = substr($request->getHeaderLine('Referer'), 0, 2000); // Limit length
        $data['language'] = substr($request->getHeaderLine('Accept-Language'), 0, 120) ?: null;
        // Strip client-supplied fields that must be server-controlled…
        unset($data['submittedByUserId'], $data['status']);
        // …then re-derive the submitter identity SERVER-SIDE: when the filler is a
        // signed-in user (authOptional on this route), their account id is recorded
        // exactly like app-runtime submissions — never trusted from the body.
        $authUserId = $request->getAttribute('userId');
        if (is_string($authUserId) && $authUserId !== '') {
            $data['submittedByUserId'] = $authUserId;
        }

        // Get the script from the form (if any)
        $script = $form['logicScript'] ?? null;

        try {
            // Atomic quota enforcement: the count is checked again around the insert, under a
            // per-form lock, so concurrent submissions cannot both pass the earlier check and
            // push the stored count past quotaLimit.
            $result = $this->responseService->createResponse($formId, $data, $script, $sourceRunId, (int) ($settings['quotaLimit'] ?? 0) ?: null);

            // Handle rejection from script
            if ($result instanceof ScriptRejection) {
                $payload = [
                    'error' => true,
                    'message' => $result->message,
                    'rejected' => $result->isRejected(),
                    'code' => $result->code,
                ] + ($result->scriptActed ? ['scriptRan' => true] : []);
                // Why the script could not run goes to the form's owner (testing their own link)
                // and to nobody else submitting: it is the script's internals.
                if ($result->detail !== null && is_string($callerId) && $callerId !== '' && ($form['userId'] ?? null) === $callerId) {
                    $payload['detail'] = $result->detail;
                }
                return ['status' => $result->status, 'payload' => $payload];
            }

            // {store:false} scripts persist nothing — no links to index, no record
            // to notify about (the audit trail still records the submission event).
            $stored = ($result['stored'] ?? true) !== false;
            if ($stored) {
                // Write inverse linked_record links so "related records" lookups work
                // for standalone public submissions (the app path syncs separately).
                $this->responseService->syncResponseLinks($formId, $result['id'] ?? '', $form['fields'] ?? [], $data['answers'] ?? []);

                // Best-effort new-response notification email (form Notifications tab).
                $this->maybeNotifyNewResponse($form);
            }

            $this->audit($request, 'response.create', 'response', $result['id'] ?? '', ['formId' => $formId, 'stored' => $stored]);
            // What a script stored on the record (a score, a value it fetched) is the owner's to
            // read, not the submitter's. They get back their own answers, as they were stored.
            $isOwner = is_string($callerId) && $callerId !== '' && ($form['userId'] ?? null) === $callerId;
            return ['status' => 201, 'payload' => ['response' => $isOwner ? $result : array_intersect_key($result, array_flip([
                'id', 'status', 'stored', 'submittedAt', 'updatedAt',
            ])) + ['answers' => array_intersect_key((array) ($result['answers'] ?? []), $answered)]]];
        } catch (\FormLogic\Services\FormQuotaRefused $e) {
            // Audit FL-004/C-11: no mutex → concurrent submissions could overshoot the hard cap.
            if ($e->busy) {
                return ['status' => 503, 'payload' => ['error' => true, 'retryable' => true, 'code' => 'form_busy', 'message' => $e->getMessage()]];
            }
            return ['status' => 403, 'payload' => ['error' => true, 'message' => $settings['closedMessage'] ?? $e->getMessage()]];
        } catch (\FormLogic\Services\NotStoredAfterScript $e) {
            return ['status' => 409, 'payload' => ['error' => true, 'scriptRan' => true, 'message' => $e->getMessage()]];
        } catch (EncryptionEnablingException $e) {
            // Enable-race gate: a concurrent enable committed between the dispatch
            // check and the atomic write — fail closed with the contract shape.
            return ['status' => 409, 'payload' => [
                'error' => true,
                'message' => $e->getMessage(),
                'code' => EncryptionEnablingException::ERROR_CODE,
            ]];
        } catch (PrivateFormEncryptedException $e) {
            return ['status' => 400, 'payload' => [
                'error' => true,
                'message' => $e->getMessage(),
                'code' => PrivateFormEncryptedException::ERROR_CODE,
            ]];
        } catch (\PDOException $e) {
            // The form was deleted as this answer came in: nothing failed, there's just no form now.
            if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '23000' && $this->formService->getForm($formId) === null) {
                return ['status' => 404, 'payload' => ['error' => true, 'message' => 'This form is no longer available']];
            }
            // A PDOException is a RuntimeException, and its text is the SQL error.
            $this->logger->error('Response creation error', ['exception' => $e->getMessage()]);
            // The guard can't tell from what goes out below. Nothing was stored and no script acted
            // (that is NotStoredAfterScript), so this can go again.
            if (SqlErrorText::isBusy($e->getMessage())) {
                return ['status' => 503, 'payload' => ['error' => true, 'retryable' => true,
                    'message' => 'The server is busy. Please try again in a moment.']];
            }
            return ['status' => 500, 'payload' => [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ]];
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return ['status' => 400, 'payload' => [
                'error' => true,
                'message' => $e->getMessage(),
            ]];
        } catch (\Exception $e) {
            $this->logger->error('Response creation error', ['exception' => $e->getMessage()]);
            return ['status' => 500, 'payload' => [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ]];
        } catch (\Throwable $e) {
            // \Throwable (not just \Exception): an \Error (TypeError, DivisionByZeroError, etc.)
            // escaping here would propagate past create()'s call site, which has no try/catch of its
            // own — skipping the ledger complete()/release() call entirely and
            // stranding a 'pending' row in form_submission_idempotency for up to 600s (every retry
            // in that window gets 409 "processing" even though nothing ever actually succeeded).
            // AppPublicController::runSubmissionPipeline guards against exactly this for the
            // app-runtime path; mirror it here so this path fails the SAME way (a clean 500 that
            // still releases the reservation) instead of leaking the reservation.
            $this->logger->error('Response creation error', ['exception' => $e->getMessage()]);
            return ['status' => 500, 'payload' => [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ]];
        }
    }


    /** Lazily built — the shared submission-idempotency ledger (audit FL-IDEM-001). */
    private ?SubmissionIdempotencyService $idempotencyLedger = null;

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

    /**
     * Strip answers for non-input field types and unknown field IDs.
     * Prevents clients from injecting values into calculated, statement,
     * welcome_screen, or thank_you fields, and discards any field IDs
     * that don't exist in the form definition.
     */
    private function sanitizeAnswers(array $fields, array $answers): array
    {
        if (!is_array($answers)) {
            return [];
        }

        // Build map of valid input field IDs
        $inputFieldIds = [];
        $nonInputTypes = ['calculated', 'section', 'statement', 'welcome_screen', 'thank_you', 'hidden'];
        foreach ($fields as $field) {
            $id = $field['id'] ?? null;
            if (!$id) {
                continue;
            }
            $type = $field['type'] ?? 'short_text';
            if (!in_array($type, $nonInputTypes, true)) {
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
     * Re-derive each file_upload item's `url` from trusted parts (form id + file id +
     * filename). The client uploads via /upload (which returns the canonical url), but
     * the submission could carry a tampered `url`; rebuilding it here ensures reviewers
     * only ever see links that point at this form's own file-serving route — never an
     * attacker-supplied phishing or `javascript:` link.
     */
    // normalizeAnswers moved to ResponseService (shared across all write paths).

    /**
     * Validate answers against form field definitions
     *
     * @param array $fields Form field definitions
     * @param array $answers Submitted answers
     * @return array Validation errors (empty if valid)
     */
    private function validateAnswers(array $fields, array $answers): array
    {
        $errors = [];

        // Resolve conditional visibility from the submitted answers so we don't
        // enforce required (or type validation) on fields the user couldn't see.
        $visibility = $this->responseService->computeFieldVisibility($fields, $answers);

        // Check required fields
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

            // Skip fields hidden by conditional logic — they can't be filled in,
            // so requiring them would be an unrecoverable dead-end.
            // A field hidden by conditional logic cannot be REQUIRED (it can't be
            // filled in), but an answer that arrives for it anyway is still
            // type-checked: skipping the field entirely let a submitter store an
            // arbitrary shape — an attacker-chosen `url` on a file answer, rendered
            // to reviewers as a link — behind any hide/show rule they controlled.
            $fieldVis = $visibility[$fieldId] ?? ['visible' => true, 'required' => (bool)($field['required'] ?? false)];
            $isRequired = $fieldVis['visible'] && $fieldVis['required'];

            $value = $answers[$fieldId] ?? null;

            // Check required fields
            if ($isRequired && $this->isEmpty($value)) {
                $errors[$fieldId] = 'This field is required';
                continue;
            }

            // Skip further validation if empty and not required
            if ($this->isEmpty($value)) {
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
     * Check if a value is considered empty
     */
    private function isEmpty($value): bool
    {
        if ($value === null || $value === '' || $value === []) {
            return true;
        }
        if (is_string($value) && trim($value) === '') {
            return true;
        }
        return false;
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
        $scalarTypes = ['short_text', 'long_text', 'email', 'url', 'number', 'phone', 'date', 'datetime', 'time'];
        if (in_array($type, $scalarTypes, true)) {
            if (!is_scalar($value)) {
                return 'Invalid value';
            }
            // Cap scalar size before the per-type validators run, so a giant value
            // can't bloat per-form SQLite storage or feed ReDoS into the regex checks
            // below. (short_text/long_text apply tighter caps further down.)
            if (strlen((string) $value) > 100000) {
                return 'Value is too long';
            }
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
                // A legitimate number is never thousands of digits long.
                if (strlen((string) $value) > 64) {
                    return 'Number is too long';
                }
                break;

            case 'phone':
                // Accept E.164 format (+[1-9]...) or legacy loose format (must contain at least 6 digits)
                if (!is_string($value)) {
                    return 'Invalid phone number format';
                }
                if (!preg_match('/^\+[1-9]\d{6,14}$/', $value) &&
                    !preg_match('/^[\d\s\-\+\(\)\.]+$/', $value)) {
                    return 'Invalid phone number format';
                }
                // Require at least 6 actual digits in loose format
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
                // Basic date/time validation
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
                // Validate against allowed options
                $properties = $field['properties'] ?? [];
                $options = $properties['options'] ?? [];
                $allowedValues = array_column($options, 'value');
                if (!in_array($value, $allowedValues, true)) {
                    return 'Invalid selection';
                }
                break;

            case 'checkboxes':
                // For checkboxes, value should be an array
                if (!is_array($value)) {
                    return 'Invalid selection format';
                }
                $properties = $field['properties'] ?? [];
                $options = $properties['options'] ?? [];
                $allowedValues = array_column($options, 'value');
                // Limit array size to number of available options (prevent payload bloat)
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
                // Enforce reasonable length limits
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
                // Limit file count to prevent payload bloat
                $maxFiles = $field['properties']['maxFiles'] ?? 20;
                if (count($value) > $maxFiles) {
                    return "Maximum of {$maxFiles} files allowed";
                }
                foreach ($value as $item) {
                    if (!is_array($item) || !isset($item['id']) || !isset($item['originalFilename'])) {
                        return 'Invalid file metadata';
                    }
                    // Bound the filename so a client can't smuggle a multi-megabyte
                    // string into storage via file metadata.
                    if (!is_string($item['originalFilename']) || mb_strlen($item['originalFilename']) > 255) {
                        return 'Invalid file name';
                    }
                }
                break;
        }

        return null;
    }

    /**
     * Get client IP address from request securely.
     *
     * Uses IpResolver which only trusts X-Forwarded-For headers when the
     * request comes from a configured trusted proxy. This prevents IP spoofing
     * attacks where attackers send fake X-Forwarded-For headers.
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
     * Update a response (status, answers, etc.)
     * PUT /api/forms/{formId}/responses/{id}
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];
        $responseId = $args['id'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        // Enable-race gate (§9.1): mid-enable updates fail closed (envelope AND
        // plaintext shapes) with the same 409.
        if ($this->isEncryptionEnabling($formId)) {
            return $this->jsonError($response, 'Encryption is being enabled for this form — retry in a moment.', 409, EncryptionEnablingException::ERROR_CODE);
        }

        // E2EE dispatch (plan §6): private-form updates are envelope CAS swaps —
        // taken BEFORE the sanitize/normalize/calculated plaintext handling below.
        if ($this->isPrivateForm($formId)) {
            return $this->updatePrivate($request, $response, $formId, $responseId);
        }

        // Normalize: an empty/non-JSON body parses to null, which would raise an
        // uncaught \TypeError (HTTP 500) when passed to the array-typed service.
        $data = $request->getParsedBody() ?? [];
        if (isset($data['answers']) && !ResponseService::isAnswersObject($data['answers'])) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Answers must be an object'], 422);
        }

        // Drop calculated/unknown-field answers so they can't be tampered on update,
        // then re-derive calculated fields — otherwise editing any answer would
        // permanently wipe every stored calculated value (create recomputes; the
        // update path previously stripped without recomputing).
        if (isset($data['answers'])) {
            $data['answers'] = $this->sanitizeAnswers($form['fields'] ?? [], $data['answers']);
            $data['answers'] = $this->responseService->normalizeAnswers($form['fields'] ?? [], $data['answers'], $formId);
            $data['answers'] = $this->responseService->applyCalculatedFields(
                $form['fields'] ?? [],
                $data['answers'],
                $this->responseService->getResponse($formId, $responseId)['answers'] ?? []
            );
            // Owner-authenticated update (authorizeFormAccess above): existing attachments
            // on THIS response stay valid; the owner may attach any of the form's files.
            $__fe = $this->responseService->validateFileAnswers($form['fields'] ?? [], $data['answers'], (string) ($form['id'] ?? ''), [
                'submitterUserId' => $request->getAttribute('userId'),
                'isOwner' => true,
                'existingResponseId' => $responseId,
            ]);
            if (!empty($__fe)) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'Validation failed', 'errors' => $__fe], 400);
            }
            if ($this->responseService->answersTooLarge($data['answers'])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'Submission is too large.'], 413);
            }
        }

        try {
            $formResponse = $this->responseService->updateResponse($formId, $responseId, $data);

            if (!$formResponse) {
                return $this->jsonResponse($response, [
                    'error' => true,
                    'message' => 'Response not found',
                ], 404);
            }

            // Re-sync inverse linked_record links if answers changed.
            if (isset($data['answers'])) {
                $this->responseService->syncResponseLinks($formId, $responseId, $form['fields'] ?? [], $data['answers']);
            }

            return $this->jsonResponse($response, ['response' => $formResponse]);
        } catch (EncryptionEnablingException $e) {
            return $this->jsonError($response, $e->getMessage(), 409, EncryptionEnablingException::ERROR_CODE);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            $this->logger->error('Response update error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ], 500);
        }
    }

    /**
     * Delete a response
     * DELETE /api/forms/{formId}/responses/{id}
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];
        $responseId = $args['id'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        $deleted = $this->responseService->deleteResponse($formId, $responseId);

        if (!$deleted) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Response not found',
            ], 404);
        }

        $this->audit($request, 'response.delete', 'response', $responseId, ['formId' => $formId]);

        return $this->jsonResponse($response, [
            'success' => true,
            'message' => 'Response deleted successfully',
        ]);
    }

    /**
     * Owner-scoped linked-record lookup: fetch selectable records from a target form for a
     * linked_record field, WITHOUT an app context. Powers linked records on standalone / pack forms
     * (e.g. a form installed by a pack but not placed in an app, which previously showed
     * "available in published apps only"). Safe: it only ever returns the caller's OWN data — the
     * caller must own BOTH the source and target forms, and the source form must actually declare a
     * linked_record pointing at the target.
     *
     * GET /api/forms/{formId}/lookup?targetFormId=&q=&displayFieldIds=&searchFieldIds=&ids=&limit=&offset=
     */
    public function lookupOwnedRecords(Request $request, Response $response, array $args): Response
    {
        $userId = $request->getAttribute('userId');
        if (!$userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Authentication required'], 401);
        }

        $formId = $args['formId'] ?? '';
        $q = $request->getQueryParams();
        foreach (['targetFormId', 'displayFieldIds', 'searchFieldIds', 'q', 'ids'] as $name) {
            if (isset($q[$name]) && !is_string($q[$name])) {
                return $this->jsonResponse($response, ['error' => true, 'message' => "`$name` is one value"], 400);
            }
        }
        $targetFormId = $q['targetFormId'] ?? '';
        if ($targetFormId === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'targetFormId is required'], 400);
        }

        // Ownership: the caller must own BOTH forms (no cross-tenant access).
        $sourceForm = $this->formService->getForm($formId);
        if (!$sourceForm || ($sourceForm['userId'] ?? null) !== $userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found'], 404);
        }
        $targetForm = $this->formService->getForm($targetFormId);
        if (!$targetForm || ($targetForm['userId'] ?? null) !== $userId) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Target form not found'], 404);
        }

        // The source form must actually link to the target (prevents using this as a generic reader).
        $declared = false;
        foreach ($sourceForm['fields'] ?? [] as $f) {
            if (($f['type'] ?? '') === 'linked_record' && ($f['properties']['targetFormId'] ?? '') === $targetFormId) {
                $declared = true;
                break;
            }
        }
        if (!$declared) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'This form does not link to the requested form'], 403);
        }

        $displayFieldIds = !empty($q['displayFieldIds']) ? explode(',', (string)$q['displayFieldIds']) : [];
        $searchFieldIds = !empty($q['searchFieldIds']) ? explode(',', (string)$q['searchFieldIds']) : [];
        $searchQuery = (string)($q['q'] ?? '');
        $idsParam = (string)($q['ids'] ?? '');
        $limit = max(1, min((int)($q['limit'] ?? 20), 100));
        $offset = max(0, (int)($q['offset'] ?? 0));

        // Validate requested field ids belong to the target form
        $validFieldIds = array_column($targetForm['fields'] ?? [], 'id');
        if (!empty($displayFieldIds)) {
            $displayFieldIds = array_values(array_intersect($displayFieldIds, $validFieldIds));
        }
        if (!empty($searchFieldIds)) {
            $searchFieldIds = array_values(array_intersect($searchFieldIds, $validFieldIds));
        }

        // Owner sees ALL records of their own target form.
        if ($idsParam !== '') {
            $requestedIds = array_slice(array_values(array_filter(array_map('trim', explode(',', $idsParam)), fn($id) => $id !== '')), 0, 500);
            $matched = $this->responseService->getResponsesByIds($targetFormId, $requestedIds);
            $totalCount = count($matched);
        } elseif ($searchQuery !== '') {
            try {
                $result = $this->responseService->getFormResponsesSearchable($targetFormId, $searchQuery, $searchFieldIds, ['limit' => $limit, 'offset' => $offset]);
            } catch (PrivateFormEncryptedException $e) {
                // Defensive (§9.2): a private form can never be a linked-record
                // target (enable preflight), but refuse loudly if one is asked for.
                return $this->privateFormError($response, $e);
            } catch (ResponseListRefused $e) {
                return $this->listRefused($response, $e);
            }
            $matched = $result['responses'];
            $totalCount = $result['total'];
        } else {
            try {
                $matched = $this->responseService->getFormResponses($targetFormId, ['limit' => $limit, 'offset' => $offset]);
            } catch (ResponseListRefused $e) {
                return $this->listRefused($response, $e);
            }
            $totalCount = $this->responseService->getResponseCount($targetFormId, null);
        }

        $records = [];
        foreach ($matched as $resp) {
            $answers = $resp['answers'] ?? [];
            if (!empty($displayFieldIds)) {
                $displayParts = [];
                foreach ($displayFieldIds as $fid) {
                    $val = $answers[$fid] ?? null;
                    if ($val !== null && $val !== '') {
                        $displayParts[] = is_array($val) ? implode(', ', $val) : (string)$val;
                    }
                }
                $display = implode(' - ', $displayParts);
            } else {
                // Smart single-name label (name fields → first+last → any name → first text), matching
                // how linked records read elsewhere in the app.
                $display = \FormLogic\Helpers\RecordLabel::guess($targetForm['fields'] ?? [], $answers) ?? '';
            }
            $fieldData = [];
            foreach ($displayFieldIds as $fid) {
                $fieldData[$fid] = $answers[$fid] ?? null;
            }
            $records[] = [
                'id' => $resp['id'],
                'display' => $display !== '' ? $display : ('Record ' . substr((string)$resp['id'], 0, 8)),
                'fields' => $fieldData,
                'submittedAt' => $resp['submittedAt'] ?? '',
            ];
        }

        return $this->jsonResponse($response, ['records' => array_values($records), 'count' => $totalCount]);
    }

    /**
     * Owner-scoped inverse related-records (linked-records feature): the records in the
     * owner's OTHER forms that link to this response through a linked_record field. Mirrors
     * AppPublicController::getRelatedRecords but scoped by ownership (the owner owns all their
     * forms — no app/role permissions); only source forms owned by the SAME user are included.
     * GET /api/forms/{formId}/responses/{id}/related?limit=&offset=
     */
    public function getRelatedRecords(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];
        $responseId = $args['id'];
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found or access denied'], 404);
        }
        $userId = $request->getAttribute('userId');
        if ($this->mysql === null) {
            return $this->jsonResponse($response, ['related' => []]);
        }
        $targetResp = $this->responseService->getResponse($formId, $responseId);
        if (!$targetResp) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Response not found'], 404);
        }

        // One bounded pass, grouped by RELATIONSHIP (source form + field) — see
        // AppPublicController::getRelatedRecords for the rationale. No cross-group paging.
        $linkCap = 2000;
        $stmt = $this->mysql->prepare(
            "SELECT source_form_id, source_response_id, field_id FROM response_links WHERE target_form_id = :tf AND target_response_id = :tr ORDER BY source_form_id, field_id, source_response_id LIMIT :lim"
        );
        $stmt->bindValue('tf', $formId);
        $stmt->bindValue('tr', $responseId);
        $stmt->bindValue('lim', $linkCap, PDO::PARAM_INT);
        $stmt->execute();
        $links = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $groups = [];
        foreach ($links as $link) {
            $key = $link['source_form_id'] . '|' . $link['field_id'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['formId' => $link['source_form_id'], 'fieldId' => $link['field_id'], 'ids' => []];
            }
            $groups[$key]['ids'][$link['source_response_id']] = true;
        }

        $formCache = [];

        // Match-based relations (RelatedRecords::matchRelations): candidate source forms are
        // the ones sharing an app with this form — the bounded universe where a join-key
        // relationship can be declared. Ownership is enforced by the group loop below.
        $targetAnswers = is_array($targetResp['answers'] ?? null) ? $targetResp['answers'] : [];
        $cand = $this->mysql->prepare(
            "SELECT DISTINCT af2.form_id FROM app_forms af1 JOIN app_forms af2 ON af1.app_id = af2.app_id WHERE af1.form_id = :f"
        );
        $cand->bindValue('f', $formId);
        $cand->execute();
        foreach ($cand->fetchAll(PDO::FETCH_COLUMN) as $sfId) {
            $sfId = (string) $sfId;
            if (!array_key_exists($sfId, $formCache)) {
                $formCache[$sfId] = $this->formService->getForm($sfId) ?: null;
            }
            $sourceForm = $formCache[$sfId];
            if (!$sourceForm || ($sourceForm['userId'] ?? null) !== $userId) {
                continue;
            }
            RelatedRecords::mergeMatchGroups(
                $groups,
                $sourceForm,
                $sfId,
                $formId,
                $responseId,
                $targetAnswers,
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
            if (!array_key_exists($sourceFormId, $formCache)) {
                $formCache[$sourceFormId] = $this->formService->getForm($sourceFormId) ?: null;
            }
            $sourceForm = $formCache[$sourceFormId];
            // Cross-tenant guard: only forms the same owner holds.
            if (!$sourceForm || ($sourceForm['userId'] ?? null) !== $userId) { continue; }

            [$cfg, $columns] = RelatedRecords::fieldConfig($sourceForm, (string) $fieldId);
            if ($cfg['hidden']) { continue; }

            $sourceResponses = $this->responseService->getResponsesByIds($sourceFormId, array_map('strval', array_keys($g['ids'])));
            $records = RelatedRecords::buildRecords($sourceResponses, $sourceForm, $cfg['displayFieldIds'], $cfg['columnFieldIds']);
            if (empty($records)) { continue; }

            $related[$key] = [
                'key' => $key,
                'formId' => $sourceFormId,
                'displayName' => $sourceForm['title'] ?? $sourceFormId,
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

    /**
     * GET /api/dashboard/activity — owner-only counts and dates for a page of forms.
     */
    public function dashboardActivity(Request $request, Response $response): Response
    {
        $owner = $request->getAttribute('userId');
        if (!is_string($owner) || $owner === '') {
            return $this->jsonError($response, 'Sign in to view activity', 401);
        }

        $query = $request->getQueryParams();
        $ids = $query['ids'] ?? null;
        // Each form can have its own SQLite file. Bound the work and open handles per request.
        if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > 32) {
            return $this->jsonError($response, 'Supply between 1 and 32 form IDs');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || strlen($id) > 128) {
                return $this->jsonError($response, 'Invalid form ID');
            }
        }

        $activity = [];
        foreach (array_unique($ids) as $id) {
            // Same owner boundary as analytics, without loading fields or answers.
            // Missing, inaccessible and failed forms are all omitted, never counted as zero.
            try {
                if ($this->formService->ownerOf($id) !== $owner) {
                    continue;
                }
                $activity[$id] = $this->responseService->getFormActivity($id, $query['tzOffsetMinutes'] ?? null);
            } catch (\Exception $e) {
                $this->logger->warning('Could not load form activity', ['formId' => $id, 'exception' => $e->getMessage()]);
            }
        }
        return $this->jsonResponse($response, ['activity' => (object) $activity]);
    }

    /** GET /api/forms/{formId}/analytics */
    public function analytics(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        $queryParams = $request->getQueryParams();
        $options = [
            'from' => $queryParams['from'] ?? null,
            'to' => $queryParams['to'] ?? null,
            // Raw pass-through — getFormAnalytics() itself validates/clamps this
            // (numeric, -840..840, defaults to 0/UTC), so no duplicate validation here.
            'tzOffsetMinutes' => $queryParams['tzOffsetMinutes'] ?? null,
        ];

        try {
            $analytics = $this->responseService->getFormAnalytics($formId, $options);
        } catch (ResponseListRefused $e) {
            return $this->listRefused($response, $e);
        }

        return $this->jsonResponse($response, ['analytics' => $analytics]);
    }

    /**
     * How many responses hold a value for one field — powers the builder's
     * delete-field warning. GET /api/forms/{formId}/fields/{fieldId}/usage
     */
    public function fieldUsage(Request $request, Response $response, array $args): Response
    {
        $form = $this->authorizeFormAccess($request, (string) $args['formId']);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found or access denied'], 404);
        }
        $fieldId = (string) ($args['fieldId'] ?? '');
        if (preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $fieldId) !== 1) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Invalid field id'], 400);
        }
        try {
            $count = $this->responseService->countResponsesWithFieldValue((string) $args['formId'], $fieldId);
        } catch (PrivateFormEncryptedException $e) {
            return $this->privateFormError($response, $e);
        }
        return $this->jsonResponse($response, [
            'fieldId' => $fieldId,
            'responsesWithValue' => $count,
        ]);
    }

    /**
     * Permanently remove one field's data from every response (the builder's
     * "delete field AND its data" choice, invoked AFTER the structure save
     * removed the definition). POST /api/forms/{formId}/fields/{fieldId}/purge-data
     */
    public function purgeFieldData(Request $request, Response $response, array $args): Response
    {
        $form = $this->authorizeFormAccess($request, (string) $args['formId']);
        if (!$form) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Form not found or access denied'], 404);
        }
        $fieldId = (string) ($args['fieldId'] ?? '');
        if (preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $fieldId) !== 1) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Invalid field id'], 400);
        }
        // Refuse while the field still exists — the purge is the follow-up to a
        // structure save that deleted it; purging a live field would silently
        // wipe data the form still collects.
        foreach ($form['fields'] ?? [] as $f) {
            if (($f['id'] ?? '') === $fieldId) {
                return $this->jsonResponse($response, ['error' => true, 'message' => 'Field still exists on the form — remove it first'], 409);
            }
        }
        try {
            $purged = $this->responseService->purgeFieldData((string) $args['formId'], $fieldId);
        } catch (PrivateFormEncryptedException $e) {
            return $this->privateFormError($response, $e);
        }
        $this->audit($request, 'response.field_data_purge', 'form', (string) $args['formId'], ['fieldId' => $fieldId, 'purged' => $purged]);
        if ($this->responseService->isNativeTableBound((string) $args['formId'])) {
            $table = (string) ($form['settings']['nativeTableBinding']['table'] ?? '');
            return $this->jsonResponse($response, [
                'error' => true,
                'code' => 'field_data_in_app_table',
                'message' => 'The field is gone from the form, but its values are still in the table "' . $table . '" of the app\'s database. Clear its column there if they should go too.',
            ], 409);
        }
        return $this->jsonResponse($response, ['purged' => $purged]);
    }

    /**
     * Export responses as CSV
     * GET /api/forms/{formId}/responses/export
     */
    public function export(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        // §9.2: server-side CSV assembly is impossible over ciphertext — the client
        // exports decrypted CSVs itself for private forms.
        if ($this->isPrivateForm($formId)) {
            return $this->privateFormError($response, new PrivateFormEncryptedException());
        }

        $this->audit($request, 'response.export', 'form', $formId, ['format' => 'csv']);

        // Stream CSV in batches to avoid loading all responses into memory
        $filename = $this->sanitizeFilename($form['title']) . '-responses.csv';
        $stream = fopen('php://temp', 'r+');
        $this->responseService->exportResponsesStreaming($formId, $form['fields'], $stream);
        rewind($stream);

        $body = new \Slim\Psr7\Stream($stream);

        return $response
            ->withBody($body)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /**
     * Re-run script on an existing response
     * POST /api/forms/{formId}/responses/{id}/recompute
     */
    public function recompute(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];
        $responseId = $args['id'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        // §9.2: scripts read answers — never over ciphertext.
        if ($this->isPrivateForm($formId)) {
            return $this->privateFormError($response, new PrivateFormEncryptedException());
        }

        // Get script from form
        $script = $form['logicScript'] ?? null;
        if (!$script) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'No script configured for this form',
            ], 400);
        }

        try {
            $result = $this->responseService->recomputeResponse($formId, $responseId, $script);

            return $this->jsonResponse($response, [
                'success' => $result->success,
                'computed' => $result->computed,
                'fields' => $result->fields,
                'status' => $result->status,
                'tags' => $result->tags,
                'error' => $result->error,
                'executionTimeMs' => $result->executionTimeMs,
                'instructionCount' => $result->instructionCount,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Recompute error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred',
            ], 500);
        }
    }

    /**
     * Test an onSubmit script against sample answers WITHOUT persisting anything.
     * Powers the ScriptEditor "Test" button. Auth + form ownership required.
     * POST /api/forms/{formId}/script/test  body: { script, answers? }
     */
    public function testScript(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        $data = $request->getParsedBody();
        if (!is_array($data)) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Invalid request body'], 422);
        }

        $script = $data['script'] ?? null;
        if (!is_string($script) || trim($script) === '') {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'A script is required'], 422);
        }
        if (strlen($script) > 102400) {
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Script must be 100KB or smaller'], 422);
        }

        $answers = (isset($data['answers']) && is_array($data['answers'])) ? $data['answers'] : [];

        $scriptHash = hash('sha256', $script);
        try {
            $result = $this->responseService->testScript($script, $answers, [
                'ipAddress' => $this->getClientIp($request),
                'userAgent' => substr($request->getHeaderLine('User-Agent'), 0, 500),
                'formId' => $formId,
            ]);
            $this->audit($request, 'script.test', 'form', $formId, [
                'scriptSha256' => $scriptHash,
                'scriptBytes' => strlen($script),
                'outcome' => $result->success ? ($result->isRejected() ? 'rejected' : 'ok') : 'error',
            ]);
            return $this->jsonResponse($response, ['result' => $result->toArray()]);
        } catch (\Throwable $e) {
            $this->logger->error('Script test error', ['formId' => $formId, 'exception' => $e->getMessage()]);
            // Audit the failed run too so aborted/error attempts are attributable.
            $this->audit($request, 'script.test', 'form', $formId, ['scriptSha256' => $scriptHash, 'outcome' => 'exception']);
            return $this->jsonResponse($response, ['error' => true, 'message' => 'Failed to run script test'], 500);
        }
    }

    /**
     * Import CSV responses
     * POST /api/forms/{formId}/responses/import
     */
    public function importCsv(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        // §9.2: CSV import writes plaintext answers — impossible on a private form.
        if ($this->isPrivateForm($formId)) {
            return $this->privateFormError($response, new PrivateFormEncryptedException());
        }

        // Use $_FILES to access the uploaded file (Slim may not parse multipart for files)
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'No CSV file uploaded or upload error',
            ], 400);
        }

        $file = $_FILES['file'];

        // Validate file extension and MIME type
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($extension !== 'csv') {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Only .csv files are allowed',
            ], 400);
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        if ($mimeType !== false && !in_array($mimeType, ['text/csv', 'text/plain', 'application/csv', 'application/octet-stream'], true)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Invalid file type. Only CSV files are allowed.',
            ], 400);
        }

        // Validate file size (max 5MB)
        if ($file['size'] > 5 * 1024 * 1024) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'File size exceeds 5MB limit',
            ], 400);
        }

        // Verify this is a genuine upload (prevents path traversal)
        if (!is_uploaded_file($file['tmp_name'])) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Invalid file upload',
            ], 400);
        }

        // Parse CSV
        $bytes = file_get_contents($file['tmp_name']);
        if ($bytes === false) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Failed to open CSV file',
            ], 400);
        }
        try {
            $table = CsvUpload::parse($bytes);
        } catch (CsvEncodingRefused $e) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        }
        if ($table === null) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'CSV file is empty or has no headers',
            ], 400);
        }
        ['headers' => $headers, 'rows' => $rows] = $table;

        // Validate row count (between 1 and 1000 data rows)
        if (count($rows) === 0) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'CSV file contains no data rows',
            ], 400);
        }

        if (count($rows) > 1000) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'CSV file exceeds maximum of 1000 data rows',
            ], 400);
        }

        // Check if a mapping is provided. `columns` holds a field id for each column in order, so
        // two columns with one heading stay apart. `columnMapping`, by heading, is what a page
        // from before v0.1.21 sends, and it reads the last column of a heading it finds twice.
        $parsedBody = $request->getParsedBody();
        $columnsJson = $parsedBody['columns'] ?? null;
        $columnMappingJson = $columnsJson ?? ($parsedBody['columnMapping'] ?? null);

        if ($columnMappingJson === null) {
            // No mapping provided - return preview data for the frontend mapping step
            $previewCells = array_slice($rows, 0, 5);

            // Build fields array from form
            $fields = [];
            foreach ($form['fields'] as $field) {
                if (in_array($field['type'] ?? '', ['welcome_screen', 'thank_you', 'statement', 'section'], true)) {
                    continue;
                }
                $fields[] = [
                    'id' => $field['id'],
                    'label' => $field['label'] ?? $field['id'],
                    'type' => $field['type'] ?? 'short_text',
                ];
            }

            return $this->jsonResponse($response, [
                'headers' => $headers,
                'rowCount' => count($rows),
                'previewCells' => $previewCells,
                'previewRows' => array_map(static fn (array $cells): array => array_combine($headers, $cells), $previewCells),
                'fields' => $fields,
                'encoding' => $table['encoding'],
                'endCut' => $table['endCut'],
            ]);
        }

        // Column mapping provided - perform the import
        if (!is_string($columnMappingJson)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Invalid column mapping format',
            ], 400);
        }
        $columnMapping = json_decode($columnMappingJson, true);
        if (!is_array($columnMapping)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Invalid column mapping format',
            ], 400);
        }

        // Validate mapped field IDs exist in the form
        $validFieldIds = [];
        foreach ($form['fields'] as $field) {
            $validFieldIds[$field['id']] = true;
        }
        foreach ($columnMapping as $csvCol => $fieldId) {
            if (!is_string($fieldId)) {
                return $this->jsonResponse($response, [
                    'error' => true,
                    'message' => 'Column mapping values must be strings',
                ], 400);
            }
            if ($fieldId !== 'skip' && $fieldId !== '' && !isset($validFieldIds[$fieldId])) {
                return $this->jsonResponse($response, [
                    'error' => true,
                    'message' => "Invalid field ID in column mapping: {$fieldId}",
                ], 400);
            }
        }
        if ($columnsJson === null) {
            $positions = array_flip($headers);
            $byHeading = $columnMapping;
            $columnMapping = [];
            foreach ($byHeading as $heading => $fieldId) {
                if (isset($positions[(string) $heading])) {
                    $columnMapping[$positions[(string) $heading]] = $fieldId;
                }
            }
        }

        try {
            $result = $this->responseService->importResponses(
                $formId,
                $rows,
                $columnMapping,
                $form['fields']
            );

            $this->audit($request, 'response.import', 'form', $formId, [
                'created' => $result['created'],
                'skipped' => $result['skipped'],
                'total' => $result['total'],
            ]);

            return $this->jsonResponse($response, $result);
        } catch (EncryptionEnablingException $e) {
            return $this->jsonError($response, $e->getMessage(), 409, EncryptionEnablingException::ERROR_CODE);
        } catch (PrivateFormEncryptedException $e) {
            return $this->privateFormError($response, $e);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Exception $e) {
            $this->logger->error('CSV import error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred during import',
            ], 500);
        }
    }

    /**
     * Batch import structured JSON rows into an owned form (used by Database Import & Migration).
     * POST /api/forms/{formId}/responses/batch-import
     */
    public function batchImport(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        if ($this->isPrivateForm($formId)) {
            return $this->privateFormError($response, new PrivateFormEncryptedException());
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $raw = (string) $request->getBody();
            $body = json_decode($raw, true);
        }
        if (!is_array($body) || !isset($body['rows']) || !is_array($body['rows'])) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Request body must include a rows array',
            ], 400);
        }

        $rows = $body['rows'];
        if (count($rows) === 0) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'rows array cannot be empty',
            ], 400);
        }
        if (count($rows) > 500) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Maximum 500 rows allowed per batch',
            ], 400);
        }

        $deferLinkFields = isset($body['deferLinkFields']) && is_array($body['deferLinkFields'])
            ? array_values(array_filter($body['deferLinkFields'], 'is_string'))
            : [];

        $userId = $request->getAttribute('userId');
        $ip = $this->ipResolver->getClientIp($request);

        try {
            $result = $this->responseService->batchImportResponses(
                $formId,
                $rows,
                $form['fields'] ?? [],
                is_string($userId) ? $userId : null,
                $ip,
                $deferLinkFields
            );

            $this->audit($request, 'response.batch_import', 'form', $formId, [
                'created' => $result['created'],
                'failed' => $result['failed'],
                'total' => $result['total'],
            ]);

            return $this->jsonResponse($response, $result);
        } catch (EncryptionEnablingException $e) {
            return $this->jsonError($response, $e->getMessage(), 409, EncryptionEnablingException::ERROR_CODE);
        } catch (PrivateFormEncryptedException $e) {
            return $this->privateFormError($response, $e);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            $this->logger->error('Batch import error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred during batch import',
            ], 500);
        }
    }

    /**
     * Pass-2 batch patch for cyclic / self-referencing linked_record fields after migration import.
     * PATCH /api/forms/{formId}/responses/batch-links
     */
    public function batchPatchLinks(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        if ($this->isPrivateForm($formId)) {
            return $this->privateFormError($response, new PrivateFormEncryptedException());
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $raw = (string) $request->getBody();
            $body = json_decode($raw, true);
        }
        if (!is_array($body) || !isset($body['updates']) || !is_array($body['updates'])) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Request body must include an updates array',
            ], 400);
        }

        $updates = $body['updates'];
        if (count($updates) === 0 || count($updates) > 500) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'updates must contain between 1 and 500 items',
            ], 400);
        }

        try {
            $result = $this->responseService->batchPatchResponseLinks(
                $formId,
                $updates,
                $form['fields'] ?? []
            );

            $this->audit($request, 'response.batch_patch_links', 'form', $formId, [
                'updated' => $result['updated'],
                'failed' => $result['failed'],
                'total' => $result['total'],
            ]);

            return $this->jsonResponse($response, $result);
        } catch (EncryptionEnablingException $e) {
            return $this->jsonError($response, $e->getMessage(), 409, EncryptionEnablingException::ERROR_CODE);
        } catch (PrivateFormEncryptedException $e) {
            return $this->privateFormError($response, $e);
        } catch (\RuntimeException $e) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            $this->logger->error('Batch link patch error', ['exception' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'An unexpected error occurred while updating record links',
            ], 500);
        }
    }

    private function audit(Request $request, string $action, string $resourceType, string $resourceId, array $details = []): void
    {
        if ($this->auditService === null) return;
        $userId = $request->getAttribute('userId');
        $ip = $this->ipResolver->getClientIp($request);
        $this->auditService->log($action, $resourceType, $resourceId, $userId, $ip, $details);
    }

    /**
     * Sanitize filename for download
     */
    private function sanitizeFilename(string $filename): string
    {
        return preg_replace('/[^a-zA-Z0-9\-_]/', '-', $filename);
    }

    /**
     * Download SQLite database file
     * GET /api/forms/{formId}/export/sqlite
     */
    public function exportSqlite(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        // Check if SQLite database exists
        if (!$this->sqlite->formDatabaseExists($formId)) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'No data found for this form',
            ], 404);
        }

        $dbPath = $this->sqlite->getFormDbPath($formId);
        $filename = $this->sanitizeFilename($form['title']) . '.sqlite';

        // One read transaction, WAL included. A checkpoint and then a copy can leave out committed
        // rows, and can catch the file while it is being written (see SqliteSnapshot).
        $dir = dirname(__DIR__, 2) . '/storage/tmp/form-exports';
        $snapshot = $dir . '/' . bin2hex(random_bytes(12)) . '.sqlite';
        try {
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new \RuntimeException('Could not create the export temp directory');
            }
            foreach (glob($dir . '/*') ?: [] as $old) {
                if (is_file($old) && filemtime($old) < time() - 7200) {
                    @unlink($old);
                }
            }
            $fileSize = (new SqliteSnapshot())->snapshot($dbPath, $snapshot, ['responses'])['sizeBytes'];
        } catch (\Exception $e) {
            $this->logger->error('SQLite export failed', ['formId' => $formId, 'error' => $e->getMessage()]);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Export failed — please try again',
            ], 500);
        }

        // Stream file contents to avoid memory exhaustion for large files
        $stream = fopen($snapshot, 'rb');
        if ($stream === false) {
            @unlink($snapshot);
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Failed to open database file',
            ], 500);
        }
        register_shutdown_function(static function () use ($stream, $snapshot): void {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($snapshot);
        });

        // Create a PSR-7 stream from the file handle
        $body = new \Slim\Psr7\Stream($stream);

        return $response
            ->withBody($body)
            ->withHeader('Content-Type', 'application/x-sqlite3')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string)$fileSize);
    }

    /**
     * Export form data as JSON
     * GET /api/forms/{formId}/export/json
     */
    public function exportJson(Request $request, Response $response, array $args): Response
    {
        $formId = $args['formId'];

        // Authorization check - user must own the form
        $form = $this->authorizeFormAccess($request, $formId);
        if (!$form) {
            return $this->jsonResponse($response, [
                'error' => true,
                'message' => 'Form not found or access denied',
            ], 404);
        }

        // §9.2: JSON response export is a per-record plaintext export route — refuse
        // for private forms (the sqlite-bundle export stays allowed: ciphertext verbatim).
        if ($this->isPrivateForm($formId)) {
            return $this->privateFormError($response, new PrivateFormEncryptedException());
        }

        // Stream JSON to avoid loading all responses into memory at once
        $filename = $this->sanitizeFilename($form['title']) . '-export.json';
        $body = $response->getBody();

        $formMeta = json_encode([
            'id' => $form['id'],
            'title' => $form['title'],
            'description' => $form['description'],
            'status' => $form['status'],
            'fields' => $form['fields'],
            'settings' => $form['settings'],
            'theme' => $form['theme'],
            'createdAt' => $form['createdAt'],
            'updatedAt' => $form['updatedAt'],
        ], JSON_UNESCAPED_UNICODE);

        $body->write('{"exportedAt":' . json_encode(date('c')));
        $body->write(',"form":' . $formMeta);
        $body->write(',"responses":[');

        // Fetch responses in batches to limit memory usage
        $isNativeBound = $this->responseService->isNativeTableBound($formId);
        $batchSize = $isNativeBound ? 250 : 500;
        $totalWritten = 0;
        $isFirst = true;
        // Hard cap (mirrors the CSV export) so one request cannot stream an
        // unbounded table and monopolize a PHP worker.
        $maxExportRows = 100000;
        $batchOptions = $isNativeBound
            ? ['limit' => $batchSize, 'offset' => 0]
            : (ResponseService::EXPORT_ORDER + ['limit' => $batchSize]);

        do {
            $batch = $this->responseService->getFormResponses($formId, $batchOptions);

            foreach ($batch as $resp) {
                if (!$isFirst) {
                    $body->write(',');
                }
                $body->write(json_encode($resp, JSON_UNESCAPED_UNICODE));
                $isFirst = false;
                $totalWritten++;
            }

            if ($isNativeBound) {
                $batchOptions['offset'] = $totalWritten;
            } else {
                $batchOptions['before'] = ResponseService::pageEnd($batch);
            }
        } while (count($batch) === $batchSize && $totalWritten < $maxExportRows);

        $truncated = $totalWritten >= $maxExportRows && $this->responseService->getFormResponses($formId, ['limit' => 1] + $batchOptions) !== [];

        $body->write('],"meta":' . json_encode([
            'totalResponses' => $totalWritten,
            'truncated' => $truncated,
            'maxRows' => $maxExportRows,
            'version' => '1.0',
        ]) . '}');

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }
}
