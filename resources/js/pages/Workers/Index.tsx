import { ActionCommands, BoundsNotice, ReadErrorCallout, useLiveReload, type Outcome } from '../../components/admin';
import { WorkersTable } from '../../components/workers/Workers';
import { ConnectionStatus, Mono, PageHeader } from '../../components/ui';
import type { Action, CloudLink, Known, Table, Workers } from '../../contracts/spinto';

/** The props `src/dashboard/handlers/observed.rs` renders. */
export type WorkersPageProps = {
    table: Table;
    pollSeconds: number;
    workers: Outcome<Workers>;
    /** `queue:restart`, `queue:pause` and `queue:continue`, as commands to run. */
    actions: Action[];
    cloud: Known<CloudLink>;
};

/** The queue worker processes that checked in with Spinto, and the commands that reach them (SPEC R26). */
export default function WorkersIndex({ table, pollSeconds, workers, actions, cloud }: WorkersPageProps) {
    const live = useLiveReload(['workers', 'actions'], pollSeconds);

    return (
        <>
            <PageHeader
                title="Workers"
                description="Worker processes and their latest compatibility heartbeats in Durable Workflow."
                actions={<ConnectionStatus state={live.state} updatedAt={live.updatedAt} intervalSeconds={live.intervalSeconds} reason={live.reason} />}
            />
            <div className="space-y-10">
                {workers.state === 'error' ? (
                    <ReadErrorCallout error={workers.error} />
                ) : (
                    <div className="space-y-6">
                        <BoundsNotice bounds={workers.value.bounds} />
                        <WorkersTable table={table} workers={workers.value} cloud={cloud} />
                    </div>
                )}

                <section aria-labelledby="worker-commands" className="max-w-2xl space-y-3">
                    <div className="space-y-1">
                        <h2 id="worker-commands" className="text-sm font-medium text-zinc-900 dark:text-white">
                            Commands
                        </h2>
                        <p className="text-sm text-zinc-500 dark:text-zinc-400">
                            Workers read <Mono>queue:restart</Mono> through the default cache store after finishing their current job.
                        </p>
                    </div>
                    <ActionCommands actions={actions} />
                </section>
            </div>
        </>
    );
}
