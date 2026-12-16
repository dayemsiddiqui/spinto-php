# Spinto PHP

A read-only run explorer for the embedded [Durable Workflow](https://durable-workflow.com/docs/monitoring/) runtime in Laravel. This independent Laravel port uses the [original MIT-licensed Spinto frontend](https://github.com/sifrious/spinto/tree/3e289bbae324f7cc88f384f5f28c0cb1172fd7d0/resources) with PHP readers for Laravel’s workflow and queue records.

Start with **Overview** or press **⌘ K**, **Ctrl K** or **/** to find a run. Select an activity in the graph, list, timeline or attempt history to inspect it. Copy the URL to share that selection with another authorized operator. **Replay** steps through recorded moments without executing the workflow. **Export** opens a printable report or downloads JSON.

The dashboard is read-only. Retry, cancel and resume operations stay in the host application. The package includes the interface and its assets, so deploying it requires no Rust service or Node process.

## Install in Laravel

Use this package with Laravel 12 or 13 and the embedded Durable Workflow 2.x runtime. Composer checks the compatible PHP, Laravel and runtime versions.

```sh
composer require dayemsiddiqui/spinto-php
```

Laravel discovers the package and mounts it at **`/spinto`**. Spinto ships its own assets. You can keep Waterline installed.

**Already using Durable Workflow?** Spinto adds no tables or queue jobs. If your workflows use the original `Workflow\WorkflowStub`, set `SPINTO_RUNTIME=v1` in your application's `.env`. The default reader uses `Workflow\V2\WorkflowStub` storage.

**New to Durable Workflow?** Composer also installs the embedded runtime. Review its migrations and run `php artisan migrate` to create the workflow tables. The dashboard will be empty until your application runs a workflow.

### Allow admins

Spinto denies access until you configure the `viewSpinto` gate. Add the imports below and put the gate definition inside your existing `App\Providers\AppServiceProvider::boot()` method.

```php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

public function boot(): void
{
    Gate::define('viewSpinto', fn (User $user): bool => $user->isAdmin());
}
```

Replace `isAdmin()` with your application's own authorization check. Sign in as an authorized user and open **`/spinto`**. With the example gate, guests and non-admins receive HTTP 403 on the UI, assets, exports and JSON endpoints.

### Choose the runtime and URL

Choose the storage format used by the application's workflow code. A 2.x Composer dependency can still run legacy workflows.

| Application code | Host environment | Supported Durable Workflow | Visible records |
| --- | --- | --- | --- |
| `Workflow\V2\WorkflowStub` | Default, `SPINTO_RUNTIME=v2` | 2.42+ on the 2.x line | Runs in the configured namespace scope |
| `Workflow\WorkflowStub` | `SPINTO_RUNTIME=v1` | 2.0.11+ on the 2.x line | All legacy stored workflows on the configured connection |

Each mount reads one runtime. There is no automatic fallback between storage formats. The standalone Durable Workflow Server is outside this package's scope.

Open `/spinto` as an authorized user. To mount it at `/admin/workflows`, set the following in the app's environment.

```dotenv
SPINTO_PATH=admin/workflows
```

Use `route('spinto.home')` for admin navigation. Rebuild config and route caches on deployment when enabled. Publishing the configuration is optional. For extra middleware, polling or redaction settings, run `php artisan vendor:publish --tag=spinto-config` and edit `config/spinto.php`.

## Access and data

- The gate grants access to **all records in the selected scope**. Legacy storage has no namespace isolation. Spinto does not enforce per-user tenant policies. Restrict it to operators authorized for that scope. Workflow types, IDs, queues, timestamps, wait descriptions and exception classes are visible.
- The legacy view reads only workflow metadata, log entries, signal names, timers and exception source classes. It displays creation, update and recorded times. No attempt durations are inferred. It never loads serialized arguments, results, output or exception data, even if previews are enabled. A timer wake requires a matching log entry.
- In v2, payloads and exception messages are hidden by default. Opt in separately with `SPINTO_SHOW_PAYLOADS=true` and `SPINTO_SHOW_ERRORS=true` after reviewing the application's data. Only the demo enables both by default.
- The server masks common secret keys and credential patterns. Set `redact_keys` to additional case-insensitive field names. Filtering is best effort. Arbitrary identifiers, positional arguments, free text and personal data can still be sensitive.
- Only inline Avro values up to 64 KiB are previewed. The dashboard does not fetch external blobs, decrypt protected payloads, expose raw history payloads, or return stack traces.
- Reports use the same gate, namespace and redaction rules as the dashboard. To include permitted payload previews, select **Payloads** in the export dialog. List reports default to 100 rows and accept up to 1,000. Treat downloaded files as sensitive.
- Queue depth, failed jobs and batches are hidden by default. **These records are application-wide.** Enable `SPINTO_SHOW_QUEUES=true` only if every dashboard user may see queue records across namespaces. Spinto reads each configured database or Redis connection’s default queue and Laravel’s configured database failed-job and batch tables. Serialized PHP jobs and batch options stay private.

## What the dashboard measures

- **Overview** shows active runs of any age. The range filters completed, cancelled and failed counts by creation time and current status. Durations use the most recent 5,000 runs that finished during the range. A retry scheduled for a pending activity requires a recorded retry task.
- **Runs** orders the graph by recorded activity, timer and wait times. Overlapping entries and adjacent activities in the same outer parallel group share a column. The edges indicate observed order. A scheduled wake remains pending until a wake or cancellation is recorded. Live polling defaults to ten seconds and pauses in hidden tabs. Run lists show 25 rows per page. Detail reads are limited to 200 records per collection and 500 history events. The inspector flags truncated or pruned history.
- **Definitions** groups runs by their stored workflow type. **Workers** shows v2 compatibility heartbeats when available. **Traces** shows recorded v2 activity attempts and links to the corresponding activity. These records cannot establish queue delivery history or provide distributed trace spans. The legacy reader marks unavailable data explicitly.
- **Verification** evaluates optional expectations for the latest 20 finished runs of each configured type without changing their stored status. Publish the config and use the exact workflow name shown under Definitions.

```php
'expectations' => [
    'ProcessOrder' => ['status' => 'completed', 'max_duration_ms' => 10_000],
],
```

## Local demo

Use Composer, PHP with SQLite, and the included assets in `dist/`. The development lockfile currently targets PHP 8.5. The package itself follows the embedded runtime's Laravel 12 and 13 requirements.

```sh
composer install
php demo/seed.php
php -S 127.0.0.1:51778 -t demo/public demo/public/index.php
```

Open [the dashboard](http://127.0.0.1:51778/spinto). The demo is for loopback use only. The seed command recreates `demo/sample.sqlite`, including any previous demo runs. It includes sample workflow histories, failed jobs and batches. The demo enables queue data, error messages and payload previews for its local database. Re-seed to move them into the current time window.

Run a real workflow in another shell from the repository root. Each command starts a database queue worker and stops it when the queue is empty.

```sh
php demo/run.php stock
php demo/run.php review
```

Open **Waiting → ReviewOrder**. The two inventory checks run in the same parallel group. The workflow then waits for the `approve` signal. Run the exact `php demo/run.php approve RUN_ID` command printed by the review command. With live updates enabled, the inspector shows when the wait resolved and the final output. Only the demo CLI dispatches these jobs.

## Development

To test local changes in another Laravel app, run these commands from that app and substitute the absolute path to this checkout.

```sh
composer config repositories.spinto path /absolute/path/to/spinto-php
composer require "dayemsiddiqui/spinto-php:@dev"
```

For an offline artifact, `composer bundle 0.3.0` writes a versioned ZIP under `build/`. The bundle command requires the PHP ZIP extension.

The frontend uses React 19, Inertia 3, TypeScript, Tailwind CSS 4, Base UI and Heroicons. Use Node.js 22.18 or newer for Vitest and Vite. Rebuild and include `dist/` and `THIRD_PARTY_NOTICES.md` when changing frontend sources.

```sh
npm ci
npm test
npm run build
composer test
```

The Laravel tests use an isolated in-memory SQLite database and the runtime's migrations. They cover admin and guest access, custom paths, legacy storage, namespace isolation, time windows, filtering, payload visibility, read-only queries, scheduled timers and the real queue-driven approval workflow. They also exercise deferred page loads, report privacy, cursor pagination, retry detection and verification rules.

## License

Spinto PHP is available under the [MIT license](LICENSE.md). The frontend retains Spinto’s original copyright and MIT license in [SPINTO-LICENSE.md](SPINTO-LICENSE.md). See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for bundled dependency licenses.
