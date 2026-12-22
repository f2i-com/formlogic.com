<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\MySQLConnection;
use PDO;

/**
 * Bounded server-side flow runner (docs/SITE_AI_CHAT_DESKTOP_TUNNEL_PLAN.md §5.7, Phase 5) —
 * the 'cloud' execution location. Interprets the same WorkflowGraph JSON as the browser
 * (ui/src/client-runtime/flows) and desktop Rust (flows/runner.rs) runners, deliberately
 * restricted to a v1 node subset that is safe to execute server-side:
 *
 *   - input / output / template      — pure graph plumbing + {{interpolation}};
 *   - formlogic_list_responses       — reads via ResponseService (structured filters incl.
 *   - formlogic_submit_response        phone_eq/gte/lte pushdown — already server-side);
 *   - formlogic_update_response
 *   - llm_chat                        — hosted Site AI (AIService::chat), metering
 *                                       ai_messages per call (double-metering beside the
 *                                       cloud_flow_runs credit is deliberate, plan §5.7);
 *   - http_request                    — egress-allow-listed to the site's own base URL;
 *   - connector_request               — ONLY by enqueueing through DesktopCommandService
 *                                       (typed 'no_linked_desktop' when none is linked).
 *
 * NOT cloud-executable in v1 (validateCloudEligible() names them at save time and again at
 * run time before any credit is touched): logic blocks (logic_block) and condition nodes
 * (condition), whether JavaScript or Python — this runner does not evaluate flow code (the
 * backend's ZIPP sandbox, SandboxRunner, has no Python; here it evaluates only the condition
 * of the binding that queued a run, which is always JavaScript) — and
 * every other node type (storage_get/set, aokie_speak, browser_action, image_gen, stt/tts,
 * desktop_services).
 * Loop/join: the graph executor's converging-branch semantics (several activated
 * predecessors → the upstream map) provide the join behavior; neither existing runner has
 * a loop node type, so cycles stay an invalid_flow error here too.
 *
 * Credit lifecycle (plan §5.7): preflight → check allowance → decrement → run. A STARTED
 * run consumes the credit even on failure; preflight failures never consume. Bound: 60 s
 * wall clock (checked at every node boundary), 50-node execution budget (the same
 * FLOW_NODE_BUDGET the Rust runner enforces). flow_run_logs rows are written with
 * execution_location='cloud' in the same shape as desktop runs.
 */
class CloudFlowRunner
{
    public const MAX_WALL_CLOCK_SECONDS = 60;
    /** Mirrors FLOW_NODE_BUDGET in the desktop Rust runner. */
    public const MAX_NODES = 50;
    public const LIST_RESPONSES_DEFAULT_LIMIT = 200;
    public const LIST_RESPONSES_MAX_LIMIT = 500;
    public const MAX_HTTP_RESPONSE_BYTES = 262144;   // 256 KiB
    public const HTTP_TIMEOUT_SECONDS = 20;

    /** Node types the v1 cloud subset implements (see the class docblock). */
    public const SUPPORTED_TYPES = [
        'input',
        'output',
        'template',
        'formlogic_list_responses',
        'formlogic_submit_response',
        'formlogic_update_response',
        'llm_chat',
        'http_request',
        'connector_request',
        // Awaited flow-to-flow composition (extensible-flows plan §8, cloud leg): the
        // child runs in the same app (or the caller's workspace), inherits the parent's
        // REMAINING wall-clock, is metered + reserved as its own lineage-linked run, and
        // executes recursively in-process. Same guard/refusal contract as the browser
        // and desktop invokers; a cloud-ineligible child is a routeable child failure.
        'flow_call',
        // Cross-app composition (same account): invoke any hosted SoftN / container app
        // backend route or perform CRUD on any app's SQLite database table under the same owner.
        'native_app_request',
        'native_record_action',
    ];

    /**
     * The binding output actions the server applies itself. The others need a screen, a call or a
     * linked computer, so a run whose binding has one is left to a client.
     */
    private const OUTPUT_ACTIONS = ['formlogic.submitResponse', 'formlogic.updateResponse', 'formlogic.store'];

    /** Maximum awaited flow_call depth (plan §8.8; the ancestry includes the root flow). */
    private const FLOW_CALL_MAX_DEPTH = 8;

    private const MAX_DEEP_RESOLVE_DEPTH = 8;

    private PDO $mysql;
    /** Same-connection FlowService — only for ensureFlowVersion (run revision pinning). */
    private FlowService $flowService;
    /** @var null|callable(string, string, array, ?string): array{status: int, body: string} */
    private $httpTransport;
    private ?NativeRecordEventRouter $recordEvents = null;
    private FlowKvService $kv;

    public function __construct(
        MySQLConnection $mysql,
        private ResponseService $responses,
        private AIService $ai,
        private PlanService $plans,
        private DesktopCommandService $commands,
        private string $siteBaseUrl = '',
        ?callable $httpTransport = null,
        private int $maxWallClockSeconds = self::MAX_WALL_CLOCK_SECONDS,
        private ?AppService $apps = null,
        private ?NativeAppService $nativeApps = null,
        private ?SandboxRunner $sandbox = null,
    ) {
        $this->mysql = $mysql->getConnection();
        $this->flowService = new FlowService($mysql);
        $this->kv = new FlowKvService($mysql);
        $this->siteBaseUrl = rtrim($siteBaseUrl, '/');
        $this->httpTransport = $httpTransport;
    }

    public function setRecordEventRouter(?NativeRecordEventRouter $router): void
    {
        $this->recordEvents = $router;
    }

    /**
     * Save-time AND run-time preflight (plan §5.7): the typed offending-node list for a
     * flow graph — every node whose type the cloud subset cannot execute. An empty list
     * means the graph is cloud-eligible.
     *
     * @return array<int, array{nodeId: string, type: string, reason: string}>
     */
    public static function validateCloudEligible(mixed $flowJson): array
    {
        if (!is_array($flowJson) || !isset($flowJson['nodes']) || !is_array($flowJson['nodes'])) {
            return [['nodeId' => '(graph)', 'type' => '(graph)', 'reason' => 'the flow graph is malformed']];
        }
        $offenders = [];
        foreach ($flowJson['nodes'] as $i => $node) {
            $id = is_array($node) && is_string($node['id'] ?? null) && $node['id'] !== ''
                ? (string) $node['id']
                : '(node ' . $i . ')';
            $type = is_array($node) && is_string($node['type'] ?? null) ? (string) $node['type'] : '';
            if (in_array($type, self::SUPPORTED_TYPES, true)) {
                continue;
            }
            $reason = match ($type) {
                'logic_block' => 'Logic blocks (JavaScript or Python) cannot run in FormLogic Cloud (v1)',
                'condition' => 'Condition nodes (JavaScript or Python) cannot run in FormLogic Cloud (v1)',
                'service_action' => 'service actions run on FormLogic Desktop (the ServiceActionHost lives there)',
                default => "node type '{$type}' is not supported by the cloud runner (v1)",
            };
            $offenders[] = ['nodeId' => $id, 'type' => $type !== '' ? $type : '(unknown)', 'reason' => $reason];
        }
        return $offenders;
    }

    /**
     * Run one flow synchronously in the cloud. The caller (FlowRunController) has already
     * ownership-gated the flow. Returns a discriminated outcome:
     *   ['ok' => false, 'code' => 'cloud_unsupported_node', 'nodes' => [...]]  (preflight, no credit)
     *   ['ok' => true, 'runId', 'status' => 'done', 'result', 'nodesExecuted']
     *   ['ok' => true, 'runId', 'status' => 'error', 'error' => ['code','message','nodeId'?]]
     *
     * @param array $flow A formatted flow row (FlowService::formatFlow shape).
     * @throws \RuntimeException 'flow_credits_exceeded' when the allowance is spent
     * @throws \InvalidArgumentException on an oversized inputs snapshot
     */
    public function run(array $flow, string $userId, array $inputs): array
    {
        // RUN-301: execute the revision's COMPILED canonical IR when it exists — contributed
        // nodes were lowered server-side at version mint, so a flow using an installed
        // core-preset extension node is now cloud-runnable. No compiled IR (legacy version,
        // or a graph that cannot compile) → the stored graph, exactly as before.
        $flow['flowJson'] = $this->effectiveGraph($flow);

        // Run-time preflight, BEFORE any credit is touched (plan §5.7 — the save-time check
        // alone is not enough: a flow saved as 'auto' can be flipped to 'cloud' later, and
        // its graph can gain an unsupported node after the location was chosen). Checked over
        // the EFFECTIVE graph: a lowered node must itself be cloud-supported.
        $offenders = self::validateCloudEligible($flow['flowJson'] ?? null);
        if ($offenders !== []) {
            return ['ok' => false, 'code' => 'cloud_unsupported_node', 'nodes' => $offenders];
        }

        // As UTF-8 text, the measure FlowService holds every other run's inputs to.
        $snapshot = json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($snapshot === false || strlen($snapshot) > FlowService::MAX_INPUT_SNAPSHOT_BYTES) {
            throw new \InvalidArgumentException('inputs exceed the 64KB limit');
        }

        // Credit lifecycle: check allowance → decrement → run. A STARTED run consumes the
        // credit even on failure — there is no refund path for a run that errors mid-graph.
        $this->plans->checkAndIncrement($userId, 'cloud_flow_runs', 1);

        $runId = $this->uuid();
        $flowVersionId = $this->flowService->ensureFlowVersion((string) $flow['id']);
        $this->mysql->prepare("
            INSERT INTO flow_run_logs
                (id, app_id, flow_definition_id, flow_version_id, trigger_event, correlation_id, idempotency_key,
                 status, runtime, execution_location, run_by_user_id, input_snapshot_json, started_at)
            VALUES
                (:id, :app, :flow, :flow_version, 'manual', :corr, :key, 'running', 'cloud', 'cloud', :run_by, :input, NOW())
        ")->execute([
            'id' => $runId,
            'app' => $flow['appId'],
            'flow' => $flow['id'],
            'flow_version' => $flowVersionId,
            'corr' => 'cloud-run-' . $runId,
            'key' => 'cloud:' . $runId,
            'run_by' => $userId,
            'input' => $snapshot,
        ]);

