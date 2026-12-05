import type { ProviderProgress } from './catalog-provider-progress';
/** Timing is supplied by the execution API, never by pending-message storage. */
export type TimedExecution = {
    id: string; conversation_id: string; status: string; terminal: boolean; provider_progress?: ProviderProgress | null;
    created_at?: string | null; queued_at?: string | null; started_at?: string | null;
    finished_at?: string | null; expires_at?: number | string | null; server_now?: string | null;
};
export type ExecutionTiming = { execution: TimedExecution; serverNow: number; receivedAt: number };
export type ExecutionClock = { phase: 'queued' | 'running' | 'terminal' | 'verifying'; seconds: number | null };
const terminals = new Set(['completed', 'cancelled', 'failed', 'expired']);
const timestamp = (value?: string | null) => value ? Date.parse(value) : NaN;
const deadline = (value: TimedExecution['expires_at']) => typeof value === 'number' ? value * 1000 : timestamp(value);
export const executionIsTerminal = (value: TimedExecution) => value.terminal || terminals.has(value.status);

/** Capture at response receipt. HTTP Date corrects client clock skew when server_now is absent. */
export function captureExecutionTiming(execution: TimedExecution, httpDate?: string | null,
    receivedAt = performance.now(), localNow = Date.now()): ExecutionTiming {
    const apiNow = timestamp(execution.server_now), headerNow = timestamp(httpDate);
    return { execution: {...execution}, receivedAt,
        serverNow: Number.isFinite(apiNow) ? apiNow : Number.isFinite(headerNow) ? headerNow : localNow };
}

/** Merge only matching IDs; delayed nonterminal responses cannot restart a finished execution. */
export function acceptExecutionTiming(previous: ExecutionTiming | undefined, next: ExecutionTiming): ExecutionTiming {
    if (!previous || previous.execution.id !== next.execution.id || previous.execution.conversation_id !== next.execution.conversation_id) return next;
    if (executionIsTerminal(previous.execution)) return previous;
    if (next.receivedAt < previous.receivedAt) return previous;
    if (Number.isFinite(timestamp(previous.execution.started_at)) && !executionIsTerminal(next.execution)
        && ['queued', 'reserved'].includes(next.execution.status)) return previous;
    return next;
}

export function readExecutionClock(sample: ExecutionTiming | undefined, conversation: string, id: string,
    now = performance.now()): ExecutionClock {
    if (!sample || sample.execution.id !== id || sample.execution.conversation_id !== conversation) return {phase:'verifying', seconds:null};
    const run = sample.execution, terminal = executionIsTerminal(run);
    const age = Math.max(0, now - sample.receivedAt), serverNow = sample.serverNow + age;
    const queued = ['reserved', 'queued'].includes(run.status);
    const start = timestamp(queued ? run.queued_at ?? run.created_at : run.started_at);
    const end = timestamp(run.finished_at), expires = deadline(run.expires_at);
    // A clock is not proof of liveness. After missed polls or expiry, ask for verification.
    const stale = age > 15000 || (Number.isFinite(expires) && serverNow >= expires);
    const phase = terminal ? 'terminal' : stale || !['reserved','queued','running','cancel_requested'].includes(run.status) ? 'verifying' : queued ? 'queued' : 'running';
    const until = terminal ? end : Math.min(serverNow, sample.serverNow + 15000, Number.isFinite(expires) ? expires : Infinity);
    return {phase, seconds: Number.isFinite(start) && Number.isFinite(until) ? Math.max(0, Math.floor((until-start)/1000)) : null};
}
