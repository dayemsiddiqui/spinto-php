# Reading a workflow run

[Install Spinto](../README.md#install-in-laravel) · [Configure access](configuration.md) · [Try the demo](../CONTRIBUTING.md#run-the-demo)

A run is one execution of a workflow. An activity can make several attempts inside that run. Start with the run ID when you have it. A workflow name alone can match many executions.

## Where did the time go?

In the [order review example](../README.md), the stock and payment checks share a parallel group. The order then waits for an `approve` signal. A five-second run might look like a slow payment request until you select the wait and see that approval took 4.1 seconds.

1. Open **Runs** and search for a run ID or workflow type. Use **Waiting** to narrow the list to runs that still need something, or **Failures** for runs whose current status is failed.
2. Open the run. Select an activity, timer, or wait in the graph or timeline. The inspector follows the selection and shows the recorded times and outcome.
3. Look for overlap before adding durations. Two checks that run at the same time contribute less elapsed time than their individual durations added together.
4. Copy the address after selecting the step. Another authorized operator can open the same run with that step selected.

The graph uses recorded times. Overlapping steps and adjacent activities in the same outer parallel group can share a column. Arrows show observed order. Use the workflow source to confirm dependencies or branches that did not run.

Hover over a stacked card or focus it with the arrow keys to compare attempts. **×3** means one activity had three tries. The bars share a time scale, so gaps show time between tries and overlapping bars show when tries ran in parallel. If any timing is missing, Spinto shows **Timing incomplete**. On a touch screen, select the card and look under **Timing → Tries**.

### Expand the graph

In **Execution**, choose **Graph → Expand**. The graph fills the workspace with the inspector alongside it, or below it on a narrow screen. Select a node to see its details. You can also use the arrow keys to move and **Enter** to inspect.

Use the direction arrows to switch between horizontal and vertical layouts. Drag the background or scroll to pan. **Fit** shows the whole run, and clicking the zoom percentage restores 100%. Choose **Collapse** or press **Esc** to return to the timeline with the same step selected.

## What is a waiting run waiting for?

| What you see | What to check next |
| --- | --- |
| A signal such as `approve` | Check the application that sends the signal. Verify that it targets this run. |
| A timer whose deadline has passed | Look for a recorded wake or cancellation. The deadline alone does not confirm that the workflow woke up. |
| A scheduled retry | Check the scheduled time and the previous activity attempt. A pending activity alone does not establish that a retry was scheduled. |
| A resolved wait | Compare the start and resolution times. Follow the next step to see whether the workflow continued successfully. |

With live updates enabled, the default refresh interval is ten seconds. Polling pauses in hidden tabs. To exercise a real wait and resolution on your machine, [start an order review](../CONTRIBUTING.md#follow-an-order-through-approval).

## What happened before the failure?

Open a run from **Failures** and inspect the failing step. Compare its attempts with earlier successful steps. An activity may succeed after retrying, so a retried step does not necessarily mean the entire run failed.

- **Replay** walks through stored events. It sends no signals, retries no jobs, and makes no changes to the run.
- **Traces** links recorded v2 activity attempts to the corresponding activity. Queue deliveries and distributed tracing spans have separate histories.
- **Workers** shows v2 compatibility heartbeats when the runtime records them. A heartbeat alone cannot confirm that a particular job was handled.
- **Definitions** groups recorded runs by workflow type. A type that has never run has no history to display.

For a retry, cancellation, or manual signal, use the host application's normal controls. Spinto only reads the records.

## How should I read Overview?

The time selector defaults to the last 24 hours. It answers three different questions.

| Metric | Which runs count? |
| --- | --- |
| Active now | Running and waiting runs of any age, including ones created before the selected range. |
| Outcomes | Runs created in the selected range, grouped by their current status. |
| Duration | Up to the 5,000 most recent v2 runs that finished in the range. Elapsed time includes waits. |

A run created yesterday and completed today can affect today's duration percentiles while being absent from today's creation count. The median (p50) is the middle duration. At p95, at least 95% of the sampled runs finished within the displayed time.

**Verification** compares recent finished runs with [your expectations](configuration.md#verification). A failed check leaves the underlying run’s status unchanged.

## Share a report

Use **Export** for a JSON file or a printable report. Choose **Save as PDF** in your browser’s print dialog to keep a copy. List exports default to 100 rows and allow up to 1,000. Payload previews require both the [application setting](configuration.md#data-visibility) and the **Payloads** selection in the export dialog.

Prefer a link when the recipient has dashboard access. Links still require authorization. Downloaded files can be read by anyone who receives them.

## Limits of the recorded history

Run lists show 25 rows per page. The v2 inspector reads up to 200 records per collection and 500 history events. Look for truncation or pruning notices before treating a missing entry as evidence that a step never ran.

Legacy storage provides workflow metadata, log timestamps, signal names, timers, and exception source classes. A timer needs a matching log entry to show a wake. Spinto leaves missing attempt durations and unsupported details unavailable.
