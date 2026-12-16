import { Badge, Button } from '../../kit';
import { ArrowPathIcon, LockClosedIcon, StopCircleIcon } from '../../kit/icons';
import type { ComponentType } from 'react';
import type { RunStatus } from '../../contracts/spinto';
import { hasEnded } from './status';

/** Read-only guidance for the host application. */
export function cliCommand(action: 'retry' | 'cancel', runId: string): string {
    return `Use your application’s Durable Workflow controls to ${action} run ${runId}.`;
}

/**
 * Retry and cancel, shown so people know where they would be, and disabled: Spinto never writes to
 * the workflow store. The host application owns these actions. The buttons stay
 * focusable (`aria-disabled`, not `disabled`) so keyboard users can read the tooltip too.
 */
export function ReadOnlyActions({ runId, status }: { runId: string; status: RunStatus }) {
    return (
        <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Run actions, read-only">
            <Badge size="sm" icon={LockClosedIcon} iconVariant="micro">
                read-only
            </Badge>
            <ActionButton label="Retry" icon={ArrowPathIcon} command={cliCommand('retry', runId)} applies={status === 'failed'} />
            <ActionButton label="Cancel" icon={StopCircleIcon} command={cliCommand('cancel', runId)} applies={!hasEnded(status)} />
        </div>
    );
}

/** `applies` says whether the command would do anything for this run: retry needs a failed run, cancel an unfinished one. */
function ActionButton({ label, icon, command, applies }: { label: string; icon: ComponentType<{ className?: string }>; command: string; applies: boolean }) {
    return (
        <Button
            size="sm"
            variant="outline"
            icon={icon}
            aria-disabled="true"
            data-cli={command}
            data-applies={applies}
            className="cursor-not-allowed opacity-50"
            onClick={(event) => event.preventDefault()}
            tooltip={
                <span className="block max-w-72">
                    Spinto is read-only. {command}
                </span>
            }
        >
            {label}
        </Button>
    );
}
