import { describe, expect, it, vi } from 'vitest';
import { defaultRunTimeoutMs, executeFlow, validateWorkflowGraph } from './flowExecutor';
import type { FlowExecutorDeps } from './nodes';
import type { WorkflowGraph } from '../../types/flows';

// v0 browser executor (docs/FORMLOGIC_FLOWS.md §4): topological interpretation of the
// restricted node set, condition branch routing via sourceHandle, invalid_flow on unknown
// node types, and the per-run timeout. All capabilities are injected (FlowExecutorDeps),
// so no ZIPP engine worker / network / store is needed here.

function fakeDeps(overrides: Partial<FlowExecutorDeps> = {}): FlowExecutorDeps {
  return {
    evaluateBoolean: vi.fn(async () => true),
    evaluateExpression: vi.fn(async () => null),
    listResponses: vi.fn(async () => []),
    submitResponse: vi.fn(async () => ({ id: 'resp-1' })),
    updateResponse: vi.fn(async () => ({ id: 'resp-1' })),
    connectorRequest: vi.fn(async () => ({ ok: true })),
    ...overrides,
  };
}

describe('validateWorkflowGraph', () => {
  it('accepts a well-formed graph and rejects shape violations', () => {
    expect(validateWorkflowGraph({ nodes: [{ id: 'a', type: 'input' }], edges: [] })).toBeNull();
    expect(validateWorkflowGraph(null)).toMatch(/nodes/);
    expect(validateWorkflowGraph({ nodes: [{ id: '', type: 'input' }], edges: [] })).toMatch(/valid id/);
    expect(
      validateWorkflowGraph({ nodes: [{ id: 'a', type: 'input' }, { id: 'a', type: 'output' }], edges: [] })
    ).toMatch(/Duplicate/);
    expect(
      validateWorkflowGraph({ nodes: [{ id: 'a', type: 'input' }], edges: [{ source: 'a', target: 'ghost' }] })
    ).toMatch(/missing node/);
  });

  it('validates optional graph-v2 edge ids: string, non-empty, unique', () => {
    const nodes = [{ id: 'a', type: 'input' }, { id: 'b', type: 'output' }];
    expect(validateWorkflowGraph({ nodes, edges: [{ id: 'e1', source: 'a', target: 'b' }] })).toBeNull();
    expect(validateWorkflowGraph({ nodes, edges: [{ id: '', source: 'a', target: 'b' }] })).toMatch(/invalid id/);
    expect(validateWorkflowGraph({ nodes, edges: [{ id: 7, source: 'a', target: 'b' }] })).toMatch(/invalid id/);
    expect(
      validateWorkflowGraph({
        nodes,
        edges: [
          { id: 'dup', source: 'a', target: 'b' },
          { id: 'dup', source: 'a', target: 'b', sourceHandle: 'x' },
        ],
      })
    ).toMatch(/Duplicate flow edge id/);
    // Mixed: some edges with ids, some without — legal during migration.
    expect(
      validateWorkflowGraph({ nodes, edges: [{ id: 'e1', source: 'a', target: 'b' }, { source: 'a', target: 'b' }] })
    ).toBeNull();
  });
});

