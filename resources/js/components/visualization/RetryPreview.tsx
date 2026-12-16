import type { Entry } from '../../contracts/spinto';
import { attemptTiming } from '../workflows/attemptTiming';
import { formatTries } from '../workflows/status';

/** Each bar uses the same clock, leaving the backoff between attempts visible. */
export function RetryPreview({ entry }: { entry: Entry }) {
    const { label, tries } = attemptTiming(entry);
    const start = tries[0]?.start ?? 0;
    const span = Math.max(1, ...tries.map((attempt) => attempt.end - start));
    const visible = tries.slice(-5);

    return (
        <div className="w-48 max-w-[calc(100vw-3rem)] space-y-2 p-0.5">
            <div>
                <p className="line-clamp-2 font-semibold break-all">{entry.name}</p>
                <p className="mt-0.5 text-zinc-300">{formatTries(entry.tries)} · <span className="text-white">{label}</span></p>
            </div>
            {tries.length === 0 ? (
                <p className="font-normal text-zinc-300">Some start or end times are missing.</p>
            ) : (
                <div className="grid grid-cols-[auto_1fr_auto] items-center gap-x-2.5 gap-y-1 tabular-nums">
                    {tries.length > visible.length && (
                        <span className="col-span-3 text-zinc-300">Showing the last {visible.length} tries</span>
                    )}
                    {visible.map((attempt) => {
                        const succeeded = attempt.outcome === 'succeeded';
                        const width = ((attempt.end - attempt.start) / span) * 100;
                        const left = ((attempt.start - start) / span) * 100;

                        return (
                            <div className="col-span-3 grid grid-cols-subgrid items-center" key={attempt.number}>
                                <span>Try {attempt.number}</span>
                                <span aria-hidden="true" className="relative h-1.5 rounded-full bg-white/15">
                                    <span
                                        className={`absolute inset-y-0 min-w-0.5 rounded-full ${succeeded ? 'bg-green-400' : attempt.outcome === 'failedWillRetry' ? 'bg-amber-400' : 'bg-red-400'}`}
                                        style={{ left: `min(${left}%, 100% - 2px)`, width: `${width}%` }}
                                    />
                                </span>
                                <span className="text-right text-zinc-200">{succeeded ? 'Succeeded' : 'Failed'}</span>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
