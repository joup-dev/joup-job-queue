# Joup JobQueue tests

Run from the repository root after installing Composer dependencies. Each PHP test is a standalone process with controlled WordPress, repository or process boundaries. Run suites separately so their fixture classes/functions cannot collide.

```sh
php tests/settings-renderer.php
php tests/queue-server-settings.php
```

Run all standalone suites:

```sh
for test in tests/*.php; do
    case "$test" in *-mysql.php) continue ;; esac
    php "$test" || break
done
```

Additional supported variants:

```sh
php tests/bootstrap-lifecycle.php runner
php tests/settings-wp-adapter.php debug
```

| Area | Tests |
| --- | --- |
| Client API, Job values and storage projections | `php-api-contract.php`, `job-completion.php`, `job-storage-mapping.php` |
| Execution ownership, progress and persisted timeouts | `runner-job-ownership.php`, `job-heartbeat-timeout.php`, `job-retry-limit.php` |
| Runner outcomes and delayed startup errors | `runner-reporting.php` |
| Server/Manager hierarchy and supervision during persistence failures | `queue-manager.php`, `queue-manager-database-errors.php`, `queue-server-settings.php` |
| Deadlock ends the current claim poll without internal retries | `claim-deadlock.php` |
| Settings validation, generic rendering and WordPress authorization | `settings-validation.php`, `settings-renderer.php`, `settings-wp-adapter.php` |
| Plugin lifecycle, installation ownership, baseline routing and locks | `bootstrap-lifecycle.php`, `schema-ownership.php`, `installer-routing.php`, `installer-lock.php` |
| Repeated index installation | `registration-schema.php` |
| Paired function entry/exit tracing | `function-tracing.php` |

WP-Cron is disabled by default. Tests that exercise enabled scheduling explicitly enable it; lifecycle tests also verify the disabled default. Installer-routing tests use controlled schema-version fixtures, not a duplicate production version constant.

`fixtures/` contains test doubles used by suites; do not run those helper files as tests. Mocked process supervision does not by itself verify native process behavior on every operating system. Keepalive startup and dependency-failure checks are documented in [its test instructions](../../jobqueuekeepalive/tests/README.md).

## Scheduled-Job MySQL integration

With local Docker running, execute from `wordpress-docker`:

```sh
docker compose run --rm --no-deps wpcli wp --skip-plugins --skip-themes eval '
global $wpdb;
require "/var/www/html/wp-content/plugins/joup-job-queue/vendor/autoload.php";
require "/var/www/plugin-tests/joup-queue/tests/scheduled-jobs-mysql.php";
'
```

This creates and removes a disposable Job table. It verifies schedule persistence, UTC conversion, expiration validation and claim eligibility. AMSAS has an additional end-to-end scheduled ZIP cleanup test documented in [its test instructions](../../amsas/tests/README.md).

Successful assertions print `PASS:`. Failed assertions exit unsuccessfully. Use a development database; forced termination can prevent fixture cleanup.

For an installed-schema comparison against both plugins’ CurrentSchema definitions, see `plugins/amsas/tests/schema-baseline-mysql.php` and the AMSAS tests README. It uses uniquely prefixed temporary tables in the existing database, requires table/trigger privileges, and leaves installed tables untouched.
JobQueue owns its part of that comparison in `tests/Support/JobQueueSchemaComparison.php`.
Consumer integration tests use `tests/Support/JobQueueDatabaseFixture.php` to install
and drop isolated queue tables. The fixture also supplies controlled claiming,
completion and history setup; consumers create/read Jobs and report progress
through the public Queue API. Run `consumer-fixture-mysql.php` through WP-CLI
with plugins/themes skipped to verify fixture ownership and cleanup safety.


Manager/Runner persistence and fresh schema checks (creates and removes isolated tables):

```sh
wp --skip-plugins --skip-themes eval 'require "/var/www/plugin-tests/joup-queue/tests/registrations-mysql.php";'
```

This verifies unique Manager IDs, shared Manager admission, Runner-to-Manager references,
role-specific updates/deletes, lock release, and stale/missing-Manager orphan recovery.

## Live status

`status-view.php` checks escaping, progress and separate views. `status-ajax.php`
checks administrator authorization and nonce validation. Run the read-only snapshot
integration against isolated tables from `wordpress-docker`:

```sh
docker compose run --rm -T --no-deps wpcli wp --skip-plugins --skip-themes eval 'require "/var/www/plugin-tests/joup-queue/tests/status-mysql.php";'
```

This verifies bounded metadata, all status counts, scheduled Jobs, Runner errors,
and that reading status leaves overdue Jobs unchanged.

## Inline WP-Cron and Status triggers

```sh
php tests/wp-cron-manager.php
node tests/status-polling.cjs
```