describe('executeFlow — service_action (§7.6 paired-Desktop leg)', () => {
  const svcGraph = (data: Record<string, unknown>): WorkflowGraph => ({
    nodes: [
      { id: 'in', type: 'input' },
      { id: 'svc', type: 'service_action', data },
      { id: 'out', type: 'output' },
    ],
    edges: [
      { source: 'in', target: 'svc' },
      { source: 'svc', target: 'out' },
    ],
  });
  const svcData = {
    definitionId: 'openai-api',
    actionId: 'chat.complete',
    connection: 'openai-platform',
    input: { prompt: '$inputs.q' },
    timeoutMs: 45000,
  };

  it('refuses with the actionable desktop diagnostic when no invoker is wired', async () => {
    // Contexts without a paired same-machine Desktop keep the typed refusal —
    // a precise, actionable message (extensible-flows plan §15.5), never a silent skip.
    const outcome = await executeFlow(svcGraph(svcData), { deps: fakeDeps() });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('node_failed');
    expect(outcome.error?.message).toMatch(/Service Platform support/);
    expect(outcome.error?.nodeId).toBe('svc');
  });

  it('invokes the dispatcher-wired Desktop leg with resolved input and returns the output', async () => {
    const invokeServiceAction = vi.fn(async () => ({ ok: true as const, output: { choices: ['hi'] } }));
    const outcome = await executeFlow(svcGraph(svcData), {
      inputs: { q: 'hello' },
      deps: fakeDeps({ invokeServiceAction }),
    });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toEqual({ choices: ['hi'] });
    expect(invokeServiceAction).toHaveBeenCalledWith(
      expect.objectContaining({
        definitionId: 'openai-api',
        actionId: 'chat.complete',
        connection: 'openai-platform',
        input: { prompt: 'hello' },
        timeoutMs: 45000,
      }),
    );
  });

  it('degrades an unreachable Desktop to the SAME typed refusal (remote browsers unchanged)', async () => {
    const invokeServiceAction = vi.fn(async () => ({
      ok: false as const,
      code: 'connector_unavailable',
      message: 'FormLogic Desktop is not reachable.',
      desktopUnreachable: true,
    }));
    const outcome = await executeFlow(svcGraph(svcData), { deps: fakeDeps({ invokeServiceAction }) });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.message).toMatch(/service_action requires a paired desktop runtime/);
  });

  it("surfaces host refusals as the desktop runner's `code: detail` message shape", async () => {
    const invokeServiceAction = vi.fn(async () => ({
      ok: false as const,
      code: 'input_invalid',
      message: "input.prompt: expected type 'string'",
    }));
    const outcome = await executeFlow(svcGraph(svcData), { deps: fakeDeps({ invokeServiceAction }) });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('node_failed');
    expect(outcome.error?.message).toBe("Node 'svc': input_invalid: input.prompt: expected type 'string'");
  });

  it('rejects incomplete node data as invalid_flow before any invocation', async () => {
    const invokeServiceAction = vi.fn();
    const outcome = await executeFlow(
      svcGraph({ definitionId: 'openai-api' }),
      { deps: fakeDeps({ invokeServiceAction }) },
    );
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('invalid_flow');
    expect(invokeServiceAction).not.toHaveBeenCalled();
  });
});

describe('executeFlow — flow_call (awaited composition v1)', () => {
  const routedGraph: WorkflowGraph = {
    nodes: [
      { id: 'in', type: 'input' },
      { id: 'call', type: 'flow_call', data: { flowId: 'child-1', failureMode: 'route', input: { n: '$inputs.n' } } },
      { id: 'ok', type: 'template', data: { template: 'child said {{nodes.call.result.msg}}' } },
      { id: 'bad', type: 'template', data: { template: 'child failed: {{nodes.call.error.code}}' } },
      { id: 'out', type: 'output' },
    ],
    edges: [
      { source: 'in', target: 'call' },
      { source: 'call', target: 'ok', sourceHandle: 'success' },
      { source: 'call', target: 'bad', sourceHandle: 'failure' },
      { source: 'ok', target: 'out' },
      { source: 'bad', target: 'out' },
    ],
  };

  it('routes the success handle with the child result and threads inputs/ancestry', async () => {
    const invokeChildFlow = vi.fn(async () => ({ status: 'done' as const, result: { msg: 'hi' }, runId: 'run-1' }));
    const outcome = await executeFlow(routedGraph, {
      inputs: { n: 7 },
      deps: fakeDeps({ invokeChildFlow }),
      callStack: ['parent-1'],
    });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toBe('child said hi');
    expect(invokeChildFlow).toHaveBeenCalledWith(
      expect.objectContaining({ targetFlowId: 'child-1', inputs: { n: 7 }, callNodeId: 'call', callStack: ['parent-1'] }),
    );
  });

  it("failureMode 'route' sends the structured child error down the failure handle", async () => {
    const invokeChildFlow = vi.fn(async () => ({
      status: 'error' as const,
      error: { code: 'node_failed', message: 'boom' },
      runId: 'run-2',
    }));
    const outcome = await executeFlow(routedGraph, { deps: fakeDeps({ invokeChildFlow }), callStack: ['parent-1'] });
    expect(outcome.status).toBe('done'); // the PARENT succeeds — the failure path handled it
    expect(outcome.result).toBe('child failed: node_failed');
  });

  it("failureMode 'fail-parent' (default) fails the run with child_flow_failed", async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'call', type: 'flow_call', data: { flowId: 'child-1' } },
        { id: 'out', type: 'output' },
      ],
      edges: [
        { source: 'in', target: 'call' },
        { source: 'call', target: 'out', sourceHandle: 'success' },
      ],
    };
    const invokeChildFlow = vi.fn(async () => ({
      status: 'error' as const,
      error: { code: 'timeout', message: 'child ran out of time' },
    }));
    const outcome = await executeFlow(graph, { deps: fakeDeps({ invokeChildFlow }), callStack: ['parent-1'] });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.message).toMatch(/child_flow_failed/);
    expect(outcome.error?.message).toMatch(/timeout/);
    expect(outcome.error?.nodeId).toBe('call');
  });

  it('refuses typed when the context has no child invoker or ancestry', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'call', type: 'flow_call', data: { flowId: 'child-1' } },
      ],
      edges: [{ source: 'in', target: 'call' }],
    };
    // No invokeChildFlow dep at all (e.g. workspace Test Run v1).
    const noDep = await executeFlow(graph, { deps: fakeDeps(), callStack: ['parent-1'] });
    expect(noDep.status).toBe('error');
    expect(noDep.error?.message).toMatch(/not available in this context/);
    // Invoker present but no ancestry seed (a context that cannot host children).
    const invokeChildFlow = vi.fn(async () => ({ status: 'done' as const, result: null }));
    const noStack = await executeFlow(graph, { deps: fakeDeps({ invokeChildFlow }) });
    expect(noStack.status).toBe('error');
    expect(invokeChildFlow).not.toHaveBeenCalled();
  });

  it('a missing flowId is invalid_flow', async () => {
    const graph: WorkflowGraph = {
      nodes: [{ id: 'call', type: 'flow_call' }],
      edges: [],
    };
    const outcome = await executeFlow(graph, { deps: fakeDeps(), callStack: ['p'] });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('invalid_flow');
  });
});

