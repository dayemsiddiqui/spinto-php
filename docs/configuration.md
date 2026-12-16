# Configuration and troubleshooting

[Install Spinto](../README.md#install-in-laravel) · [Operator guide](guide.md) · [Troubleshooting](#troubleshooting)

Spinto uses your Laravel app’s session, route middleware, and embedded Durable Workflow storage. A standard install needs only the [`viewSpinto` gate](../README.md#2-allow-your-admins). The dashboard has no separate account system, migration, worker, or asset publishing step.

## Choose a runtime

Check which class starts the runs you want to inspect. The installed Composer version alone does not tell you which tables your application uses.

| | Default reader | Legacy reader |
| --- | --- | --- |
| Import | `Workflow\V2\WorkflowStub` | `Workflow\WorkflowStub` |
| Environment | `SPINTO_RUNTIME=v2` | `SPINTO_RUNTIME=v1` |
| Embedded runtime | 2.42 or later in 2.x | 2.0.11 or later in 2.x |
| Run identifier | ULID | Numeric ID |
| Visibility | Configured v2 namespace scope | All stored workflows on the configured connection |

One mount reads one storage format. If your application uses both, choose which history to display. Spinto never switches to a broader scope when a reader fails. It does not connect to the standalone Durable Workflow Server.

For v2, the runtime’s `workflows.v2.namespaces` list controls visibility. When the list is unset, the runtime uses `workflows.v2.namespace`. An empty list selects no namespaces. If `workflows.v2.all_namespaces` is enabled, the runtime includes every namespace.

## Mount under an admin URL

Set the path in your application's `.env` without the leading slash.

```dotenv
SPINTO_PATH=admin/workflows
```

This mounts the dashboard, its assets, and its endpoints under `/admin/workflows`. Use the named route in your Blade navigation so links follow future changes.

```blade
@can('viewSpinto')
    <a href="{{ route('spinto.home') }}">Workflow runs</a>
@endcan
```

If your deployment caches routes or configuration, rebuild those caches after installation or a path change. Check the registered URL with `php artisan route:list --name=spinto.home`.

## Data visibility

The `viewSpinto` gate protects every package route, including assets, JSON, and reports. With the [example gate](../README.md#2-allow-your-admins), guests and non-admins receive HTTP 403. Review any application-wide authorization overrides, including `Gate::before` callbacks.

**Grant access only to operators who can see the whole configured scope.** Spinto does not apply per-user tenant filters. Even with previews off, viewers can see identifiers, workflow types, queue names, timestamps, wait descriptions, and exception classes when recorded.

| Environment variable | Default | Effect |
| --- | --- | --- |
| `SPINTO_PATH` | `spinto` | Changes the route prefix. |
| `SPINTO_RUNTIME` | `v2` | Selects the workflow storage reader. |
| `SPINTO_SHOW_PAYLOADS` | `false` | Allows previews of supported inline v2 inputs and results. |
| `SPINTO_SHOW_ERRORS` | `false` | Allows recorded v2 exception messages to appear. |
| `SPINTO_SHOW_QUEUES` | `false` | Enables application-wide queue depth, failed jobs, and batches. |

### Payloads and errors

Spinto previews inline Avro values up to 64 KiB. It does not retrieve external blobs, decrypt protected payloads, or send raw history payloads or stack traces to the browser. The legacy reader skips serialized arguments, results, outputs, and exception contents even when previews are enabled.

The server masks common secret keys and recognizable credentials. Free text, positional arguments, identifiers, and personal data can still reveal sensitive information. Review representative data before enabling previews or error messages. Reports use the same access and redaction rules.

### Queue monitoring

Laravel queue data crosses workflow namespace boundaries. Enable it only if **every** dashboard viewer can inspect the whole application’s queue data.

Spinto checks the default queue on each configured database or Redis connection. Failed jobs and batches come from Laravel’s configured database tables. Serialized job commands and batch options stay private. Unsupported drivers can show unavailable counts even when jobs are running.

## Optional settings

Publish the configuration only if you need to change middleware, polling, redaction, or verification rules.

```sh
php artisan vendor:publish --tag=spinto-config
```

Edit the corresponding entries in `config/spinto.php`. Keep `web` to load the session. Extra middleware runs before Spinto's gate.

```php
'middleware' => ['web', 'auth'],
'poll_seconds' => 15,
'redact_keys' => ['customer_email', 'delivery_address'],
```

Polling defaults to ten seconds with a five-second minimum. Custom redaction keys match field names case-insensitively. The optional `auth` middleware can redirect guests to your login page before the gate runs.

### Verification

Use the exact workflow type listed under **Definitions**. For example, if the stored type is `ProcessOrder`, the following rules check whether it completed within ten seconds.

```php
'expectations' => [
    'ProcessOrder' => [
        'status' => 'completed',
        'max_duration_ms' => 10_000,
    ],
],
```

Use either rule or both. **Verification** evaluates the latest 20 terminal runs of each configured type when read. Duration includes time spent waiting. A duration check is blocked if the finish time is missing. Changing a rule never rewrites stored results.

## Troubleshooting

| Symptom | First check |
| --- | --- |
| **403** on the dashboard or assets | Sign in with the expected guard. Check the `viewSpinto` gate and the session middleware. The example’s `isAdmin()` method belongs to your app. |
| **404** after changing the path | Run `php artisan route:list --name=spinto.home`. Check package discovery, then rebuild any deployment caches. |
| **Could not read the store** | Verify the runtime selection, workflow database connection, and migrations with `php artisan migrate:status`. Review pending migrations before applying them. |
| **No runs** | Clear filters, widen the time range, and check that the app has started a workflow in the selected storage format and namespace. |
| **Missing attempts or payloads** | Look for legacy storage, pruned history, or a preview limit. A hidden value can also be protected or use an unsupported codec. |
| **No queue counts** | Check the opt-in setting, queue driver, and configured default queue. Worker observations depend on the runtime recording heartbeats. |

For help, [open an issue](https://github.com/dayemsiddiqui/spinto-php/issues/new/choose) with a minimal reproduction and version numbers. Keep real workflow data out of public reports. [Report security issues privately](../SECURITY.md).
