<h1 align="center">Spinto PHP</h1>

<p align="center">
  A read-only dashboard for <a href="https://durable-workflow.com/docs/monitoring/">Durable Workflow</a> in Laravel.<br>
  Find a stalled run, follow its retries, and see where the time went.
</p>

<p align="center">
  <a href="https://packagist.org/packages/dayemsiddiqui/spinto-php"><img alt="Latest version on Packagist" src="https://img.shields.io/packagist/v/dayemsiddiqui/spinto-php?label=Packagist&amp;color=4f46e5"></a>
  <a href="https://github.com/dayemsiddiqui/spinto-php/actions/workflows/tests.yml"><img alt="Tests" src="https://github.com/dayemsiddiqui/spinto-php/actions/workflows/tests.yml/badge.svg?branch=main"></a>
  <a href="#install-in-laravel"><img alt="Laravel 12 and 13" src="https://img.shields.io/badge/Laravel-12%20%7C%2013-ef4444"></a>
  <a href="LICENSE.md"><img alt="MIT License" src="https://img.shields.io/badge/License-MIT-475569"></a>
</p>

<p align="center">
  <a href="#install-in-laravel">Install</a> ·
  <a href="https://github.com/dayemsiddiqui/spinto-php/blob/main/docs/guide.md">Explore a run</a> ·
  <a href="https://github.com/dayemsiddiqui/spinto-php/blob/main/docs/configuration.md">Configuration</a> ·
  <a href="https://github.com/dayemsiddiqui/spinto-php/blob/main/CONTRIBUTING.md#run-the-demo">Local demo</a>
</p>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/dayemsiddiqui/spinto-php/main/docs/images/run-dark.png">
  <img alt="Completed order review with parallel stock and payment checks and the approval wait selected in the inspector" src="https://raw.githubusercontent.com/dayemsiddiqui/spinto-php/main/docs/images/run-light.png" width="100%">
</picture>

<p align="center"><em>This order review took 5.8 seconds. It spent 4.1 of them waiting for approval.</em></p>

Spinto reads the workflow records your app already stores. It uses Laravel’s session and authorization, ships prebuilt assets, and needs no separate service. You can keep Waterline installed.

- **Trace a delay.** Expand the graph to inspect a step alongside the workflow. Hover over a stacked card or focus it with the arrow keys to compare attempts.
- **Reconstruct a failure.** Replay recorded events without running application code or dispatching jobs.
- **Share the evidence.** Copy a link to the selected step, download JSON, or print a report.

## Install in Laravel

Use Laravel 12 or 13 with the embedded Durable Workflow 2.x runtime. Composer checks the PHP requirements for your combination.

```sh
composer require dayemsiddiqui/spinto-php
```

Laravel discovers the package and mounts it at **`/spinto`**. Spinto adds no database tables. If you just installed Durable Workflow for the first time, review its migrations and run `php artisan migrate`.

### 1. Match your workflow storage

Check the import in the code that starts your workflows. Both APIs ship in the 2.x line.

| Your application uses | Setting in `.env` | Durable Workflow |
| --- | --- | --- |
| `Workflow\V2\WorkflowStub` | Default, no change needed | 2.42+ within 2.x |
| `Workflow\WorkflowStub` | `SPINTO_RUNTIME=v1` | 2.0.11+ within 2.x |

### 2. Allow your admins

In `app/Providers/AppServiceProvider.php`, add these imports and define the gate inside your existing `boot()` method. Replace `isAdmin()` with your app’s own admin check.

```php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

public function boot(): void
{
    Gate::define('viewSpinto', fn (User $user): bool => $user->isAdmin());
}
```

Sign in as an admin and open **`/spinto`**. Press **⌘ K**, **Ctrl K**, or **/** to find a run. To use a different URL, set `SPINTO_PATH=admin/workflows` and link to `route('spinto.home')`. Rebuild any configuration and route caches you use.

> [!IMPORTANT]
> The gate covers the dashboard, assets, JSON, and reports. Grant access only to people who may see **every run in the selected scope**. Payload previews, error messages, and application-wide queue data are off by default. [Review the access settings](https://github.com/dayemsiddiqui/spinto-php/blob/main/docs/configuration.md#data-visibility) before enabling them.

## Upgrade from 0.3.0

For projects using `^0.3`, update Spinto with Composer.

```sh
composer update dayemsiddiqui/spinto-php
```

If you pinned `0.3.0` exactly, run `composer require "dayemsiddiqui/spinto-php:^0.3.1"` instead. The dashboard assets ship with the package. This update requires no migrations, configuration changes, or frontend build.

## Documentation

- [Operator guide](https://github.com/dayemsiddiqui/spinto-php/blob/main/docs/guide.md) — investigate a wait, distinguish attempts from runs, and interpret the numbers.
- [Configuration and troubleshooting](https://github.com/dayemsiddiqui/spinto-php/blob/main/docs/configuration.md) — change the URL, set expectations, or diagnose a 403 or an empty dashboard.
- [Local demo and contributing](https://github.com/dayemsiddiqui/spinto-php/blob/main/CONTRIBUTING.md) — run a real approval workflow with SQLite, test changes, and rebuild the interface.
- [Report a security issue privately](https://github.com/dayemsiddiqui/spinto-php/security/advisories/new) or [open a bug report](https://github.com/dayemsiddiqui/spinto-php/issues/new/choose).

## Credits and license

Spinto PHP is an independent Laravel port built on [Mary Perry’s Spinto frontend](https://github.com/sifrious/spinto/tree/3e289bbae324f7cc88f384f5f28c0cb1172fd7d0/resources). The Laravel package and the original frontend are both MIT licensed.

[Package license](LICENSE.md) · [Original Spinto license](NOTICE.md) · [Third-party notices](THIRD_PARTY_NOTICES.md)
