<!-- Joup JobQueue. Copyright John Upchurch. MIT; retain copyright and license notices. -->

# Joup JobQueue

Joup JobQueue is a standalone, database-backed background Job Queue for
WordPress. Application code creates Jobs during ordinary web requests, and
registered workers process those Jobs later through WP-Cron or WP-CLI.

The plugin is independent of the AMSAS business-application plugin. Any
WordPress plugin can use its public client and worker APIs without accessing
Joup JobQueue database tables directly.

## Features

- logical Queues identified by Job type;
- immutable Job snapshots containing input, result, progress, errors, and
  timestamps;
- FIFO Job processing within each logical Queue;
- safe concurrent Runners using transactional row locking;
- heartbeats, timeout recovery and configurable retry limits for long-running work;
- configurable Job expiration and terminal-record retention; and
- structured debug logging.

## Requirements

- WordPress 6.2 or newer
- PHP 8.1 or newer
- MySQL 8.0 or newer with InnoDB; Job pulling uses
  `FOR UPDATE SKIP LOCKED`
- PHP CLI and WP-CLI for System Cron; `proc_open()` for Multi-Process execution
- Optional operating-system scheduler or external HTTP scheduler for predictable triggers

The deployment package includes the Composer autoloader and runtime
dependencies. Composer is used during development and packaging; it is not
required on the production server.

## Installation

1. Install the `jobqueue` directory under `wp-content/plugins`.
2. Activate **Joup JobQueue** in WordPress. Activation creates the Queue
   schema.
