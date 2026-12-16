import { type KeyboardEvent, type PointerEvent, memo, useCallback, useEffect, useId, useMemo, useRef, useState } from 'react';
import type { Entry, ExecutionGraph, Tone } from '../../contracts/spinto';
import { useMediaQuery } from '../../hooks/useBrowser';
import { directionForKey, graphNeighbour, keyOrigin } from '../workflows/selection';
import { EdgeMarkers, WorkflowEdge } from './WorkflowEdge';
import { WorkflowNode } from './WorkflowNode';
import { layoutGraph, type GraphDirection, type GraphLayout } from './graphLayout';

export interface WorkflowGraphProps {
    graph: ExecutionGraph;
    entries: Entry[];
    runTone: Tone;
    selected: string | null;
    changed: ReadonlySet<string>;
    onSelect: (id: string | null) => void;
    reducedMotion: boolean;
    canvas?: { layout: GraphLayout; direction: GraphDirection; scale: number };
}

const verticalKeys = { up: 'left', down: 'right', left: 'up', right: 'down', first: 'first', last: 'last' } as const;

/**
 * The run as observed: plain HTML nodes over an SVG of connectors, laid out by column and lane.
 * It scrolls sideways when the run is wider than the screen. Arrow keys move between nodes, Enter
 * selects, Escape clears.
 */
