import {useEffect, useState} from 'react';
import {readExecutionClock, type ExecutionTiming} from '../lib/catalog-execution-clock';

/** The selected server sample changes on every poll and when switching conversations. */
export function useCatalogExecutionClock(sample: ExecutionTiming | undefined, conversation: string, id: string) {
    const [now, setNow] = useState(() => performance.now());
    useEffect(() => {
        setNow(performance.now());
        const timer = window.setInterval(() => setNow(performance.now()), 1000);
        return () => window.clearInterval(timer);
    }, [sample, conversation, id]);
    return readExecutionClock(sample, conversation, id, Math.max(now, sample?.receivedAt ?? now));
}
