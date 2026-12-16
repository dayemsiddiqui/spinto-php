import { describe, expect, it } from 'vitest';
import { attemptTiming } from './attemptTiming';
import { completedRun, into } from './testing/fixtures';

function step(...times: [number, number][]) {
    const detail = completedRun();
    const entry = detail.entries.find((item) => item.id === 'step:provision workspace')!;
    entry.tries = times.length;
    entry.attempts = times.map(([start, end], i) => ({
        ...entry.attempts[0]!,
        number: i + 1,
        startedAt: into(detail, start),
        finishedAt: { state: 'value', value: into(detail, end) },
    }));

    return entry;
}

describe('attempt timing', () => {
    it('orders the tries by start without changing the inspector order and treats touching boundaries as sequential', () => {
        const entry = step([0, 2], [2, 3], [5, 6]);
        entry.attempts.reverse();
        const timing = attemptTiming(entry);

        expect(timing.label).toBe('Sequential');
        expect(timing.tries.map((attempt) => attempt.number)).toEqual([1, 2, 3]);
        expect(entry.attempts[0]!.number).toBe(3);
    });

    it('distinguishes simultaneous tries from a mix of overlap and retries', () => {
        expect(attemptTiming(step([0, 5], [1, 3], [2, 6])).label).toBe('Parallel');
        expect(attemptTiming(step([0, 2], [1, 3], [5, 6])).label).toBe('Partly parallel');
    });

    it('does not draw or infer order from partial or invalid times', () => {
        const entry = step([0, 1], [2, 3]);
        entry.attempts[1]!.finishedAt = { state: 'notYet' };
        expect(attemptTiming(entry)).toEqual({ label: 'Timing incomplete', tries: [] });
        expect(attemptTiming(step([0, 2], [3, 1])).label).toBe('Timing incomplete');
    });

    it('leaves interrupted work outside the runtime try count', () => {
        const entry = step([0, 2], [3, 4]);
        entry.attempts.push({ ...entry.attempts[0]!, outcome: 'interrupted' });
        expect(attemptTiming(entry).label).toBe('Sequential');
    });
});