export const WorkflowGraph = memo(function WorkflowGraph({ graph, entries, runTone, selected, changed, onSelect, reducedMotion, canvas }: WorkflowGraphProps) {
    const layout = useMemo(() => canvas?.layout ?? layoutGraph(graph), [graph, canvas?.layout]);
    const scale = canvas?.scale ?? 1;
    const wide = useMediaQuery('(min-width: 768px)');
    const entryById = useMemo(() => new Map(entries.map((entry) => [entry.id, entry])), [entries]);
    const scroller = useRef<HTMLDivElement>(null);
    const buttons = useRef(new Map<string, HTMLButtonElement>());
    const [focused, setFocused] = useState<string | null>(null);
    const hint = useId();

    const frontier = graph.nodes.find((node) => node.id === 'run:frontier')?.id ?? null;
    const tabStop = [focused, selected, frontier, layout.nodes[0]?.node.id].find(
        (id): id is string => typeof id === 'string' && layout.nodes.some((placed) => placed.node.id === id),
    );

    const reveal = useCallback(
        (id: string, smooth: boolean) => {
            const container = scroller.current;
            const placed = layout.nodes.find((candidate) => candidate.node.id === id);

            if (!container || !placed || typeof container.scrollTo !== 'function') return;

            const margin = 48;
            const outside = (start: number, length: number, offset: number, size: number) =>
                start * scale - margin < offset || (start + length) * scale + margin > offset + size;
            const moveX = outside(placed.x, placed.width, container.scrollLeft, container.clientWidth);
            const moveY = outside(placed.y, placed.height, container.scrollTop, container.clientHeight);

            if (!moveX && !moveY) return;

            container.scrollTo({
                left: moveX ? Math.max(0, (placed.x + placed.width / 2) * scale - container.clientWidth / 2) : container.scrollLeft,
                top: moveY ? Math.max(0, (placed.y + placed.height / 2) * scale - container.clientHeight / 2) : container.scrollTop,
                behavior: smooth ? 'smooth' : 'auto',
            });
        },
        [layout, scale],
    );

    // Open where the action is: the selection, or the frontier of an unfinished run.
    useEffect(() => {
        const target = selected ?? frontier;

        if (target) reveal(target, false);
        // Only on mount: later moves follow the selection below.
    }, []);

    useEffect(() => {
        if (selected) reveal(selected, !reducedMotion);
    }, [selected, reveal, reducedMotion]);

    // As a live run records entries the frontier moves right; keep it in view unless the viewer
    // is looking at something else.
    const frontierColumn = layout.nodes.find((placed) => placed.node.id === frontier)?.node.column ?? null;
    const firstColumn = useRef(frontierColumn);

    useEffect(() => {
        if (frontier === null || frontierColumn === firstColumn.current || selected !== null) return;

        firstColumn.current = frontierColumn;
        reveal(frontier, !reducedMotion);
        // Only when the frontier moves, not when the selection or motion setting changes.
    }, [frontierColumn]);

    const onKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
        if (event.key === 'Escape' && !canvas) {
            event.preventDefault();
            onSelect(null);

            return;
        }

        const direction = directionForKey(event.key);

        if (!direction) return;

        event.preventDefault();

        const next = graphNeighbour(graph, keyOrigin(buttons.current, event.currentTarget) ?? focused ?? selected, canvas?.direction === 'down' ? verticalKeys[direction] : direction);

        if (next) {
            setFocused(next);
            buttons.current.get(next)?.focus({ preventScroll: Boolean(canvas) });
            reveal(next, !reducedMotion);
        }
    };

    const touchesSelection = (from: string, to: string) => selected !== null && (from === selected || to === selected);

    // Touch and trackpads scroll natively. A mouse can drag the space between nodes.
    const startPan = (event: PointerEvent<HTMLDivElement>) => {
        const target = event.target as Element;
        if (event.pointerType !== 'mouse' || event.button !== 0 || target.closest('button')) return;
        if (target === event.currentTarget && (event.nativeEvent.offsetX >= target.clientWidth || event.nativeEvent.offsetY >= target.clientHeight)) return;
        event.currentTarget.setPointerCapture(event.pointerId);
    };
    const pan = (event: PointerEvent<HTMLDivElement>) => {
        if (event.pointerType === 'mouse' && event.currentTarget.hasPointerCapture(event.pointerId)) {
            event.currentTarget.scrollBy(-event.movementX, -event.movementY);
        }
    };

    return (
        <div className={canvas ? 'size-full' : 'relative'}>
            <p id={hint} className="sr-only">
                Use the arrow keys to move between nodes, Enter to inspect one, and Escape to {canvas ? 'collapse the graph' : 'clear the selection'}.
            </p>
            <div
                ref={scroller}
                role="group"
                aria-label="Execution graph"
                aria-describedby={hint}
                className={canvas
                    ? 'flex size-full cursor-grab overflow-auto overscroll-contain select-none active:cursor-grabbing [&_button]:cursor-pointer'
                    : 'overflow-x-auto overscroll-x-contain rounded-xl border border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900/60'}
                onPointerDown={canvas ? startPan : undefined}
                onPointerMove={canvas ? pan : undefined}
                data-graph
            >
                <div className={canvas ? 'm-auto shrink-0 overflow-clip' : undefined} style={{ width: layout.width * scale, height: layout.height * scale }}>
                    <div className="relative origin-top-left" style={{ width: layout.width, height: layout.height, transform: canvas ? `scale(${scale})` : undefined }}>
                        <svg
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-0 overflow-visible"
                            width={layout.width}
                            height={layout.height}
                            viewBox={`0 0 ${layout.width} ${layout.height}`}
                        >
                            <EdgeMarkers />
                            {layout.edges.map((edge) => (
                                <WorkflowEdge key={edge.id} edge={edge} highlighted={touchesSelection(edge.from, edge.to)} />
                            ))}
                        </svg>
                        {layout.nodes.map((placed) => (
                            <WorkflowNode
                                key={placed.node.id}
                                placed={placed}
                                previewSide={wide && canvas?.direction === 'down' ? 'right' : 'bottom'}
                                entry={entryById.get(placed.node.id)}
                                runTone={runTone}
                                selected={placed.node.id === selected}
                                focusable={placed.node.id === tabStop}
                                changed={changed.has(placed.node.id)}
                                onSelect={onSelect}
                                onFocus={setFocused}
                                onKeyDown={onKeyDown}
                                buttonRef={(element) => {
                                    if (element) buttons.current.set(placed.node.id, element);
                                    else buttons.current.delete(placed.node.id);
                                }}
                            />
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
});
