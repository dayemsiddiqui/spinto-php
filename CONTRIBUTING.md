# Contributing to Spinto PHP

[Run the demo](#run-the-demo) · [Test a change](#test-a-change) · [Try a checkout in Laravel](#try-a-checkout-in-laravel)

The PHP readers live in [src](src). The dashboard source is in [resources/js](resources/js) and [resources/css](resources/css). Laravel applications use the built assets in [dist](dist).

## Run the demo

Use Composer 2 and PHP 8.5 with SQLite for the development lockfile. The demo ships with built assets, so you can explore it before installing Node.js.

> [!WARNING]
> Keep the demo on loopback. It allows guests and enables queue, payload, and error previews for sample data. Running the seed command recreates `demo/sample.sqlite` and replaces previous demo runs.

```sh
git clone https://github.com/dayemsiddiqui/spinto-php.git
cd spinto-php
composer install
php demo/seed.php
php -S 127.0.0.1:51778 -t demo/public demo/public/index.php
```

Open [the local dashboard](http://127.0.0.1:51778/spinto). The seed includes example runs, failed jobs, and batches. To view older samples, set the Overview range to **All**. Stop the server with **Ctrl C**.

### Follow an order through approval

In a second terminal at the repository root, start a real [ReviewOrder](demo/ReviewOrder.php) workflow.

```sh
php demo/run.php review
```

1. Open **Waiting** and select the run ID printed by the command.
2. Inspect the two inventory checks in the same parallel group. Select the pending `approve` wait.
3. Copy the complete `php demo/run.php approve RUN_ID` command printed in the terminal. Run it with the actual ID.
4. Refresh or wait for live updates. The same run should show a resolved wait, a completed status, and `approved: true` in its output.

Each command drains the demo's database queue and exits. For a single activity that needs no signal, run `php demo/run.php stock`. The CLI performs these actions. The dashboard stays read-only.

## Test a change

Run the PHP suite from the repository root. It uses an in-memory SQLite database and includes a real worker test for the approval flow.

```sh
composer validate --strict
composer test
```

For frontend changes, use Node.js 22.18 or later. The build type-checks the source, compiles the dashboard, and updates dependency notices.

```sh
npm ci
npm test
npm run build
```

Use `npm run watch` for incremental builds while the demo server is running. Commit any corresponding changes to `dist/` and `THIRD_PARTY_NOTICES.md`. Check the affected view with both light and dark themes, including its empty state.

[GitHub Actions](.github/workflows/tests.yml) tests Laravel 12 on PHP 8.2, Laravel 13 on PHP 8.5, and the frontend on Node.js 24.

## Try a checkout in Laravel

From a disposable Laravel app, substitute the absolute path to your checkout.

```sh
composer config repositories.spinto path /absolute/path/to/spinto-php
composer require "dayemsiddiqui/spinto-php:@dev"
```

Follow the [installation guide](README.md#install-in-laravel) to select the reader and configure the gate. Keep the local path out of shared application configuration. For offline testing with PHP’s ZIP extension, run `composer bundle 0.3.1` from the package root to write a versioned Composer artifact under `build/`.

## Send a change

Describe the behavior you observed, how to reproduce it, and the checks you ran. Include a focused regression test for bug fixes. Preserve read-only access, namespace boundaries, and safe defaults. Use synthetic data for screenshots and fixtures.

If a change concerns unauthorized access or data exposure, start with a [private security report](SECURITY.md).