        try {
            $outcome = $this->execute($flow, $userId, $inputs, null, [strtolower((string) $flow['id'])], $runId);
        } catch (CloudFlowNodeError $e) {
            // 'timeout' is its own terminal status: FlowService maps it to
            // flow.timed_out, and recording it as a generic error meant a binding on
            // that event never fired for a cloud run.
            $status = $e->flowErrorCode === 'timeout' ? 'timeout' : 'error';
            $this->finalizeRun($runId, $status, null, [
                'code' => $e->flowErrorCode,
                'message' => $e->getMessage(),
                'nodeId' => $e->nodeId,
            ]);
            return [
                'ok' => true,
                'runId' => $runId,
                'status' => $status,
                'error' => ['code' => $e->flowErrorCode, 'message' => $e->getMessage(), 'nodeId' => $e->nodeId],
            ];
        } catch (\Throwable $e) {
            // Never leak internals into the owner-visible log; the detail goes to the server log.
            error_log('CloudFlowRunner: run ' . $runId . ' failed unexpectedly: ' . $e->getMessage());
            $this->finalizeRun($runId, 'error', null, ['code' => 'node_failed', 'message' => 'The flow run failed']);
            return [
                'ok' => true,
                'runId' => $runId,
                'status' => 'error',
                'error' => ['code' => 'node_failed', 'message' => 'The flow run failed'],
            ];
        }