describe('executeFlow — parallel edges between the same two nodes', () => {
  it('a condition with BOTH branches wired to one node passes a plain upstream (only the taken edge counts)', async () => {
    // Regression (extensible-flows plan §3.1): activation used to be keyed `${source}→${target}`,
    // so the UNTAKEN branch shared the taken branch's key and the target saw a merged
    // `{cond: value}` map instead of the plain value.
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'check', type: 'condition', data: { expr: 'true' } },
        { id: 'join', type: 'output' },
      ],
      edges: [
        { source: 'in', target: 'check' },
        { source: 'check', target: 'join', sourceHandle: 'true' },
        { source: 'check', target: 'join', sourceHandle: 'false' },
      ],
    };
    const deps = fakeDeps({ evaluateBoolean: vi.fn(async () => true) });
    const outcome = await executeFlow(graph, { deps });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toBe(true); // the condition's own output, NOT { check: true }
    expect(outcome.nodesExecuted).toBe(3);
  });

  it('two genuinely-activated parallel edges from one source still converge as a merged map', async () => {
    // Convergence semantics are unchanged: multiple ACTIVATED incoming wires merge keyed by
    // source node id (parallel duplicates from one source dedupe into that one key).
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'tpl', type: 'template', data: { template: 'x' } },
        { id: 'join', type: 'output' },
      ],
      edges: [
        { source: 'in', target: 'tpl' },
        { id: 'p1', source: 'tpl', target: 'join' },
        { id: 'p2', source: 'tpl', target: 'join', sourceHandle: 'out' },
      ],
    };
    const outcome = await executeFlow(graph, { deps: fakeDeps() });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toEqual({ tpl: 'x' });
  });
});