These check whole-Job round-robin execution without process launching, empty-Queue
exit, separate runtime/claim settings, heartbeat throttling, failure cleanup,
status permissions/nonces, saved enable switches, browser-origin immediate/60-second triggers and
visibility/pause behavior. Registration MySQL checks also verify independent
WP-Cron admission and the absence of native web-process identities.

Inline execution with real SQL claims and isolated tables:

```sh
wp --skip-plugins --skip-themes eval 'require "/var/www/plugin-tests/joup-queue/tests/wp-cron-manager-mysql.php";'
```

## Execution modes and retained diagnostics

```sh
php tests/execution-modes.php
```

The mode test verifies default single-process CLI execution without native process
dependencies, licensed Multi-Process System Cron, and inline-only WP-Cron. Registration integration checks cover retained failures, replay and
heartbeat rejection, exclusion from admission and orphan termination, stale inline
requests, and retention cleanup that preserves active rows. Installer routing tests
verify that older versions apply CurrentSchema before saving the new version.

`php tests/pro-license.php` verifies free and Pro boundaries,
signature tampering, UTC expiry boundaries, retired WP-Cron options, disabled controls and rejection before native launch. `license-issuer.php` checks the separate publisher tool using temporary test keys; it never uses the publisher private key.

`php tests/launcher-logging.php` verifies real Runner output
before WordPress loads. It covers the configured JobQueue log,
a destination that becomes unavailable, and fallback when PHP's file log is
unavailable. An unavailable WordPress debug directory must not prevent launch.

`php tests/polling-interval.php` verifies that both CLI execution
paths drain queued Jobs without waiting between them, then pause only when no
runnable work remains. Future scheduled Jobs do not count as runnable work.

`php tests/runner-replacements.php` covers process failures,
termination, startup errors, crash-loop limits, deadline/buffer cutoffs, unique
replacement identities, remaining-runtime assignment, timeout recovery, and a
history-write failure that must not postpone replacement.

`php tests/runtime-buffer.php` verifies that sequential System
Cron, sequential WP-Cron and independent Runners all finish their active Job but
start no further Jobs after Runtime minus Buffer. Settings tests verify that
user-selected Runtime above PHP's reference limit is preserved. Registration MySQL tests verify the saved absolute claiming cutoff.

Single-process tests also verify register-all-before-execution ordering, reuse of
Runner registrations, no Manager ready-Queue queries, idle WP-Cron exit, and
cleanup after partial registration failure.

`php tests/round-robin.php` checks construction without Queue
inspection, competing claims, initially empty Queues receiving Jobs on later
rounds, and idle polling/heartbeats. The scheduled-Jobs MySQL test verifies
claims exclude future, already claimed and expired Jobs.

`heartbeat-mysql.php` verifies the actual four-table installer, nullable component
hierarchy, one-row upserts, descendant-based health/admission, Job timeout
recovery, stale-owner protection, completion cleanup, and all hierarchy indexes.

Manager lifecycle tests verify one registration per invocation, Queue assignment
only on Runners, shared Manager IDs across Queues, direct admission counts, and
retention until all native Runners have exited.

`normalize.php` verifies shared identifier rules, boundary/invalid inputs, Queue
alias identity, settings validation without QueueFactory/persistence initialization,
and normalization in all four Job-token read paths.

`node tests/settings-mode.cjs` verifies Disabled/Single-Process/
Multi-Process visibility, disabled hidden inputs, preserved values and readonly
path permissions. Renderer/settings tests cover initial markup for both triggers
and all three modes, malformed selections and existing-option persistence.

`php tests/shared-deadline.php` checks that delayed initial launch
consumes the Manager's shared budget, later Queues cannot reset that budget, and
late-starting native Runners claim no Jobs after the saved cutoff. Replacement
tests verify the exact cutoff survives replacement; database tests verify
registration reload without a new time allowance.

`php tests/log-viewer.php` verifies bounded recent reads, shared-log
filtering, missing destinations, escaped content and Debug-tab layout.

`php tests/info-logging.php` checks INFO lifecycle events, bounded
result summaries, heartbeat success/failure (including zero affected rows), and no
extra heartbeat database reads or result-payload logging.

`php tests/log-ajax.php` verifies authorization, dedicated nonce
checks and server-selected log paths. `node tests/log-polling.cjs`
verifies periodic refresh, safe text, scroll preservation, visibility, pause/resume, request coordination and session-expiry handling.

`php tests/debug-log-openbasedir.php` verifies restricted path
and home-directory checks fail without HTTP output, preserve the filesystem error for the red-X
message, use fallback logging and restore the prior PHP error handler.

`php tests/log-fallback.php` covers blank, accessible custom,
inaccessible custom and unavailable default log destinations.

`php tests/log-reader-factory.php` verifies platform selection
and replacement of filesystem reads through the LogReader contract.

`php tests/job-heartbeat-interval.php` verifies a burst of 434
heartbeat calls creates one write, assigned interval boundaries, immediate progress
counters, new execution owners and failure throttling.
