import { Dialog } from '@base-ui/react/dialog';
import { type ReactNode, memo, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { RunDetail } from '../../contracts/spinto';
import { Button } from '../../kit';
import { ArrowsPointingInIcon, ArrowsPointingOutIcon, ArrowRightIcon, MinusIcon, PlusIcon } from '../../kit/icons';
import { shorten, StatusBadge } from '../ui';
import { layoutGraph, type GraphDirection } from './graphLayout';
import { WorkflowGraph, type WorkflowGraphProps } from './WorkflowGraph';

interface ExpandedGraphProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    run: RunDetail['run'];
    graphProps: WorkflowGraphProps;
    actions: ReactNode;
    replay: ReactNode;
    inspector: ReactNode;
}

export function ExpandedGraph({ open, onOpenChange, run, graphProps, actions, replay, inspector }: ExpandedGraphProps) {
    const pane = useRef<HTMLDivElement>(null);

    return (
        <Dialog.Root open={open} onOpenChange={onOpenChange}>
            <Dialog.Trigger render={<Button size="xs" icon={ArrowsPointingOutIcon} aria-label="Expand graph" />}>
                Expand
            </Dialog.Trigger>
            <Dialog.Portal>
                <Dialog.Popup
                    className="fixed inset-0 z-50 flex h-dvh flex-col overflow-clip bg-white text-zinc-800 dark:bg-zinc-900 dark:text-zinc-200"
                    initialFocus={() => pane.current?.querySelector<HTMLElement>('[data-node][tabindex="0"]') ?? true}
                >
                    <div className="flex shrink-0 items-center justify-between gap-3 border-b border-zinc-200 px-3 py-3 sm:px-5 dark:border-zinc-700">
                        <div className="min-w-0">
                            <div className="flex items-center gap-2">
                                <Dialog.Title className="truncate text-base font-semibold text-zinc-900 dark:text-white" title={run.workflow}>
                                    <span className="sr-only">Expanded execution graph for </span>{run.workflow}
                                </Dialog.Title>
                                <StatusBadge status={run.status} activity={run.activity} raw={run.statusRaw} className="hidden sm:inline-flex" />
                            </div>
                            <p className="truncate text-xs text-zinc-500 dark:text-zinc-400">
                                Execution graph <span aria-hidden="true">·</span> <span className="font-mono" title={run.id}>{shorten(run.id)}</span>
                            </p>
                        </div>
                        <div className="flex shrink-0 items-center gap-1 sm:gap-3">
                            {actions}
                            <Dialog.Close render={<Button size="sm" icon={ArrowsPointingInIcon} aria-label="Collapse graph" className="max-sm:size-9 max-sm:px-0" />}>
                                <span className="max-sm:sr-only">Collapse</span>
                            </Dialog.Close>
                        </div>
                    </div>
                    <div className="grid min-h-0 flex-1 grid-rows-[minmax(0,1fr)_minmax(0,0.85fr)] md:grid-cols-[minmax(0,1fr)_clamp(20rem,29vw,27rem)] md:grid-rows-1">
                        <div ref={pane} className="relative flex min-h-0 min-w-0 flex-col">
                            {replay && <div className="max-h-[35%] shrink-0 overflow-y-auto p-2">{replay}</div>}
                            <GraphCanvas {...graphProps} />
                        </div>
                        <aside
                            key={graphProps.selected}
                            aria-label="Inspector"
                            className="relative min-h-0 min-w-0 overflow-y-auto overscroll-contain border-t border-zinc-200 p-4 md:border-s md:border-t-0 md:p-6 dark:border-zinc-700"
                        >
                            {inspector}
                        </aside>
                    </div>
                </Dialog.Popup>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

const GraphCanvas = memo(function GraphCanvas(props: WorkflowGraphProps) {
    const viewport = useRef<HTMLDivElement>(null);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const [orientation, setOrientation] = useState<GraphDirection | null>(null);
    const [zoom, setZoom] = useState<number | 'fit' | null>(null);
    const layouts = useMemo(() => ({
        across: layoutGraph(props.graph),
        down: layoutGraph(props.graph, { direction: 'down' }),
    }), [props.graph]);

    useLayoutEffect(() => {
        const element = viewport.current!;
        const measure = () => setSize({ width: element.clientWidth, height: element.clientHeight });
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, []);

    const fit = ({ width, height }: typeof size) =>
        width && height && size.width > 16 && size.height > 16 ? Math.min((size.width - 16) / width, (size.height - 16) / height, 1.25) : 1;
    const direction = orientation ?? (fit(layouts.down) > fit(layouts.across) ? 'down' : 'across');
    const layout = layouts[direction];
    // Very long runs open at a readable size. Fit can still show the entire run at once.
    const scale = zoom === 'fit' ? fit(layout) : zoom ?? Math.max(1, fit(layout));
    const changeDirection = (next: GraphDirection) => {
        setOrientation(next);
        setZoom(null);
    };

    return (
        <>
            <div
                ref={viewport}
                className="min-h-0 flex-1 bg-zinc-50 bg-[radial-gradient(var(--color-zinc-200)_0.8px,transparent_0.8px)] bg-size-[16px_16px] dark:bg-zinc-950 dark:bg-[radial-gradient(var(--color-zinc-800)_0.8px,transparent_0.8px)]"
            >
                <WorkflowGraph {...props} canvas={{ direction, layout, scale }} />
            </div>
            <div className="flex shrink-0 flex-wrap items-center justify-between gap-1 border-t border-zinc-200 px-3 py-2 sm:px-5 dark:border-zinc-700">
                <div role="group" aria-label="Graph direction" className="flex gap-1">
                    {(['across', 'down'] as const).map((option) => {
                        const label = option === 'across' ? 'Left to right' : 'Top to bottom';
                        return (
                            <Button
                                key={option}
                                size="sm"
                                variant={direction === option ? 'filled' : 'ghost'}
                                aria-label={label}
                                title={label}
                                aria-pressed={direction === option}
                                onClick={() => changeDirection(option)}
                                icon={ArrowRightIcon}
                                className={option === 'down' ? '[&_svg]:rotate-90' : undefined}
                            />
                        );
                    })}
                </div>
                <div role="group" aria-label="Graph zoom" className="flex items-center gap-1">
                    <Button size="sm" variant="ghost" aria-label="Zoom out" icon={MinusIcon} disabled={scale <= 0.25} onClick={() => setZoom(Math.max(0.25, scale - 0.25))} />
                    <Button size="sm" variant="ghost" aria-label="Reset zoom to 100%" title="Reset zoom to 100%" className="w-14 text-xs tabular-nums" onClick={() => setZoom(1)}>
                        {scale < 0.01 ? '<1' : Math.round(scale * 100)}%
                    </Button>
                    <Button size="sm" variant="ghost" aria-label="Zoom in" icon={PlusIcon} disabled={scale >= 2} onClick={() => setZoom(Math.min(2, scale + 0.25))} />
                    <Button size="sm" aria-label="Fit graph to view" onClick={() => setZoom('fit')}>Fit</Button>
                </div>
            </div>
        </>
    );
});