describe('executeFlow — condition routing', () => {
  const graph: WorkflowGraph = {
    nodes: [
      { id: 'in', type: 'input' },
      { id: 'check', type: 'condition', data: { expr: 'inputs.flag' } },
      { id: 'yes', type: 'template', data: { template: 'took true ({{inputs.name}})' } },
      { id: 'no', type: 'template', data: { template: 'took false' } },
      { id: 'out', type: 'output' },
    ],
    edges: [
      { source: 'in', target: 'check' },
      { source: 'check', target: 'yes', sourceHandle: 'true' },
      { source: 'check', target: 'no', sourceHandle: 'false' },
      { source: 'yes', target: 'out' },
      { source: 'no', target: 'out' },
    ],
  };

  it('follows the true branch when the sandboxed condition is true', async () => {
    const deps = fakeDeps({
      evaluateBoolean: vi.fn(async (_expr, ctx) => !!(ctx.inputs as { flag?: unknown }).flag),
    });
    const outcome = await executeFlow(graph, { inputs: { flag: true, name: 'Alex' }, deps });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toBe('took true (Alex)');
    expect(outcome.nodesExecuted).toBe(4); // in, check, yes, out — 'no' pruned
  });

  it('follows the false branch when the condition is false', async () => {
    const deps = fakeDeps({
      evaluateBoolean: vi.fn(async (_expr, ctx) => !!(ctx.inputs as { flag?: unknown }).flag),
    });
    const outcome = await executeFlow(graph, { inputs: { flag: false }, deps });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toBe('took false');
  });
});

describe('executeFlow — nodes', () => {
  it('template node interpolates event/inputs paths', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'tpl', type: 'template', data: { template: 'Hi {{event.data.callerName}} / {{inputs.x}}' } },
      ],
      edges: [{ source: 'in', target: 'tpl' }],
    };
    const outcome = await executeFlow(graph, {
      inputs: { x: 7 },
      event: { data: { callerName: 'Alex' } },
      deps: fakeDeps(),
    });
    expect(outcome.status).toBe('done');
    expect(outcome.result).toBe('Hi Alex / 7');
  });

  it('formlogic_submit_response submits resolved answers through the injected api', async () => {
    const submitResponse = vi.fn(async () => ({ id: 'resp-42' }));
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        {
          id: 'submit',
          type: 'formlogic_submit_response',
          data: { form: 'form-1', answers: { phone: '$inputs.callerPhone', note: 'from flow' } },
        },
        { id: 'out', type: 'output' },
      ],
      edges: [
        { source: 'in', target: 'submit' },
        { source: 'submit', target: 'out' },
      ],
    };
    const outcome = await executeFlow(graph, {
      inputs: { callerPhone: '+61400000000' },
      deps: fakeDeps({ submitResponse }),
    });
    expect(outcome.status).toBe('done');
    expect(submitResponse).toHaveBeenCalledWith('form-1', { phone: '+61400000000', note: 'from flow' });
    expect(outcome.result).toEqual({ id: 'resp-42' }); // output passes upstream through
  });

  it('formlogic_submit_response names the run it writes for, so the runs the record starts are its children', async () => {
    const submitResponse = vi.fn(async () => ({ id: 'resp-43' }));
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'submit', type: 'formlogic_submit_response', data: { form: 'form-1', answers: { note: 'again' } } },
      ],
      edges: [{ source: 'in', target: 'submit' }],
    };
    const outcome = await executeFlow(graph, { inputs: {}, deps: fakeDeps({ submitResponse }), runId: 'run-7' });
    expect(outcome.status).toBe('done');
    expect(submitResponse).toHaveBeenCalledWith('form-1', { note: 'again' }, { flowRunId: 'run-7' });
  });

  it('a write to an app names the run it is made for too, so a flow cannot start itself for ever', async () => {
    const nativeRecordAction = vi.fn(async () => ({ record: { id: 1 } }));
    const nativeAppRequest = vi.fn(async () => ({ status: 200, ok: true, body: {} }));
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'write', type: 'native_record_action', data: { appId: 'app-1', table: 'loads', operation: 'create', values: { crop: 'Oats' } } },
        { id: 'call', type: 'native_app_request', data: { appId: 'app-1', method: 'POST', path: '/api/touch' } },
      ],
      edges: [{ source: 'in', target: 'write' }, { source: 'write', target: 'call' }],
    };
    const outcome = await executeFlow(graph, { inputs: {}, deps: fakeDeps({ nativeRecordAction, nativeAppRequest }), runId: 'run-7' });
    expect(outcome.status).toBe('done');
    expect(nativeRecordAction).toHaveBeenCalledWith(expect.objectContaining({ table: 'loads', flowRunId: 'run-7' }));
    expect(nativeAppRequest).toHaveBeenCalledWith(expect.objectContaining({ path: '/api/touch', flowRunId: 'run-7' }));
    // A test run has no run log to name.
    await executeFlow(graph, { inputs: {}, deps: fakeDeps({ nativeRecordAction, nativeAppRequest }) });
    expect(nativeRecordAction).toHaveBeenLastCalledWith(expect.not.objectContaining({ flowRunId: expect.anything() }));
  });

  it('an unknown node type fails the run with invalid_flow naming the node', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'mystery', type: 'quantum_entangle' },
      ],
      edges: [{ source: 'in', target: 'mystery' }],
    };
    const outcome = await executeFlow(graph, { deps: fakeDeps() });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('invalid_flow');
    expect(outcome.error?.nodeId).toBe('mystery');
    expect(outcome.error?.message).toContain('quantum_entangle');
    expect(outcome.error?.message).toContain('mystery');
  });

  it('a throwing node yields node_failed with the node id', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'boom', type: 'connector_request', data: { connectorId: 'aokie', command: 'sms.send' } },
      ],
      edges: [{ source: 'in', target: 'boom' }],
    };
    const outcome = await executeFlow(graph, {
      deps: fakeDeps({ connectorRequest: vi.fn(async () => { throw new Error('no dongle'); }) }),
      // Declared so the throw under test comes from the connector dispatch itself, not the
      // capability gate (see nodes.test.ts for the capability_denied cases).
      capabilities: ['connector.aokie.sms.send'],
    });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('node_failed');
    expect(outcome.error?.message).toContain('no dongle');
  });

  it('http_request outside the allow-list is capability_denied', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'req', type: 'http_request', data: { url: 'https://evil.example.com/exfil' } },
      ],
      edges: [{ source: 'in', target: 'req' }],
    };
    const outcome = await executeFlow(graph, { deps: fakeDeps() });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('capability_denied');
    expect(outcome.error?.nodeId).toBe('req');
  });
});

