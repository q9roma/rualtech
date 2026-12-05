/** Full conversation snapshots are append-only. A delayed shorter snapshot cannot erase turns. */
export function acceptHistorySnapshot<T>(cache: Map<string, {sequence:number; turns:T[]}>, id:string, turns:T[], sequence:number):T[] {
    const previous=cache.get(id);
    if(previous && (sequence<previous.sequence || turns.length<previous.turns.length)) {
        // Local diagnostics only: no message text, identifiers, URLs or external telemetry.
        console.debug('[catalog-history] snapshot ignored', {
            reason:sequence<previous.sequence?'older-request':'shorter-history',
            received:turns.length, retained:previous.turns.length,
            sequence, previousSequence:previous.sequence,
        });
        return previous.turns;
    }
    cache.set(id,{sequence,turns});
    return turns;
}
