import type { Entry } from '../../contracts/spinto';

/** Compare the tries counted by the activity, independently of other steps in its parallel group. */
export function attemptTiming(entry: Entry) {
    const tries = entry.attempts
        .filter((attempt) => attempt.outcome !== 'interrupted')
        .flatMap(({ startedAt, finishedAt, number, outcome }) => {
            if (!startedAt || finishedAt.state !== 'value') return [];
            const start = Date.parse(startedAt);
            const end = Date.parse(finishedAt.value);

            return end >= start ? [{ number, outcome, start, end }] : [];
        })
        .sort((a, b) => a.start - b.start || a.number - b.number);

    // Replay can include a try still in progress. Older stores may have only a count.
    if (tries.length !== entry.tries || tries.length < 2 || new Set(tries.map((attempt) => attempt.number)).size !== entry.tries) {
        return { label: 'Timing incomplete', tries: [] };
    }

    const overlap = tries.some((attempt, i) => i > 0 && attempt.start < tries[i - 1]!.end);
    const lastStart = tries.at(-1)!.start;
    const allOverlap = tries.every((attempt) => attempt.end > lastStart);

    return { label: !overlap ? 'Sequential' : allOverlap ? 'Parallel' : 'Partly parallel', tries };
}