describe('executeFlow — limits', () => {
  it('enforces the per-run timeout (a hung node cannot outlive the deadline)', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'stuck', type: 'logic_block', data: { expr: 'while(true){}' } },
      ],
      edges: [{ source: 'in', target: 'stuck' }],
    };
    const outcome = await executeFlow(graph, {
      timeoutMs: 250, // schema minimum
      deps: fakeDeps({ evaluateExpression: vi.fn(() => new Promise(() => { /* never resolves */ })) }),
    });
    expect(outcome.status).toBe('timeout');
    expect(outcome.error?.code).toBe('timeout');
  });

  it('a cyclic graph is invalid_flow', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'a', type: 'template', data: { template: 'x' } },
        { id: 'b', type: 'template', data: { template: 'y' } },
      ],
      edges: [
        { source: 'a', target: 'b' },
        { source: 'b', target: 'a' },
      ],
    };
    const outcome = await executeFlow(graph, { deps: fakeDeps() });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('invalid_flow');
    expect(outcome.error?.message).toMatch(/cycle/i);
  });

  it('an external abort maps to cancelled, not timeout', async () => {
    const controller = new AbortController();
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'slow', type: 'logic_block', data: { expr: '1' } },
      ],
      edges: [{ source: 'in', target: 'slow' }],
    };
    const deps = fakeDeps({
      evaluateExpression: vi.fn(() => new Promise(() => { /* hangs until aborted */ })),
    });
    const run = executeFlow(graph, { timeoutMs: 60_000, deps, signal: controller.signal });
    controller.abort();
    const outcome = await run;
    expect(outcome.status).toBe('cancelled');
    expect(outcome.error?.code).toBe('cancelled');
  });
});