3. Register each application worker on `plugins_loaded` at priority 10 or later
   on every request, including WP-CLI child startup and WP-Cron. See the
   [complete integration example](docs/API.md#integrate-with-the-installed-jobqueue-plugin).
4. Configure system cron to run WP-CLI (recommended). Alternatively, enable
   **Single-Process** on the **WP-Cron** tab under **Settings > Joup JobQueue**.
   WP-Cron has no Multi-Process mode or executable-path settings.
   WP-Cron is disabled by default. An external service can request `wp-cron.php`
   regularly when the site has insufficient traffic.

## Admin settings

Open **Settings > Joup JobQueue** to configure scheduling, Runner defaults, executable
paths, concurrency, polling, heartbeat and process timing, Job expiry, and logging.
Fatal diagnostics are always written to the PHP error log, even when ordinary logging is disabled.
The logger is loaded directly before Composer so bootstrap failures can be reported.
The settings page uses `Server/Ui/Flow/Configuration`, with Adapter,
Endpoint/Action, and Endpoint/Render namespaces.

Saving requires `manage_options` and a valid nonce. Executable-path changes also
require WordPress's plugin-install permission. Invalid configurations are rejected
as a whole; previous values remain intact. Schedule changes take effect when saved.

Explicit CLI options override saved defaults. Saved settings override legacy
configuration constants; constants only seed initial values. New requests/Runners
load the current settings, while existing Runners retain their request snapshot.
See [the settings reference](docs/Settings.md).

## WP-Cron

WP-Cron is disabled by default. When enabled in **Settings > Joup JobQueue**, the plugin
schedules `amsas_jobqueue_run` every 60 seconds by default. Jobs run sequentially
inside the cron request. No CLI executable paths are needed.

WP-Cron intentionally supports only Single-Process execution. Multi-Process was left out to keep web requests simple and compatible with shared hosting. For Multi-Process execution, use System Cron with a Pro license and a host that allows child processes.

## Running Jobs

```bash
wp joup queue run --mode=manager --runtime=60
wp joup queue run --runtime=60 --processes=3
wp joup queue run --queue=jobqueue_keepalive --runtime=60
```

Manager is the default CLI mode. System Cron defaults to single-process execution:
one Manager registers one Runner per selected Queue and processes whole Jobs in
round-robin order. It waits only after a full round finds no work.

With a Pro license, select **Multi-Process** on the System Cron tab to launch separate WP-CLI Runners.
`--processes=N` sets Runners per Queue in that mode. `--queue` selects one registered
Queue, and `--parents=N` overrides Maximum Concurrent Managers for the invocation.
Neither option creates a separate Manager for each Queue.

System Cron Runtime defaults to 600 seconds, with a five-second Runtime Buffer.
Runners stop taking new Jobs at Runtime minus Runtime Buffer and let the active
Job finish. Runtime does not authorize process termination. In multi-process mode,
the Manager supervises all native Runners through exit, including partial startup
failures, and may replace failed Runners within its replacement window.

Heartbeat activity establishes execution health. Missing activity beyond Inactivity
Timeout makes work eligible for recovery; it is not a maximum duration for a healthy
Job. Job timeout recovery uses each attempt's stored timeout and retry limit.
Native process termination requires a retained handle or verified local process
identity. Single-process cleanup never terminates a web-server process.

## Configuration

All Manager settings are available under **Settings > Joup JobQueue**. See
[settings](docs/Settings.md) for defaults and validation. Saved options override
initial constants; CLI options override saved values.

Initial constants: `JOUP_QUEUE_WP_CRON_ENABLED`, `JOUP_QUEUE_MAX_PARENTS`,
`JOUP_QUEUE_WP_CRON_RUNTIME` and `JOUP_QUEUE_DEBUG_LOG_LEVEL`.
Enter a signed Pro license on the **License** tab. See [Licensing](docs/Licensing.md) for offline expiry and the publisher-only issuer tool.

## Public PHP API

Plugins using the installed Joup JobQueue plugin and applications embedding its engine
instantiate `JOUP\Queue\Client\Api\JobQueueFactory` directly. `Client/Api`
contains the concrete factory and Queue classes; `Client/Application/JobWorker`
defines consumer-supplied work, and value types live in `Shared`.

Consumers declare `Requires Plugins: joup-job-queue` and register workers on
`plugins_loaded` at priority 10 or later. They use Joup JobQueue’s autoloader and do not
copy its API classes or add an Joup JobQueue namespace mapping. They can call its loaded
PHP code directly. A factory instance needs no registry:

```php
use JOUP\Queue\Client\Api\JobQueueFactory;

$queue = (new JobQueueFactory())->createQueue('yourplugin_work');
```

The [client integration guide](docs/API.md) provides a complete two-file plugin,
worker registration, authorized Job submission, inspection, error handling, and
CLI verification. It also explains the bootstrap/lifecycle requirements for
embedding the complete engine instead of depending on the standalone plugin.

## Integration model

The CLI adapter calls `JobQueueServer::run()`, which delegates to the Manager
factory. WP-Cron calls the inline Single-Process Manager directly. CLI arguments overlay saved configuration
for that invocation; execution mode and Runner IDs are not persisted.

A consuming plugin obtains a named `JobQueue` from `JobQueueFactory`. The Queue creates
and inspects Jobs and registers a `JobWorker` to process them. `createJob()` returns
the created `Job`; callers obtain its token through `$job->token()`. The worker implements
`executeJob(Job $job, JobPayload $payload, JobQueue $queue)` and reports heartbeats and progress through
the supplied Queue. It needs no type or Queue constructor parameter. Application
services can coordinate Queue operations without a separate client base class.

The server prepares separate immutable Manager and Runner settings. Each Runner
requires its assigned opaque ID and loads its Queue/timing assignment through the
server. The Manager launches it with `--mode=runner --runner-id=ID` and owns its
registration lifecycle; the Runner only reports activity.

Each invocation owns one Manager registration. Its Runners own Queue assignments,
and Jobs retain their assigned Runner IDs. Single-process mode reuses Runner
objects; multi-process mode starts registered Runners in separate WP-CLI processes.
Managers do not inspect Queue contents. Runners claim work atomically.

`peekQueue()` and `peekJob()` return metadata without payloads or final results.
`getJob()` returns the Job, its available outcome, and a separate payload.
`getJobPayload()` and `getJobResult()` load input or outcome separately.

The **Joup Queue Keepalive** plugin is both a development diagnostic and a
small, working integration example.

## Documentation

- [Architecture](docs/Architecture.md)
- [Client API and integration guide](docs/API.md)
- [API source directory](plugin/src/Client/Api/README.md)
- [Settings](docs/Settings.md)
- [WordPress lifecycle and scheduling hooks](docs/Hook-API.md)
- [Deployment](docs/Deployment.md)
- [Keepalive integration example](../jobqueuekeepalive/docs/Integration-Example.md)

Managers finish Runner registrations without recovering their Jobs early.
Finished Manager and Runner records remain until history retention cleanup. Timeout recovery retries the whole Job; workers should make external
effects idempotent. A late heartbeat, progress update or result from an old Runner
cannot modify a replacement attempt.

Timeout recovery is bounded by each Job's stored `retry_limit` (default 3 retries
after the initial attempt). Once exhausted, the Job is marked Failed. A zero limit
disables automatic retries. Counts survive new claims and are available through
`retryCount()`/`retryLimit()` on Job snapshots and summaries.