        $this->finalizeRun($runId, 'done', $outcome['result'], null);
        return [
            'ok' => true,
            'runId' => $runId,
            'status' => 'done',
            'result' => $outcome['result'],
            'nodesExecuted' => $outcome['nodesExecuted'],
        ];
    }

    /**
     * Claim and execute an already-queued `flow_run_logs` row synchronously in the cloud
     * (used by NativeRecordEventRouter when a database record event triggers a cloud-eligible flow).
     *
     * `$binding` is what started the run, and it is applied as a browser that claims the run applies
     * it (flowDispatcher.ts, executeClaimedRun): a condition that is false or fails cancels the run,
     * the input map builds the flow's inputs from `$event`, the timeout ends the run and the output
     * actions follow it. One difference is kept for the flows written before this: with no input map
     * the flow is given the whole event as its inputs, where a browser gives it none.
     *
     * Returns null, with the run still queued, when the server cannot do all of that (a node or an
     * output action it does not have, no sandbox for the condition) or another runner took the run.
     *
     * @param array<string, mixed> $flow
     * @param array<string, mixed> $inputs
     * @param array<string, mixed>|null $event
     * @param array{condition?: ?array, inputMap?: ?array, outputActions?: ?array, timeoutMs?: int}|null $binding
     * @return array<string, mixed>|null
     */
    public function runQueuedRun(string $runId, array $flow, string $userId, array $inputs, ?array $event = null, ?array $binding = null): ?array
    {
        $flow['flowJson'] = $this->effectiveGraph($flow);
        if (self::validateCloudEligible($flow['flowJson'] ?? null) !== []) {
            return null;
        }
        $actions = $binding['outputActions'] ?? [];
        foreach ($actions as $action) {
            if (!in_array($action['type'] ?? null, self::OUTPUT_ACTIONS, true)) {
                return null;
            }
        }
        $passes = $this->conditionPasses($binding['condition']['expr'] ?? null, $event);
        if ($passes === null) {
            return null;
        }
        if (!$passes) {
            return $this->cancelQueuedRun($runId, $userId, 'Binding condition evaluated false at claim time');
        }
        if (!empty($binding['inputMap'])) {
            $inputs = $this->resolveDeep($binding['inputMap'], ['event' => $event, 'app' => $this->appContext($flow['appId'] ?? null)]);
        }
        $seconds = isset($binding['timeoutMs']) ? min($binding['timeoutMs'] / 1000, $this->maxWallClockSeconds) : null;
        // Claim atomically: only one runner executes a queued run.
        $claim = $this->mysql->prepare("
            UPDATE flow_run_logs
            SET status = 'running', runtime = 'cloud', execution_location = 'cloud',
                run_by_user_id = COALESCE(run_by_user_id, :run_by), started_at = NOW()
            WHERE id = :id AND status = 'queued'
        ");
        $claim->execute(['id' => $runId, 'run_by' => $userId]);
        if ($claim->rowCount() !== 1) {
            return null;
        }
        try {
            $this->plans->checkAndIncrement($userId, 'cloud_flow_runs', 1);
        } catch (\RuntimeException $e) {
            $this->finalizeRun($runId, 'error', null, ['code' => 'flow_credits_exceeded', 'message' => $e->getMessage()]);
            return ['ok' => true, 'runId' => $runId, 'status' => 'error', 'error' => ['code' => 'flow_credits_exceeded', 'message' => $e->getMessage()]];
        }
        try {
            $outcome = $this->execute($flow, $userId, $inputs, null, [strtolower((string) $flow['id'])], $runId, $event, $seconds);
        } catch (CloudFlowNodeError $e) {
            $status = $e->flowErrorCode === 'timeout' ? 'timeout' : 'error';
            $this->finalizeRun($runId, $status, null, ['code' => $e->flowErrorCode, 'message' => $e->getMessage(), 'nodeId' => $e->nodeId]);
            return ['ok' => true, 'runId' => $runId, 'status' => $status, 'error' => ['code' => $e->flowErrorCode, 'message' => $e->getMessage(), 'nodeId' => $e->nodeId]];
        } catch (\Throwable $e) {
            error_log('CloudFlowRunner: queued run ' . $runId . ' failed unexpectedly: ' . $e->getMessage());
            $this->finalizeRun($runId, 'error', null, ['code' => 'node_failed', 'message' => 'The flow run failed']);
            return ['ok' => true, 'runId' => $runId, 'status' => 'error', 'error' => ['code' => 'node_failed', 'message' => 'The flow run failed']];
        }
        $result = $outcome['result'];
        $actionErrors = $this->applyOutputActions($actions, $flow, $userId, $runId, $inputs, $event, $result);
        if ($actionErrors !== []) {
            // As the browser stores it: the run is done, and says which of its actions were not.
            $result = is_array($result) && !array_is_list($result) ? $result : ($result === null ? [] : ['value' => $result]);
            $result['outputActionErrors'] = $actionErrors;
        }
        $this->finalizeRun($runId, 'done', $result, null);
        return ['ok' => true, 'runId' => $runId, 'status' => 'done', 'result' => $result, 'nodesExecuted' => $outcome['nodesExecuted']];
    }

    /**
     * A binding's condition, on the server: true or false, or null when nothing here can tell. An
     * expression that throws, or never ends, is false, as in the browser.
     */
    private function conditionPasses(mixed $expr, ?array $event): ?bool
    {
        if (!is_string($expr) || trim($expr) === '') {
            return true;
        }
        $this->sandbox ??= new SandboxRunner();
        if (!$this->sandbox->isAvailable()) {
            return null;
        }
        $answer = $this->sandbox->evaluate($expr, ['event' => $event]);
        if ($answer['ok']) {
            return ResponseService::jsTruthy($answer['value'] ?? null);
        }
        if (($answer['error'] ?? '') !== 'no result') {
            return false;
        }
        // No answer at all: this expression outran its time, or no expression gets one here.
        return $this->sandbox->evaluate('true')['ok'] ? false : null;
    }

    /** End a run that never starts. It takes no credit. Null when another runner has it already. */
    private function cancelQueuedRun(string $runId, string $userId, string $message): ?array
    {
        $error = ['code' => 'cancelled', 'message' => $message];
        $cancel = $this->mysql->prepare("
            UPDATE flow_run_logs
            SET status = 'cancelled', runtime = 'cloud', execution_location = 'cloud',
                run_by_user_id = COALESCE(run_by_user_id, :run_by), error_json = :error, finished_at = NOW()
            WHERE id = :id AND status = 'queued'
        ");
        $cancel->execute(['id' => $runId, 'run_by' => $userId, 'error' => json_encode($error)]);
        if ($cancel->rowCount() !== 1) {
            return null;
        }
        $this->flowService->emitRunOutcome($runId);
        return ['ok' => true, 'runId' => $runId, 'status' => 'cancelled', 'error' => $error];
    }

    /**
     * What the binding does with a finished run's result. The record writes go through the flow's
     * own nodes, so an action reaches the forms a node of this flow could and no others.
     *
     * @param list<array<string, mixed>> $actions
     * @return list<string> one line for each action that failed
     */
    private function applyOutputActions(array $actions, array $flow, string $userId, string $runId, array $inputs, ?array $event, mixed $result): array
    {
        $errors = [];
        $scope = ['event' => $event, 'app' => $this->appContext($flow['appId'] ?? null), 'result' => $result, 'inputs' => $inputs];
        foreach ($actions as $i => $action) {
            if (!$this->whenPasses($action['when'] ?? null, $scope)) {
                continue;
            }
            $node = ['id' => 'output action ' . ($i + 1), 'type' => $action['type'], 'data' => $action];
            try {
                if ($action['type'] === 'formlogic.submitResponse') {
                    $this->runSubmitResponse($node, $action, $scope, $flow, $userId, ['runId' => $runId]);
                } elseif ($action['type'] === 'formlogic.updateResponse') {
                    $this->runUpdateResponse($node, $action, $scope, $flow, $userId);
                } else {
                    $this->storeResult($action, $scope, $flow, $userId);
                }
            } catch (CloudFlowNodeError | \InvalidArgumentException $e) {
                $errors[] = $action['type'] . ': ' . $e->getMessage();
            } catch (\Throwable $e) {
                error_log('CloudFlowRunner: output action of run ' . $runId . ' failed unexpectedly: ' . $e->getMessage());
                $errors[] = $action['type'] . ': the action failed';
            }
        }
        return $errors;
    }

    /** A formlogic.store action: keep part of the result in the flow's own key-value store. */
    private function storeResult(array $action, array $scope, array $flow, string $userId): void
    {
        $key = $this->resolveSelector($action['key'] ?? null, $scope);
        if (!is_string($key) || $key === '') {
            throw new \InvalidArgumentException('store action key did not resolve');
        }
        $kvScope = is_string($action['scope'] ?? null) && $action['scope'] !== '' ? $action['scope'] : 'flow:' . $flow['slug'];
        $this->kv->put((string) ($flow['ownerUserId'] ?? $userId), $flow['appId'] ?? null, $kvScope, $key, $this->resolveDeep($action['value'] ?? null, $scope));
    }

    /** An action's `when`: a selector or a text, true when it has a value; a leading '!' turns it round. */
    private function whenPasses(mixed $when, array $scope): bool
    {
        if (!is_string($when) || $when === '') {
            return true;
        }
        $expr = ltrim($when, "! \t\r\n");
        $negate = substr_count(substr($when, 0, strlen($when) - strlen($expr)), '!') % 2 === 1;
        return ResponseService::jsTruthy($this->resolveSelector(rtrim($expr), $scope)) !== $negate;
    }

    /**
     * RUN-301: the graph the cloud runner actually executes — the current revision's compiled
     * canonical IR when present (contributed nodes lowered server-side at version mint), else
     * the stored graph verbatim. ensureFlowVersion is idempotent per (flow, version), so
     * resolving here never races run bookkeeping; the same call also backfills legacy rows.
     *
     * @param array<string,mixed> $flow Formatted flow row.
     * @return mixed The effective { nodes, edges } graph (shape-validated downstream).
     */
    public function effectiveGraph(array $flow): mixed
    {
        return $this->flowService->compiledIrForCurrentVersion((string) ($flow['id'] ?? ''))
            ?? ($flow['flowJson'] ?? null);
    }

    // ── Graph execution (mirrors execute_flow in the desktop Rust runner) ─────────────────

    /**
     * `$deadline`/`$callStack`/`$runId` thread flow_call context (plan §8): a child run
     * inherits the PARENT's remaining wall-clock (never a fresh budget), the awaited
     * ancestry guards recursion/depth, and the run id becomes the child's parent linkage.
     * `$event` is the event a queued run was started by, and `$seconds` its binding's own limit.
     *
     * @param array<int, string> $callStack
     * @return array{result: mixed, nodesExecuted: int}
     * @throws CloudFlowNodeError
     */
    private function execute(
        array $flow,
        string $userId,
        array $inputs,
        ?float $deadline = null,
        array $callStack = [],
        ?string $runId = null,
        ?array $event = null,
        ?float $seconds = null,
    ): array {
        [$nodes, $edges] = $this->parseGraph($flow['flowJson'] ?? null);
        if ($nodes === []) {
            return ['result' => [], 'nodesExecuted' => 0];
        }
        if (count($nodes) > self::MAX_NODES) {
            throw new CloudFlowNodeError('invalid_flow', 'Flow exceeds the ' . self::MAX_NODES . '-node budget');
        }
        $order = $this->topologicalOrder($nodes, $edges); // throws on a cycle

        $seconds ??= max(0, $this->maxWallClockSeconds);
        $deadline ??= microtime(true) + $seconds;
        $runCtx = ['deadline' => $deadline, 'seconds' => $seconds, 'callStack' => $callStack, 'runId' => $runId];

        // target => [[source, edge index], ...]. Activation is keyed by EDGE IDENTITY
        // (index), never "source→target", in lock-step with the browser and desktop
        // runners: parallel edges between the same two nodes must not share one key.
        // (No routing effect while condition isn't cloud-executable — every edge always
        // activates — but the keying must not drift between runtimes.)
        $incoming = [];
        foreach ($edges as $i => $e) {
            $incoming[$e['target']][] = [$e['source'], $i];
        }

        $outputs = [];
        $executed = [];
        $active = [];
        $activatedEdges = [];
        // RUN-302: typed data ports. The plan rides on the compiled IR when there is one, so the
        // cloud reads the SAME wiring the browser does rather than re-deriving it; a graph the
        // compiler never saw derives it by the identical rule. No data edges → empty plan →
        // every line below is inert and existing flows behave exactly as before.
        $effectiveGraph = is_array($flow['flowJson'] ?? null) ? $flow['flowJson'] : [];
        $dataPlan = is_array($effectiveGraph['dataPlan'] ?? null)
            ? $effectiveGraph['dataPlan']
            : \FormLogic\Services\Flows\DataPortRuntime::planFrom(['edges' => $edges]);
        $outcomes = [];
        foreach ($nodes as $node) {
            if (empty($incoming[$node['id']])) {
                $active[$node['id']] = true;
            }
        }

        $appContext = $this->appContext($flow['appId'] ?? null);
        $nodesExecuted = 0;
        $sawOutput = false;
        $outputResult = null;
        $lastOutput = null;

        foreach ($order as $idx) {
            $node = $nodes[$idx];
            if (!isset($active[$node['id']])) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                throw new CloudFlowNodeError('timeout', 'Flow run exceeded ' . round($seconds, 2) . 's');
            }
            if ($nodesExecuted >= self::MAX_NODES) {
                throw new CloudFlowNodeError('invalid_flow', 'Flow exceeded the ' . self::MAX_NODES . '-node execution budget');
            }

            // Upstream: the single activated predecessor's output, or a map when
            // several branches converge (the executor's join semantics).
            $activeIn = [];
            foreach ($incoming[$node['id']] ?? [] as [$src, $edgeIndex]) {
                if (isset($executed[$src], $activatedEdges[$edgeIndex])) {
                    $activeIn[] = $src;
                }
            }
            $upstream = null;
            if (count($activeIn) === 1) {
                $upstream = $outputs[$activeIn[0]] ?? null;
            } elseif (count($activeIn) > 1) {
                $upstream = [];
                foreach ($activeIn as $src) {
                    $upstream[$src] = $outputs[$src] ?? null;
                }
            }

            // RUN-302 readiness, in lock-step with the browser: a node whose data inputs can
            // never arrive is SKIPPED rather than run with missing values or left waiting for a
            // producer that has already terminated.
            $readiness = \FormLogic\Services\Flows\DataPortRuntime::readiness($dataPlan, $outcomes, $node['id']);
            if ($readiness['verdict'] !== 'ready') {
                $outcomes[$node['id']] = ['state' => $readiness['verdict'] === 'blocked' ? 'failed' : 'skipped'];
                continue; // outgoing edges stay inactive, so the skip propagates downstream
            }

            $scope = [
                'inputs' => $inputs,
                'event' => $event,
                'app' => $appContext,
                'nodes' => $outputs,
                'upstream' => $upstream,
                'result' => null,
            ];
            if ($readiness['inputs'] !== []) {
                $scope['data'] = $readiness['inputs'];
            }

            $output = $this->executeNode($node, $scope, $flow, $userId, $runCtx);

            $nodesExecuted++;
            $executed[$node['id']] = true;
            $outcomes[$node['id']] = ['state' => 'succeeded', 'outputs' => self::outputPortsOf($output)];
            if ($node['type'] === 'output') {
                $sawOutput = true;
                $outputResult = $output;
            }
            $lastOutput = $output;
            $outputs[$node['id']] = $output;

            foreach ($edges as $i => $e) {
                if ($e['source'] !== $node['id']) {
                    continue;
                }
                // flow_call routes Success/Failure handles by child status (plan §8.3),
                // in lock-step with the browser/desktop edge_is_active. Every other
                // supported node activates all outgoing edges (condition stays
                // cloud-ineligible at preflight).
                if (!$this->edgeIsActive($node, $output, $e['sourceHandle'] ?? null)) {
                    continue;
                }
                $activatedEdges[$i] = true;
                $active[$e['target']] = true;
            }
        }

        return ['result' => $sawOutput ? $outputResult : $lastOutput, 'nodesExecuted' => $nodesExecuted];
    }

    /** @return array{0: array<int, array{id: string, type: string, data: mixed}>, 1: array<int, array{source: string, target: string, sourceHandle: ?string}>} */
    private function parseGraph(mixed $flowJson): array
    {
        if (!is_array($flowJson) || !isset($flowJson['nodes'], $flowJson['edges'])
            || !is_array($flowJson['nodes']) || !is_array($flowJson['edges'])) {
            throw new CloudFlowNodeError('invalid_flow', 'flowJson must be an object of shape { nodes: [], edges: [] }');
        }
        $nodes = [];
        $ids = [];
        foreach ($flowJson['nodes'] as $i => $n) {
            $id = is_array($n) ? ($n['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                throw new CloudFlowNodeError('invalid_flow', "Flow node at index {$i} is missing a valid id");
            }
            $type = is_array($n) ? ($n['type'] ?? null) : null;
            if (!is_string($type) || $type === '') {
                throw new CloudFlowNodeError('invalid_flow', "Flow node '{$id}' is missing a type");
            }
            if (isset($ids[$id])) {
                throw new CloudFlowNodeError('invalid_flow', "Duplicate flow node id: '{$id}'");
            }
            $ids[$id] = true;
            $nodes[] = ['id' => $id, 'type' => $type, 'data' => is_array($n) ? ($n['data'] ?? null) : null];
        }
        $edges = [];
        foreach ($flowJson['edges'] as $i => $e) {
            $source = is_array($e) ? ($e['source'] ?? null) : null;
            $target = is_array($e) ? ($e['target'] ?? null) : null;
            if (!is_string($source) || !is_string($target)) {
                throw new CloudFlowNodeError('invalid_flow', "Flow edge at index {$i} must have string source and target");
            }
            if (!isset($ids[$source], $ids[$target])) {
                throw new CloudFlowNodeError('invalid_flow', "Flow edge at index {$i} references a missing node ('{$source}' → '{$target}')");
            }
            $handle = is_array($e) && is_string($e['sourceHandle'] ?? null) ? $e['sourceHandle'] : null;
            $edges[] = ['source' => $source, 'target' => $target, 'sourceHandle' => $handle];
        }
        return [array_values($nodes), $edges];
    }

    /** Kahn toposort; throws invalid_flow on a cycle. @return int[] node indexes */
    private function topologicalOrder(array $nodes, array $edges): array
    {
        $index = [];
        foreach ($nodes as $i => $n) {
            $index[$n['id']] = $i;
        }
        $indegree = array_fill(0, count($nodes), 0);
        foreach ($edges as $e) {
            $indegree[$index[$e['target']]]++;
        }
        $queue = [];
        foreach ($nodes as $i => $n) {
            if ($indegree[$i] === 0) {
                $queue[] = $i;
            }
        }
        $order = [];
        $head = 0;
        while ($head < count($queue)) {
            $id = $queue[$head++];
            $order[] = $id;
            foreach ($edges as $e) {
                if ($e['source'] !== $nodes[$id]['id']) {
                    continue;
                }
                $t = $index[$e['target']];
                if (--$indegree[$t] === 0) {
                    $queue[] = $t;
                }
            }
        }
        if (count($order) !== count($nodes)) {
            throw new CloudFlowNodeError('invalid_flow', 'Flow graph contains a cycle');
        }
        return $order;
    }

    // ── Node executors ──

    /** Which outgoing edges a finished node activates (flow_call routes by handle). */
    /**
     * RUN-302: a node's output PORT map, by the same convention the browser uses — an object
     * result exposes its own keys as ports, and every result is additionally available on the
     * conventional `output` port. That keeps single-value nodes wireable without forcing authors
     * to wrap scalars, and lets a node already returning `{ text, url }` feed typed ports as-is.
     *
     * @return array<string,mixed>
     */
    private static function outputPortsOf(mixed $output): array
    {
        if (is_array($output) && !array_is_list($output)) {
            return $output + ['output' => $output];
        }
        return ['output' => $output];
    }

    private function edgeIsActive(array $node, mixed $output, ?string $sourceHandle): bool
    {
        if (($node['type'] ?? '') !== 'flow_call') {
            return true;
        }
        $branch = (is_array($output) && ($output['status'] ?? null) === 'failed') ? 'failure' : 'success';
        return ($sourceHandle === null || $sourceHandle === '') ? $branch === 'success' : $sourceHandle === $branch;
    }

    /** @throws CloudFlowNodeError */
    private function executeNode(array $node, array $scope, array $flow, string $userId, array $runCtx): mixed
    {
        $data = is_array($node['data']) ? $node['data'] : [];
        switch ($node['type']) {
            case 'input':
                return $scope['inputs'];

            case 'flow_call':
                return $this->runFlowCall($node, $data, $scope, $flow, $userId, $runCtx);

            case 'output':
                return array_key_exists('value', $data)
                    ? $this->resolveDeep($data['value'], $scope)
                    : $scope['upstream'];

            case 'template':
                $template = $this->requireString($node, $data, ['template', 'text']);
                return $this->interpolateTemplate($template, $this->scopeToContext($scope));

            case 'formlogic_list_responses':
                return $this->runListResponses($node, $data, $scope, $flow, $userId);

            case 'formlogic_submit_response':
                return $this->runSubmitResponse($node, $data, $scope, $flow, $userId, $runCtx);

            case 'formlogic_update_response':
                return $this->runUpdateResponse($node, $data, $scope, $flow, $userId);

            case 'llm_chat':
                return $this->runLlmChat($node, $data, $scope, $userId);

            case 'http_request':
                return $this->runHttpRequest($node, $data, $scope);

            case 'connector_request':
                return $this->runConnectorRequest($node, $data, $scope, $flow, $userId);

            case 'native_app_request':
                return $this->runNativeAppRequest($node, $data, $scope, $flow, $userId, $runCtx['runId'] ?? null);

            case 'native_record_action':
                return $this->runNativeRecordAction($node, $data, $scope, $flow, $userId, $runCtx['runId'] ?? null);

            default:
                // Defense in depth: validateCloudEligible runs before any credit is touched,
                // so this is unreachable in a legitimate run.
                throw new CloudFlowNodeError(
                    'invalid_flow',
                    "cloud_unsupported_node — node type '{$node['type']}' (node '{$node['id']}') is not cloud-executable",
                    $node['id'],
                );
        }
    }

    private ?FormEncryptionService $formEncryption = null;

    /**
     * E2EE §9.2 gate (docs/E2EE_PRIVATE_FORMS_PLAN.md): cloud record nodes never
     * touch a private form — reads would hand ciphertext to flows/LLMs, writes
     * would smuggle plaintext past the envelope pipeline. Uses the closed
     * 'node_failed' error-code set (the cross-runner contract is frozen); the
     * stable private_form_encrypted marker rides in the message.
     *
     * @throws CloudFlowNodeError
     */
    /**
     * A cloud record node may only touch a form the flow's owner owns, or a form
     * attached to the flow's own app. The form id arrives from node data or a
     * selector, and every service underneath (getFormResponses / createResponse /
     * updateResponse) is ownership-agnostic — so without this check any
     * authenticated user could run a workspace flow that listed, inserted into or
     * rewrote any form on the platform by id. Every other runner surface is
     * owner-gated; this made cloud the outlier.
     *
     * @throws CloudFlowNodeError
     */
    private function assertFormAccessible(array $node, string $formId, array $flow, string $userId): void
    {
        $nodeId = is_string($node['id'] ?? null) ? $node['id'] : null;
        $owner = (string) ($flow['ownerUserId'] ?? $userId);
        $refuse = fn () => throw new CloudFlowNodeError(
            'node_failed',
            "Node '{$node['id']}': form not found or not accessible to this flow (form_not_accessible)",
            $nodeId
        );

        $stmt = $this->mysql->prepare('SELECT user_id FROM forms WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $formId]);
        $formOwner = $stmt->fetchColumn();
        if ($formOwner === false) {
            $refuse();
        }
        $appId = $flow['appId'] ?? null;
        if (is_string($appId) && $appId !== '') {
            // App-scoped flows are strictly confined to forms attached to their own app.
            $stmt = $this->mysql->prepare('SELECT 1 FROM app_forms WHERE app_id = :app AND form_id = :form LIMIT 1');
            $stmt->execute(['app' => $appId, 'form' => $formId]);
            if ($stmt->fetchColumn() !== false) {
                return;
            }
            $refuse();
        }
        if ((string) $formOwner === $owner) {
            return;
        }
        $refuse();
    }

    private function assertNotPrivateForm(array $node, string $formId): void
    {
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        if ($this->formEncryption->isPrivate($formId)) {
            throw new CloudFlowNodeError(
                'node_failed',
                "Node '{$node['id']}': this form is end-to-end encrypted — cloud flow nodes cannot read or write its responses (private_form_encrypted)",
                is_string($node['id'] ?? null) ? $node['id'] : null,
            );
        }
    }

    /** FROZEN CONTRACT (docs §4): fetch up to `limit` rows, normalize, apply ANDed filters, return {responses, count, first, found}. */
    private function runListResponses(array $node, array $data, array $scope, array $flow, string $userId): array
    {
        $formId = $this->resolveFormRef($node, $data, $scope);
        $this->assertFormAccessible($node, $formId, $flow, $userId);
        $this->assertNotPrivateForm($node, $formId);
        $limit = $this->clampListLimit($data['limit'] ?? null);
        $filters = $this->parseResponseFilters($data['filters'] ?? null);

        // Server-side pushdown (same rule as both runners): eq/phone_eq/gte/lte filters with
        // a STRING resolved value narrow the SQL fetch; every filter still applies below.
        $options = ['limit' => $limit];
        foreach ($filters as $f) {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $f['field'])) {
                continue;
            }
            $resolved = $this->resolveSelector($f['value'], $scope);
            if (!is_string($resolved)) {
                continue;
            }
            match ($f['op']) {
                'eq' => $options['answersEq'][$f['field']] = $resolved,
                'phone_eq' => $options['answersPhoneEq'][$f['field']] = $resolved,
                'gte' => $options['answersGte'][$f['field']] = $resolved,
                'lte' => $options['answersLte'][$f['field']] = $resolved,
                default => null,
            };
        }

        try {
            $raw = $this->responses->getFormResponses($formId, $options);
        } catch (ResponseListRefused $refused) {
            // A form kept in an app's table refuses a list that table cannot answer (a filter it
            // has no answer for, rows past what it reads by offset), and says why. Said on this
            // node in those words, as every node's failure is: the closed node_failed set carries
            // the refusal's code in the message. It was the run's "The flow run failed".
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': " . $refused->getMessage() . " ({$refused->errorCode})", $node['id']);
        }
        $rows = [];
        foreach ($raw as $item) {
            $row = $this->normalizeResponseRow($item);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        $matched = $filters === [] ? $rows : array_values(array_filter($rows, function (array $row) use ($filters, $scope): bool {
            foreach ($filters as $f) {
                $fieldValue = $row['answers'][$f['field']] ?? null;
                $resolved = $this->resolveSelector($f['value'], $scope);
                if (!$this->matchesFilterOp($fieldValue, $f['op'], $resolved)) {
                    return false;
                }
            }
            return true;
        }));

        return [
            'responses' => $matched,
            'count' => count($matched),
            'first' => $matched[0] ?? null,
            'found' => $matched !== [],
        ];
    }

    private function runSubmitResponse(array $node, array $data, array $scope, array $flow, string $userId, array $runCtx): array
    {
        $formId = $this->resolveFormRef($node, $data, $scope);
        $this->assertFormAccessible($node, $formId, $flow, $userId);
        $this->assertNotPrivateForm($node, $formId);
        $answers = $this->resolveDeep($data['answers'] ?? null, $scope);
        $this->requireObject($node, $answers);
        try {
            // The record carries this run: the runs it starts are this run's children, so a flow
            // that writes into the form it is bound to stops at the lineage depth ceiling.
            $created = $this->responses->createResponse($formId, ['answers' => $answers], null, $runCtx['runId'] ?? null);
        } catch (\RuntimeException $e) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': {$e->getMessage()}", $node['id']);
        }
        if (!is_array($created)) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': the submission was rejected by the form's script", $node['id']);
        }
        return $this->normalizeResponseRow($created) ?? $created;
    }

    private function runUpdateResponse(array $node, array $data, array $scope, array $flow, string $userId): array
    {
        $formId = $this->resolveFormRef($node, $data, $scope);
        $this->assertFormAccessible($node, $formId, $flow, $userId);
        $this->assertNotPrivateForm($node, $formId);
        $responseId = $this->resolveSelector($data['responseId'] ?? null, $scope);
        if (!is_string($responseId) || $responseId === '') {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}' responseId did not resolve", $node['id']);
        }
        $answers = $this->resolveDeep($data['answers'] ?? null, $scope);
        $this->requireObject($node, $answers);
        $updated = $this->responses->updateResponse($formId, $responseId, ['answers' => $answers]);
        if ($updated === null) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': response not found", $node['id']);
        }
        return $this->normalizeResponseRow($updated) ?? $updated;
    }

    /**
     * Hosted Site AI (plan §5.7): the node's Default resolution ON CLOUD is always the
     * hosted chat — a node pinning an explicit desktop provider/endpoint cannot run here
     * (typed failure, never a silent source hop). Each call meters ai_messages (the
     * deliberate double-metering beside the run's cloud_flow_runs credit).
     */
    private function runLlmChat(array $node, array $data, array $scope, string $userId): array
    {
        $tctx = $this->scopeToContext($scope);
        $provider = isset($data['provider']) && is_string($data['provider'])
            ? trim($this->interpolateTemplate($data['provider'], $tctx))
            : '';
        $endpoint = isset($data['endpoint']) && is_string($data['endpoint']) ? trim($data['endpoint']) : '';
        if (($provider !== '' && $provider !== 'default') || $endpoint !== '') {
            throw new CloudFlowNodeError(
                'node_failed',
                "Node '{$node['id']}' llm_chat pins an explicit desktop provider/endpoint, which a cloud run cannot reach — set the node to Default (from Settings) to run it in the cloud",
                $node['id'],
            );
        }

        $messages = [];
        if (isset($data['system']) && is_string($data['system']) && $data['system'] !== '') {
            $messages[] = ['role' => 'system', 'content' => $this->interpolateTemplate($data['system'], $tctx)];
        }
        if (isset($data['messages']) && is_array($data['messages'])) {
            foreach ($data['messages'] as $m) {
                if (is_array($m) && is_string($m['role'] ?? null) && is_string($m['content'] ?? null)) {
                    $messages[] = ['role' => $m['role'], 'content' => $this->interpolateTemplate($m['content'], $tctx)];
                }
            }
        }
        if (isset($data['prompt']) && is_string($data['prompt']) && $data['prompt'] !== '') {
            $messages[] = ['role' => 'user', 'content' => $this->interpolateTemplate($data['prompt'], $tctx)];
        }
        if ($messages === []) {
            throw new CloudFlowNodeError('invalid_flow', "Node '{$node['id']}' llm_chat has no prompt/messages", $node['id']);
        }

        // Allowance gate (one hosted message = one ai_messages unit) BEFORE the call — the
        // same started-consumes honesty as the run credit; over-allowance is a typed node
        // failure, not a run abort with a generic message.
        try {
            $this->plans->checkAndIncrement($userId, 'ai_messages', 1);
        } catch (\RuntimeException $e) {
            throw new CloudFlowNodeError('node_failed', 'ai_allowance_exceeded — this month\'s hosted AI allowance is used up', $node['id']);
        }

        try {
            // Named as the flow's own: on the site's OAIY a turn with no requester is the computer's
            // owner's, which goes to their computer whether or not they are an administrator still.
            $result = $this->ai->forRequester($userId)->chat($messages, false);
        } catch (\Throwable $e) {
            // The provider's message can name the operator's private AI endpoint
            // ("Could not resolve host: llm.corp.internal") or echo an API-key
            // fragment from a 401 body; it goes to the server log, and the run log
            // — which every member of the app can read — gets a plain statement.
            error_log('CloudFlowRunner: llm_chat node ' . (string) $node['id'] . ' failed: ' . $e->getMessage());
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}' llm_chat failed: the AI provider did not return a reply", $node['id']);
        }
        $usage = is_array($result['usage'] ?? null) ? $result['usage'] : [];
        $in = (int) ($usage['promptTokens'] ?? 0);
        $out = (int) ($usage['completionTokens'] ?? 0);
        if ($in > 0 || $out > 0) {
            // Token usage arrives only after the upstream answers; meter it post-hoc (never gated).
            $this->plans->recordUsage($userId, 'ai_messages', 0, $in, $out);
        }
        return ['content' => (string) ($result['content'] ?? ''), 'usage' => $usage];
    }

    /**
     * Egress-allow-listed HTTP (plan §5.7): the ONLY reachable base is the site's own URL
     * (mirroring is_allowed_flow_url in the desktop runner — FormLogic base or nothing).
     * Redirects are NOT followed: a 30x to an arbitrary host would bypass the allow-list,
     * and the cloud's egress is shared infrastructure, not the user's own machine.
     */
    private function runHttpRequest(array $node, array $data, array $scope): array
    {
        $rawUrl = $this->requireString($node, $data, ['url']);
        $url = $this->interpolateTemplate($rawUrl, $this->scopeToContext($scope));
        if (!$this->isAllowedFlowUrl($url)) {
            throw new CloudFlowNodeError(
                'capability_denied',
                "Node '{$node['id']}' http_request URL is not allow-listed (the FormLogic site base URL only)",
                $node['id'],
            );
        }
        $method = isset($data['method']) && is_string($data['method']) && $data['method'] !== ''
            ? strtoupper($data['method'])
            : 'GET';
        if (!preg_match('/^[A-Z]{2,16}$/', $method)) {
            throw new CloudFlowNodeError('invalid_flow', "Node '{$node['id']}' bad method", $node['id']);
        }
        $headers = [];
        if (isset($data['headers']) && is_array($data['headers'])) {
            foreach ($data['headers'] as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $this->assertSendableHeader($node, $k, $v);
                    $headers[] = $k . ': ' . $v;
                }
            }
        }
        $body = null;
        if (array_key_exists('body', $data) && $method !== 'GET' && $method !== 'HEAD') {
            $body = json_encode($this->resolveDeep($data['body'], $scope));
        }

        $transport = $this->httpTransport ?? $this->defaultHttpTransport(...);
        try {
            $res = $transport($method, $url, $headers, $body);
        } catch (\Throwable $e) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': http_request failed: {$e->getMessage()}", $node['id']);
        }
        $status = (int) ($res['status'] ?? 0);
        $text = self::utf8Text((string) ($res['body'] ?? ''));
        $decoded = $text === '' ? null : json_decode($text, true);
        return [
            'status' => $status,
            'ok' => $status >= 200 && $status < 300,
            'body' => $text === '' ? null : (json_last_error() === JSON_ERROR_NONE ? $decoded : $text),
        ];
    }

    /**
     * Headers that decide where a request goes or where it ends. cURL sends a caller's headers
     * as given, so a flow's own Host would reach any other site served from the allow-listed
     * address, and its own framing headers would disagree with the body cURL writes.
     */
    private const HTTP_REFUSED_HEADERS = [
        'host', 'content-length', 'transfer-encoding', 'connection', 'keep-alive', 'upgrade',
        'te', 'trailer', 'expect', 'proxy-authorization', 'proxy-connection',
    ];

    /**
     * A flow's header must be one header: a token for a name (RFC 9110 §5.1) and a value with
     * no control character in it. cURL puts a CR or LF in either straight onto the wire, where
     * it begins another header or another request, past the allow-list that judged the URL.
     *
     * @throws CloudFlowNodeError
     */
    private function assertSendableHeader(array $node, string $name, string $value): void
    {
        if (preg_match('/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/', $name) !== 1) {
            throw new CloudFlowNodeError('invalid_flow', "Node '{$node['id']}' http_request has a header name that is not valid", $node['id']);
        }
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
            throw new CloudFlowNodeError('invalid_flow', "Node '{$node['id']}' http_request header '{$name}' has a control character in its value", $node['id']);
        }
        if (in_array(strtolower($name), self::HTTP_REFUSED_HEADERS, true)) {
            throw new CloudFlowNodeError(
                'capability_denied',
                "Node '{$node['id']}' http_request may not set the '{$name}' header (the request goes to the FormLogic site base URL only)",
                $node['id'],
            );
        }
    }

    /**
     * A response body as text. Bytes that are not UTF-8 (an image, or text cut inside a
     * character at the size cap) become U+FFFD, as they do when the browser runner reads a
     * response as text: a run's result is stored and returned as JSON, which cannot carry them.
     */
    private static function utf8Text(string $bytes): string
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        $json = json_encode($bytes, JSON_INVALID_UTF8_SUBSTITUTE);
        $text = is_string($json) ? json_decode($json) : null;
        return is_string($text) ? $text : '';
    }

    /**
     * A connector command the cloud flow needs is ENQUEUED for the linked desktop through
     * DesktopCommandService (plan §5.7) — the run does NOT wait for a result: the node
     * returns the relay receipt {accepted, queued, commandId}. Typed 'no_linked_desktop'
     * when the owner has no linked desktop at all. The declare-then-grant capability gate
     * (connector.<id>.<command> or connector.<id>.* in nodeCapabilities) matches both runners.
     */
    private function runConnectorRequest(array $node, array $data, array $scope, array $flow, string $userId): array
    {
        $connectorId = $this->requireString($node, $data, ['connectorId', 'connector']);
        $command = $this->requireString($node, $data, ['command']);
        $payload = array_key_exists('payload', $data) ? $this->resolveDeep($data['payload'], $scope) : null;

        $exact = "connector.{$connectorId}.{$command}";
        $wildcard = "connector.{$connectorId}.*";
        $capabilities = is_array($flow['nodeCapabilities'] ?? null) ? $flow['nodeCapabilities'] : [];
        if (!in_array($exact, $capabilities, true) && !in_array($wildcard, $capabilities, true)) {
            throw new CloudFlowNodeError(
                'capability_denied',
                "Node '{$node['id']}' requires the '{$exact}' capability — add `{$exact}` or `{$wildcard}` to the flow's nodeCapabilities",
                $node['id'],
            );
        }
        try {
            DesktopCommandService::assertPublicRelayCommand($connectorId, $command);
        } catch (\InvalidArgumentException $e) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': {$e->getMessage()}", $node['id']);
        }

        $ownerUserId = (string) ($flow['ownerUserId'] ?? $userId);
        if (!$this->commands->hasLinkedDesktop($ownerUserId)) {
            throw new CloudFlowNodeError(
                'node_failed',
                "no_linked_desktop — Node '{$node['id']}' needs a linked FormLogic Desktop to run connector {$connectorId}.{$command}",
                $node['id'],
            );
        }
        $resolved = $this->commands->resolveTargetInstance($ownerUserId, $connectorId);
        if (($resolved['error'] ?? null) === 'ambiguous_desktop') {
            throw new CloudFlowNodeError(
                'node_failed',
                "ambiguous_desktop — more than one FormLogic Desktop is online; the owner must pin which machine runs '{$connectorId}' commands",
                $node['id'],
            );
        }

        $enqueued = $this->commands->enqueue($ownerUserId, $userId, $flow['appId'] ?? null, [
            'connectorId' => $connectorId,
            'command' => $command,
            'payload' => $payload,
            'targetInstanceId' => $resolved['target'],
        ]);
        $cmd = $enqueued['command'];
        return [
            'accepted' => true,
            'queued' => true,
            'commandId' => $cmd['commandId'],
            'status' => $cmd['status'],
        ];
    }

    // ── Selector + template engine (mirrors ui/src/client-runtime/flows/selectors.ts) ─────

    private function isSelector(mixed $value): bool
    {
        if (!is_string($value) || $value === '' || $value[0] !== '$') {
            return false;
        }
        $root = explode('.', $value, 2)[0];
        return in_array($root, ['$event', '$app', '$result', '$input', '$inputs', '$nodes', '$upstream'], true)
            || $value === '$.data' || str_starts_with($value, '$.data.');
    }

    private function resolveSelector(mixed $value, array $scope): mixed
    {
        if (!$this->isSelector($value)) {
            return $value;
        }
        $parts = explode('.', $value);
        $root = array_shift($parts);
        if ($root === '$') {
            array_shift($parts);
        }
        $base = match ($root) {
            '$' => $scope['data'] ?? null,
            '$event' => $scope['event'] ?? null,
            '$app' => $scope['app'] ?? null,
            '$result' => $scope['result'] ?? null,
            '$input', '$inputs' => $scope['inputs'] ?? null,
            '$nodes' => $scope['nodes'] ?? null,
            '$upstream' => $scope['upstream'] ?? null,
            default => null,
        };
        return $parts === [] ? $base : $this->resolvePath($base, $parts);
    }

    /** Walk path segments into $root; a missing/non-object hop yields null. */
    private function resolvePath(mixed $root, array $path): mixed
    {
        $current = $root;
        foreach ($path as $segment) {
            if ($current === null) {
                return null;
            }
            if (is_array($current) && array_is_list($current)) {
                if (!ctype_digit($segment) || (int) $segment >= count($current)) {
                    return null;
                }
                $current = $current[(int) $segment];
                continue;
            }
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return $current;
    }

    /** Recursively resolve selector strings inside a plain object/array (depth-capped). */
    private function resolveDeep(mixed $value, array $scope, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEEP_RESOLVE_DEPTH) {
            return $value;
        }
        if ($this->isSelector($value)) {
            return $this->resolveSelector($value, $scope);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->resolveDeep($v, $scope, $depth + 1);
            }
            return $out;
        }
        return $value;
    }

    /** Interpolate a {{path}} template (a leading '$' is tolerated); missing → ''. */
    private function interpolateTemplate(string $template, array $context): string
    {
        return (string) preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/', function (array $m) use ($context): string {
            $path = trim($m[1]);
            if (str_starts_with($path, '$')) {
                $path = substr($path, 1);
            }
            $value = $this->resolvePath($context, explode('.', $path));
            if ($value === null) {
                return '';
            }
            if (is_array($value)) {
                return (string) json_encode($value, JSON_UNESCAPED_SLASHES);
            }
            if (is_bool($value)) {
                return $value ? 'true' : 'false';
            }
            return (string) $value;
        }, $template);
    }

    /** The template/interpolation context for a scope (same roots, without '$'). */
    private function scopeToContext(array $scope): array
    {
        return [
            'event' => $scope['event'] ?? null,
            'app' => $scope['app'] ?? null,
            'result' => $scope['result'] ?? null,
            'input' => $scope['inputs'] ?? null,
            'inputs' => $scope['inputs'] ?? null,
            'nodes' => $scope['nodes'] ?? null,
            'upstream' => $scope['upstream'] ?? null,
            'data' => $scope['data'] ?? null,
        ];
    }

    // ── Filter semantics (mirrors matchesFilterOp in both runners) ──

    private function parseResponseFilters(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $field = is_string($item['field'] ?? null) ? trim($item['field']) : '';
            if ($field === '') {
                continue;
            }
            $op = is_string($item['op'] ?? null) ? $item['op'] : 'eq';
            if (!in_array($op, ['eq', 'neq', 'contains', 'gt', 'lt', 'gte', 'lte', 'in', 'phone_eq'], true)) {
                $op = 'eq';
            }
            $out[] = ['field' => $field, 'op' => $op, 'value' => $item['value'] ?? null];
        }
        return $out;
    }

    private function matchesFilterOp(mixed $fieldValue, string $op, mixed $filterValue): bool
    {
        return match ($op) {
            'eq' => $this->looseEquals($fieldValue, $filterValue),
            'neq' => !$this->looseEquals($fieldValue, $filterValue),
            'contains' => str_contains(
                strtolower($this->jsStringNullish($fieldValue)),
                strtolower($this->jsStringNullish($filterValue)),
            ),
            'gt' => $this->numericCompare($fieldValue, $filterValue) > 0,
            'lt' => $this->numericCompare($fieldValue, $filterValue) < 0,
            'gte' => $this->numericCompare($fieldValue, $filterValue) >= 0,
            'lte' => $this->numericCompare($fieldValue, $filterValue) <= 0,
            'in' => $this->inList($fieldValue, $filterValue),
            'phone_eq' => ResponseService::phoneDigitsMatch(
                $this->jsStringNullish($fieldValue),
                $this->jsStringNullish($filterValue),
            ),
            default => $this->looseEquals($fieldValue, $filterValue),
        };
    }

    /** JS String(v) for scalars; arrays comma-join; objects → "[object Object]". */
    private function jsString(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v) || is_float($v)) {
            return $this->jsNumberString($v);
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_array($v) && array_is_list($v)) {
            return implode(',', array_map(fn ($x) => $x === null ? '' : $this->jsString($x), $v));
        }
        return '[object Object]';
    }

    /** JS Number→String: 42.0 prints "42", 0.1 prints "0.1" (PHP (string) agrees except for floats like 1.0). */
    private function jsNumberString(int|float $v): string
    {
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }
        return (string) $v;
    }

    /** JS String(v ?? '') — null coerces to the empty string. */
    private function jsStringNullish(mixed $v): string
    {
        return $v === null ? '' : $this->jsString($v);
    }

    /** JS Number(v); null when NaN. */
    private function jsNumber(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_bool($v)) {
            return $v ? 1.0 : 0.0;
        }
        if ($v === null) {
            return 0.0;
        }
        if (is_string($v)) {
            $t = trim($v);
            if ($t === '') {
                return 0.0;
            }
            return is_numeric($t) ? (float) $t : null;
        }
        return null;
    }

    /** Loose equality: identity, else String()-compare (never across null). */
    private function looseEquals(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        return $this->jsString($a) === $this->jsString($b);
    }

    /** Numeric compare with a string fallback when either side is non-numeric. */
    private function numericCompare(mixed $a, mixed $b): float
    {
        $na = $this->jsNumber($a);
        $nb = $this->jsNumber($b);
        if ($na !== null && $nb !== null) {
            return $na - $nb;
        }
        return strcmp($this->jsStringNullish($a), $this->jsStringNullish($b));
    }

    /** `one of` membership: the filter value is an array or a comma list; loose-equals membership. */
    private function inList(mixed $fieldValue, mixed $filterValue): bool
    {
        $list = is_array($filterValue) && array_is_list($filterValue)
            ? $filterValue
            : array_values(array_filter(array_map('trim', explode(',', $this->jsStringNullish($filterValue))), fn ($s) => $s !== ''));
        foreach ($list as $item) {
            if ($this->looseEquals($fieldValue, $item)) {
                return true;
            }
        }
        return false;
    }

    // ── Small shared helpers ──

    private function requireString(array $node, array $data, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($data[$k]) && is_string($data[$k]) && trim($data[$k]) !== '') {
                return $data[$k];
            }
        }
        throw new CloudFlowNodeError('invalid_flow', "Node '{$node['id']}' ({$node['type']}) is missing '{$keys[0]}'", $node['id']);
    }

    private function requireObject(array $node, mixed $v): void
    {
        if (!is_array($v) || array_is_list($v)) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}' answers did not resolve to an object", $node['id']);
        }
    }

    private function resolveFormRef(array $node, array $data, array $scope): string
    {
        $raw = $this->requireString($node, $data, ['form', 'formId']);
        $resolved = $this->resolveSelector($raw, $scope);
        if (is_string($resolved) && $resolved !== '') {
            return $resolved;
        }
        throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}' form reference did not resolve to a form id", $node['id']);
    }

    private function clampListLimit(mixed $raw): int
    {
        $n = is_numeric($raw) ? (int) floor((float) $raw) : self::LIST_RESPONSES_DEFAULT_LIMIT;
        return max(1, min(self::LIST_RESPONSES_MAX_LIMIT, $n));
    }

    /** Normalize a raw response record to the frozen {id, answers, submittedAt?, status?} row. */
    private function normalizeResponseRow(mixed $raw): ?array
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return null;
        }
        $id = $raw['id'] ?? '';
        $row = [
            'id' => is_string($id) || is_int($id) ? (string) $id : '',
            'answers' => isset($raw['answers']) && is_array($raw['answers']) ? $raw['answers'] : [],
        ];
        foreach (['submittedAt', 'submitted_at', 'createdAt', 'created_at'] as $k) {
            if (isset($raw[$k]) && is_string($raw[$k]) && $raw[$k] !== '') {
                $row['submittedAt'] = $raw[$k];
                break;
            }
        }
        if (isset($raw['status']) && is_string($raw['status']) && $raw['status'] !== '') {
            $row['status'] = $raw['status'];
        }
        return $row;
    }

    /** FormLogic base allow-list (mirrors is_allowed_flow_url): the site base URL ONLY. */
    private function isAllowedFlowUrl(string $url): bool
    {
        return $this->siteBaseUrl !== ''
            && ($url === $this->siteBaseUrl || str_starts_with($url, $this->siteBaseUrl . '/'));
    }

    /**
     * The production HTTP transport (cURL). Redirects are never followed (see runHttpRequest);
     * the response body is capped at MAX_HTTP_RESPONSE_BYTES.
     *
     * @param string[] $headers
     * @return array{status: int, body: string}
     */
    private function defaultHttpTransport(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('could not initialize the HTTP client');
        }
        $headers[] = 'Content-Type: application/json';
        $responseBuf = '';
        $overflowed = false;
        $maxBytes = self::MAX_HTTP_RESPONSE_BYTES;
        $opts = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$responseBuf, &$overflowed, $maxBytes): int {
                $len = strlen($chunk);
                $remaining = $maxBytes - strlen($responseBuf);
                if ($remaining <= 0) {
                    $overflowed = true;
                    return 0;
                }
                if ($len > $remaining) {
                    $responseBuf .= substr($chunk, 0, $remaining);
                    $overflowed = true;
                    return 0;
                }
                $responseBuf .= $chunk;
                return $len;
            },
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        if ($ok === false && !$overflowed) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException($err !== '' ? $err : 'request failed');
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => $responseBuf];
    }

    /** The {id, slug, name} app context for $app selectors, or null for workspace flows. */
    private function appContext(?string $appId): ?array
    {
        if ($appId === null || $appId === '') {
            return null;
        }
        $stmt = $this->mysql->prepare("SELECT id, slug, name FROM apps WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $appId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Awaited flow_call (extensible-flows plan §8, cloud leg). Resolution stays inside
     * the caller's scope (same app, or the caller's own workspace for workspace flows —
     * cross-scope calls are structurally impossible); recursion/depth guards mirror the
     * browser/desktop invokers; the child is METERED like any started cloud run, reserved
     * as its own lineage-linked run (server derives root/depth from parentRunId), and
     * executes recursively with the PARENT'S remaining wall-clock. A cloud-ineligible
     * child, exhausted allowance, or failed reservation is a routeable CHILD failure —
     * only fail-parent mode escalates it into this flow's own failure.
     *
     * @return array{status: string, result?: mixed, error?: array, runId: ?string}
     * @throws CloudFlowNodeError
     */
    private function runFlowCall(array $node, array $data, array $scope, array $parentFlow, string $userId, array $runCtx): array
    {
        $targetId = $this->requireString($node, $data, ['flowId', 'flow']);
        $failureMode = ($data['failureMode'] ?? null) === 'route' ? 'route' : 'fail-parent';
        $input = isset($data['input']) ? $this->resolveDeep($data['input'], $scope) : [];
        if (!is_array($input)) {
            $input = [];
        }

        $appId = isset($parentFlow['appId']) && is_string($parentFlow['appId']) && $parentFlow['appId'] !== ''
            ? $parentFlow['appId'] : null;
        $child = $appId !== null
            ? $this->flowService->getFlow($appId, $targetId)
            : $this->flowService->getWorkspaceFlow($userId, $targetId);
        if (!$child || !($child['enabled'] ?? false)) {
            throw new CloudFlowNodeError(
                'node_failed',
                "Node '{$node['id']}': dependency_missing: flow '{$targetId}' is not available here (missing or disabled)",
                $node['id']
            );
        }
        // RUN-301: children execute their revision's compiled IR too — same rule as the root.
        $child['flowJson'] = $this->effectiveGraph($child);
        $childId = strtolower((string) ($child['id'] ?? $targetId));
        if (in_array($childId, $runCtx['callStack'], true)) {
            throw new CloudFlowNodeError(
                'node_failed',
                "Node '{$node['id']}': recursion_detected: flow '{$child['slug']}' is already running in this awaited call chain",
                $node['id']
            );
        }
        if (count($runCtx['callStack']) >= self::FLOW_CALL_MAX_DEPTH) {
            throw new CloudFlowNodeError(
                'node_failed',
                "Node '{$node['id']}': root_budget_exceeded: awaited flow_call depth limit (" . self::FLOW_CALL_MAX_DEPTH . ') reached',
                $node['id']
            );
        }

        $childRunId = null;
        $childError = null;
        $childResult = null;
        $offenders = self::validateCloudEligible($child['flowJson'] ?? null);
        if ($offenders !== []) {
            $names = implode(', ', array_map(static fn (array $o) => $o['type'], array_slice($offenders, 0, 5)));
            $childError = [
                'code' => 'cloud_unsupported_node',
                'message' => "child flow '{$child['slug']}' contains nodes FormLogic Cloud cannot execute ({$names})",
            ];
        } else {
            try {
                // A started child consumes a cloud_flow_runs credit like any cloud run.
                $this->plans->checkAndIncrement($userId, 'cloud_flow_runs', 1);
            } catch (\RuntimeException $e) {
                $childError = ['code' => 'flow_credits_exceeded', 'message' => "this month's cloud flow-run allowance is used up"];
            }
        }
        if ($childError === null) {
            $reservePayload = [
                'flowSlug' => (string) $child['slug'],
                'triggerEvent' => 'flow.call',
                'correlationId' => 'flowcall-' . $this->uuid(),
                'idempotencyKey' => 'flowcall:' . $node['id'] . ':' . $this->uuid(),
                'inputSnapshot' => $input,
                'parentRunId' => $runCtx['runId'],
                'callNodeId' => (string) $node['id'],
            ];
            try {
                $reserved = $appId !== null
                    ? $this->flowService->reserveRun($appId, $userId, $reservePayload)
                    : $this->flowService->reserveOwnerRun($userId, $reservePayload);
                $childRunId = (string) $reserved['run']['runId'];
            } catch (\Throwable $e) {
                $childError = ['code' => 'transport_failed', 'message' => 'child run reservation failed: ' . $e->getMessage()];
            }
        }
        if ($childError === null && $childRunId !== null) {
            try {
                $childOutcome = $this->execute(
                    $child,
                    $userId,
                    $input,
                    $runCtx['deadline'],
                    [...$runCtx['callStack'], $childId],
                    $childRunId,
                    null,
                    $runCtx['seconds']
                );
                $childResult = $childOutcome['result'];
                $this->finalizeRun($childRunId, 'done', $childResult, null);
            } catch (CloudFlowNodeError $e) {
                $childError = ['code' => $e->flowErrorCode, 'message' => $e->getMessage(), 'nodeId' => $e->nodeId];
                $this->finalizeRun($childRunId, $e->flowErrorCode === 'timeout' ? 'timeout' : 'error', null, $childError);
            } catch (\Throwable $e) {
                error_log('CloudFlowRunner: flow_call child ' . $childRunId . ' failed unexpectedly: ' . $e->getMessage());
                $childError = ['code' => 'node_failed', 'message' => 'The child flow run failed'];
                $this->finalizeRun($childRunId, 'error', null, $childError);
            }
        }

        if ($childError === null) {
            return ['status' => 'succeeded', 'result' => $childResult, 'runId' => $childRunId];
        }
        if ($failureMode === 'route') {
            return ['status' => 'failed', 'error' => $childError, 'runId' => $childRunId];
        }
        throw new CloudFlowNodeError(
            $childError['code'] === 'timeout' ? 'timeout' : 'node_failed', // the child spent the parent's deadline too
            "Node '{$node['id']}': child_flow_failed: flow '{$targetId}' {$childError['code']}: {$childError['message']}",
            $node['id']
        );
    }

    /**
     * Cross-app node (`native_app_request`): invoke any SoftN `.logic` or container backend route
     * owned by the same account as the flow. Supports `{{interpolation}}` in appId, path, query,
     * headers and body. The records the backend writes carry this run (`$runId`), as a response's do.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $data
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $flow
     * @return array<string, mixed>
     */
    private function runNativeAppRequest(array $node, array $data, array $scope, array $flow, string $userId, ?string $runId = null): array
    {
        if ($this->apps === null || $this->nativeApps === null) {
            throw new CloudFlowNodeError('runner_unavailable', "Node '{$node['id']}': native app calls are not configured on this server", $node['id']);
        }
        $ctx = $this->scopeToContext($scope);
        $rawAppRef = is_string($data['appId'] ?? null) ? trim($this->interpolateTemplate($data['appId'], $ctx)) : '';
        if ($rawAppRef === '') {
            $rawAppRef = is_string($flow['appId'] ?? null) ? (string) $flow['appId'] : '';
        }
        if ($rawAppRef === '') {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': select a target app (appId)", $node['id']);
        }
        $owner = (string) ($flow['ownerUserId'] ?? $userId);
        $targetApp = $this->apps->getApp($rawAppRef) ?? $this->apps->getAppBySlug($rawAppRef);
        if (!$targetApp || ($targetApp['ownerId'] ?? null) !== $owner) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': target app not found or owned by another account", $node['id']);
        }
        $targetAppId = (string) $targetApp['id'];
        $flowAppId = is_string($flow['appId'] ?? null) ? trim($flow['appId']) : '';
        if ($flowAppId !== '' && $targetAppId !== $flowAppId) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': app-scoped flow cannot invoke another application's backend (cross_app_denied)", $node['id']);
        }
        $project = $this->nativeApps->project($targetAppId);
        if (!$project || !NativeAppService::hasBackend($project)) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': target app has no hosted backend", $node['id']);
        }
        $method = strtoupper(trim($this->interpolateTemplate(is_string($data['method'] ?? null) ? $data['method'] : 'GET', $ctx)));
        $path = trim($this->interpolateTemplate(is_string($data['path'] ?? null) ? $data['path'] : '', $ctx));
        $decodedPath = rawurldecode($path);
        if (
            $path === ''
            || !str_starts_with($path, '/')
            || !str_starts_with($decodedPath, '/')
            || strlen($path) > 2048
            || strlen($decodedPath) > 2048
            || str_contains($path, '\\')
            || str_contains($decodedPath, '\\')
            || str_contains($path, '//')
            || str_contains($decodedPath, '//')
            || strpbrk($path, '?#;') !== false
            || strpbrk($decodedPath, '?#;') !== false
            || preg_match('/%(?:2e|2f|5c|00|25|3f|23|3b)/i', $path) === 1
            || preg_match('/%[0-9a-f]{2}/i', $decodedPath) === 1
            || preg_match('#(?:^|/)\.\.?(?:/|$)#', $path) === 1
            || preg_match('#(?:^|/)\.\.?(?:/|$)#', $decodedPath) === 1
            || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || preg_match('/[\x00-\x1f\x7f]/', $decodedPath) === 1
        ) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': invalid backend path '{$path}'", $node['id']);
        }
        $path = $decodedPath;
        if (str_starts_with(strtolower($path), PluginService::SITE_ROUTE_PREFIX)) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': invalid backend path '{$path}'", $node['id']);
        }
        $query = array_key_exists('query', $data) ? $this->resolveDeep($data['query'], $scope) : [];
        $body = array_key_exists('body', $data) ? $this->resolveDeep($data['body'], $scope) : null;
        if (is_string($body) && $body !== '') {
            $decodedBody = json_decode($body, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $body = $decodedBody;
            }
        }
        $headersIn = is_array($data['headers'] ?? null) ? $this->resolveDeep($data['headers'], $scope) : [];
        $headers = [];
        if (is_array($headersIn)) {
            foreach ($headersIn as $k => $v) {
                if (!is_string($k) || !is_scalar($v)) continue;
                $lk = strtolower(trim($k));
                if ($lk === '' || str_starts_with($lk, 'x-formlogic-')) continue;
                $headers[$lk] = (string) $v;
            }
        }
        $identity = [
            'appId' => $targetAppId,
            'userId' => $owner,
            'roleId' => 'owner',
            'authenticated' => true,
            'via' => 'flow',
            'formlogic' => ['appId' => $targetAppId, 'userId' => $owner, 'roleId' => 'owner'],
        ];
        $groupAppIds = $this->apps->sharedDatabaseGroupAppIds($targetAppId);
        $subscriptions = $this->flowService->nativeRecordSubscriptionsForApps($groupAppIds, $runId);
        // The call asks for one of the site's workers: counted in its account's share of them.
        $this->nativeApps->ownedBy($targetAppId, $owner);
        try {
            if (NativeAppService::hasContainerBackend($project)) {
                if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], true)) {
                    throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': unsupported HTTP method '{$method}'", $node['id']);
                }
                $queryStr = is_string($query) ? ltrim($query, '?') : (is_array($query) ? http_build_query($query) : '');
                $bodyBase64 = '';
                if ($body !== null && !in_array($method, ['GET', 'HEAD'], true)) {
                    if (!isset($headers['content-type']) && is_array($body)) {
                        $headers['content-type'] = 'application/json';
                    }
                    $rawBody = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $bodyBase64 = base64_encode($rawBody);
                }
                // A flow has no request of its own to read the site's name from, so the backend is
                // told the address the site is configured with: the one a page of this app is
                // reached by, where its absolute links must point.
                $rawResult = $this->nativeApps->containerRequest($targetAppId, [
                    'method' => $method,
                    'path' => $path,
                    'query' => $queryStr,
                    'headers' => (object) $headers,
                    'bodyBase64' => $bodyBase64,
                    'client_ip' => '127.0.0.1',
                ] + NativeAppService::containerAddress($this->siteBaseUrl), $identity, (int) ($project['version'] ?? 0), $subscriptions);
                $decodedText = base64_decode($rawResult['bodyBase64'], true);
                $decodedText = is_string($decodedText) ? $decodedText : '';
                $parsed = json_decode($decodedText, true);
                $respBody = json_last_error() === JSON_ERROR_NONE ? $parsed : $decodedText;
                if ($this->recordEvents !== null) {
                    try { $this->nativeApps->dispatchRecordEvents($targetAppId, $this->recordEvents->for($targetAppId)); } catch (\Throwable) {}
                }
                return [
                    'status' => $rawResult['status'],
                    'ok' => $rawResult['status'] >= 200 && $rawResult['status'] < 300,
                    'body' => $respBody,
                    'headers' => $rawResult['headers'],
                    'appId' => $targetAppId,
                ];
            }
            if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true) || !preg_match('~^/api/[a-zA-Z0-9/_-]+$~D', $path)) {
                throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': SoftN .logic routes require GET/POST/PUT/DELETE under /api/...", $node['id']);
            }
            $nativeRes = $this->nativeApps->request($targetAppId, [
                'method' => $method,
                'path' => $path,
                'query' => (object) (is_array($query) ? $query : []),
                'body' => $body !== null ? $body : (object) [],
                'headers' => (object) ['authorization' => (string) ($headers['authorization'] ?? ''), 'idempotency-key' => (string) ($headers['idempotency-key'] ?? '')],
                'client_ip' => '127.0.0.1',
                'photos' => false,
            ], $identity, $subscriptions, (int) ($project['version'] ?? 0));
            if ($this->recordEvents !== null) {
                try { $this->nativeApps->dispatchRecordEvents($targetAppId, $this->recordEvents->for($targetAppId)); } catch (\Throwable) {}
            }
            $status = (int) ($nativeRes['status'] ?? 500);
            return [
                'status' => $status,
                'ok' => $status >= 200 && $status < 300,
                'body' => $nativeRes['body'] ?? null,
                'appId' => $targetAppId,
            ];
        } catch (CloudFlowNodeError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': " . $e->getMessage(), $node['id']);
        }
    }

    /**
     * Cross-app database node (`native_record_action`): list, read, create, update, or delete rows
     * in any SoftN app's SQLite database owned by the same account (follows shared DB links and
     * hides sensitive columns via NativeRecordStore). A write carries this run (`$runId`), so the
     * flows it starts are the run's children and a flow bound to its own table ends at the depth limit.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $data
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $flow
     * @return array<string, mixed>
     */
    private function runNativeRecordAction(array $node, array $data, array $scope, array $flow, string $userId, ?string $runId = null): array
    {
        if ($this->apps === null || $this->nativeApps === null) {
            throw new CloudFlowNodeError('runner_unavailable', "Node '{$node['id']}': native database actions are not configured on this server", $node['id']);
        }
        $ctx = $this->scopeToContext($scope);
        $rawAppRef = is_string($data['appId'] ?? null) ? trim($this->interpolateTemplate($data['appId'], $ctx)) : '';
        if ($rawAppRef === '') {
            $rawAppRef = is_string($flow['appId'] ?? null) ? (string) $flow['appId'] : '';
        }
        if ($rawAppRef === '') {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': select a target app (appId)", $node['id']);
        }
        $owner = (string) ($flow['ownerUserId'] ?? $userId);
        $targetApp = $this->apps->getApp($rawAppRef) ?? $this->apps->getAppBySlug($rawAppRef);
        if (!$targetApp || ($targetApp['ownerId'] ?? null) !== $owner) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': target app not found or owned by another account", $node['id']);
        }
        $targetAppId = (string) $targetApp['id'];
        $flowAppId = is_string($flow['appId'] ?? null) ? trim($flow['appId']) : '';
        if ($flowAppId !== '' && $targetAppId !== $flowAppId && !in_array($targetAppId, $this->apps->sharedDatabaseGroupAppIds($flowAppId), true)) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': app-scoped flow cannot access another application's database (cross_app_denied)", $node['id']);
        }
        $table = is_string($data['table'] ?? null) ? trim($this->interpolateTemplate($data['table'], $ctx)) : '';
        $operation = strtolower(trim(is_string($data['operation'] ?? null) ? $this->interpolateTemplate($data['operation'], $ctx) : 'list'));
        if ($table === '') {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': select a database table", $node['id']);
        }
        try {
            if ($operation === 'list') {
                $opts = [];
                if (isset($data['q']) && is_string($data['q']) && $data['q'] !== '') {
                    $opts['q'] = $this->interpolateTemplate($data['q'], $ctx);
                }
                if (isset($data['limit']) && is_numeric($data['limit'])) {
                    $opts['limit'] = max(1, min((int) $data['limit'], 250));
                }
                if (isset($data['filter'])) {
                    $opts['filter'] = $this->resolveDeep($data['filter'], $scope);
                }
                $offset = isset($data['offset']) && is_numeric($data['offset']) ? max(0, (int) $data['offset']) : 0;
                $res = $this->nativeApps->records($targetAppId, $table, $offset, null, $opts);
                $rows = is_array($res['rows'] ?? null) ? $res['rows'] : [];
                return [
                    'table' => $table,
                    'rows' => $rows,
                    'count' => count($rows),
                    'total' => (int) ($res['total'] ?? count($rows)),
                    'first' => $rows[0] ?? null,
                    'found' => count($rows) > 0,
                    'appId' => $targetAppId,
                ];
            }
            if (!in_array($operation, ['read', 'create', 'update', 'delete'], true)) {
                throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': unsupported operation '{$operation}' (use list, read, create, update, or delete)", $node['id']);
            }
            $input = ['table' => $table, 'action' => $operation];
            if (array_key_exists('key', $data) && $data['key'] !== null) {
                $input['key'] = $this->resolveDeep($data['key'], $scope);
            }
            if (array_key_exists('values', $data) && $data['values'] !== null) {
                $input['values'] = $this->resolveDeep($data['values'], $scope);
            }
            if ($operation === 'update' || $operation === 'delete') {
                // Auto-read latest revision if caller omitted it so flow updates/deletes stay ergonomic.
                if (empty($data['revision']) && isset($input['key'])) {
                    $current = $this->nativeApps->manageRecord($targetAppId, ['table' => $table, 'action' => 'read', 'key' => $input['key']]);
                    $input['revision'] = $current['record']['revision'] ?? null;
                } elseif (isset($data['revision'])) {
                    $input['revision'] = is_string($data['revision']) ? $this->interpolateTemplate($data['revision'], $ctx) : $data['revision'];
                }
            }
            $groupAppIds = $this->apps->sharedDatabaseGroupAppIds($targetAppId);
            $subscriptions = $operation === 'read' ? [] : $this->flowService->nativeRecordSubscriptionsForApps($groupAppIds, $runId);
            $res = $this->nativeApps->manageRecord($targetAppId, $input, $subscriptions);
            if ($operation !== 'read' && $this->recordEvents !== null) {
                try { $this->nativeApps->dispatchRecordEvents($targetAppId, $this->recordEvents->for($targetAppId)); } catch (\Throwable) {}
            }
            return $res + ['table' => $table, 'appId' => $targetAppId];
        } catch (CloudFlowNodeError $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CloudFlowNodeError('node_failed', "Node '{$node['id']}': " . $e->getMessage(), $node['id']);
        }
    }

    private function finalizeRun(string $runId, string $status, mixed $result, ?array $error): void
    {
        // A value JSON cannot carry (bytes that are not UTF-8, nesting past the encoder's depth)
        // must not stop the terminal write: json_encode would answer false, the JSON column
        // would refuse it, and the run would stay 'running' with its work already done. The
        // part that cannot be encoded is replaced; a run with nothing storable keeps no result.
        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $resultJson = $status === 'done' ? json_encode($result, $flags) : null;
        $errorJson = $error !== null ? json_encode($error, $flags) : null;
        $this->mysql->prepare("
            UPDATE flow_run_logs
            SET status = :s, result_json = :result, error_json = :error, finished_at = NOW()
            WHERE id = :id
        ")->execute([
            's' => $status,
            'result' => is_string($resultJson) ? $resultJson : null,
            'error' => is_string($errorJson) ? $errorJson : null,
            'id' => $runId,
        ]);
        // Canonical outcome event (extensible-flows plan §9) — idempotent, never throws.
        $this->flowService->emitRunOutcome($runId);
    }

    private function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