describe('executeFlow — logic_block/condition per-node timeoutMs (docs §4)', () => {
  it('logic_block: a declared timeoutMs shorter than the flow deadline FAILS the flow, not a silent null result', async () => {
    // Regression guard for the actual bug: previously `evaluateExpression` was called with
    // NO budget (2 args), so the sandbox's own internal default budget fired early and
    // swallowed to `null` well before this node-level race ever got a chance to fire. This
    // fake reproduces exactly that pre-fix call shape (budgetMs === undefined -> resolve
    // null immediately) vs. the fixed shape (budgetMs threaded through -> hangs past it),
    // so — unlike a fake that simply never resolves regardless of args — this test actually
    // fails if the budgetMs threading regresses, not just if the outer race is removed.
    const evaluateExpression = vi.fn((_expr: string, _ctx: Record<string, unknown>, budgetMs?: number) => {
      if (budgetMs === undefined) return Promise.resolve(null);
      return new Promise(() => { /* never resolves within the declared budget */ });
    });
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'lb', type: 'logic_block', data: { expr: 'neverResolves()', timeoutMs: 150 } },
      ],
      edges: [{ source: 'in', target: 'lb' }],
    };
    const outcome = await executeFlow(graph, {
      timeoutMs: 30_000, // generous flow deadline — the NODE's own 150ms must fire first
      deps: fakeDeps({ evaluateExpression }),
    });
    expect(evaluateExpression).toHaveBeenCalledWith('neverResolves()', expect.anything(), 150, 'javascript');
    expect(outcome.status).toBe('error');
    expect(outcome.error?.code).toBe('timeout');
    expect(outcome.error?.message).toMatch(/150ms/);
    expect(outcome.result).toBeUndefined();
  });

  it('condition: an evaluateBoolean rejection still fails the flow (unchanged fail-closed behavior)', async () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 'in', type: 'input' },
        { id: 'c', type: 'condition', data: { expr: 'x', timeoutMs: 300 } },
      ],
      edges: [{ source: 'in', target: 'c' }],
    };
    const outcome = await executeFlow(graph, {
      deps: fakeDeps({
        evaluateBoolean: vi.fn(async () => {
          throw new Error('condition budget exceeded');
        }),
      }),
    });
    expect(outcome.status).toBe('error');
    expect(outcome.error?.message).toMatch(/condition budget exceeded/);
  });
});

describe('defaultRunTimeoutMs — adaptive run deadline', () => {
  const graphWith = (types: string[]): WorkflowGraph => ({
    nodes: types.map((type, i) => ({ id: `n${i}`, type })),
    edges: [],
  });

  it('gives plain data/logic flows the standard 30s budget', () => {
    expect(defaultRunTimeoutMs(graphWith(['input', 'template', 'output']))).toBe(30000);
    expect(defaultRunTimeoutMs({ nodes: [], edges: [] })).toBe(30000);
    expect(defaultRunTimeoutMs(null)).toBe(30000);
  });

  it('gives flows containing AI/service nodes a 3-minute budget (browser LLM calls are slow)', () => {
    expect(defaultRunTimeoutMs(graphWith(['input', 'llm_chat', 'output']))).toBe(180000);
    expect(defaultRunTimeoutMs(graphWith(['stt_transcribe']))).toBe(180000);
    expect(defaultRunTimeoutMs(graphWith(['tts_speak']))).toBe(180000);
    expect(defaultRunTimeoutMs(graphWith(['image_gen']))).toBe(180000);
    expect(defaultRunTimeoutMs(graphWith(['browser_action']))).toBe(180000);
  });

  it('an explicit timeoutMs still always wins over the adaptive default', async () => {
    // A hanging llm_chat with an explicit tiny budget must time out at ~that budget,
    // proving the 3-minute default does not override explicit caller values.
    const deps = {
      evaluateBoolean: vi.fn(async () => true),
      evaluateExpression: vi.fn(async () => null),
      listResponses: vi.fn(async () => []),
      submitResponse: vi.fn(async () => ({})),
      updateResponse: vi.fn(async () => ({})),
      connectorRequest: vi.fn(async () => ({})),
      fetchFn: (() => new Promise(() => {})) as unknown as typeof fetch,
      resolveAiProvider: async () => ({ name: 'p', kind: 'custom' as const, url: 'https://x.test/v1/chat/completions', headers: {} }),
    } as unknown as FlowExecutorDeps;
    const graph: WorkflowGraph = {
      nodes: [{ id: 'a', type: 'llm_chat', data: { prompt: 'hi', provider: 'p1' } }],
      edges: [],
    };
    const started = Date.now();
    const outcome = await executeFlow(graph, { deps, timeoutMs: 200 });
    expect(outcome.status).toBe('timeout');
    expect(Date.now() - started).toBeLessThan(5000);
  });
});
