<!-- Joup JobQueue. Copyright John Upchurch. MIT; retain copyright and license notices. -->

# Joup JobQueue deployment

The final plugin identity is **Joup JobQueue**, installed as `joup-queue`, with the
PHP namespace `JOUP\Queue`. Install matching AMSAS and Queue Keepalive packages
when upgrading consumers. Deactivate the earlier queue plugin before activating
the renamed package. Existing queue tables, saved options and scheduled cron
identifiers are retained. Update system cron commands to `wp joup queue run`.

## Provider and worker startup

Install and activate Joup JobQueue before activating a dependent worker plugin. The
consumer declares `Requires Plugins: joup-job-queue` and uses the provider's loaded PHP
API directly; it needs no copied client or bundled engine. Follow the
[client integration guide](API.md) for worker registration and submission.

Register workers on `plugins_loaded` at priority 10 or later on every startup,
including each spawned WP-CLI child. Registration is process-local. The scheduler
can only discover registered Queues, so activation-only registration or excluding
the worker plugin through `--skip-plugins` leaves its Jobs unprocessed. Creating a
Job and arranging a processing trigger are separate operations.

## WP-Cron scheduling

WP-Cron is disabled by default. Enable it under Settings > Joup JobQueue to schedule
`amsas_jobqueue_run` every 60 seconds (configurable). Its default single-process Manager runs inside the
WordPress request without launching processes or requiring CLI executables. It
registers Runners for selected registered Queues and processes whole Jobs in
round-robin order. It exits after an empty round. Runtime defaults to the detected
positive PHP execution limit, or 20 seconds if unavailable or unlimited. Runners
stop taking new Jobs at Runtime minus Runtime Buffer;
web-request limits still apply to any active Job. Use system cron for long Jobs.

WordPress needs traffic or an external request to `wp-cron.php` to trigger due
events. The Status tab also provides administrator-only manual and visible-tab
60-second triggers. These request ordinary WP-Cron and cannot force future events
to run early. Disabling the setting removes only Joup JobQueue's recurring event.

`JobQueueManager::create()` always selects Single-Process execution for WP-Cron.
WP-Cron intentionally supports only Single-Process execution. Multi-Process was left out to keep web requests simple and compatible with shared hosting. For Multi-Process execution, use System Cron with a Pro license and a host that allows child processes.

System Cron defaults to Single-Process. Select Multi-Process (Pro) only when a
license is present and the host permits child processes. The CLI Manager reuses
its current PHP executable, WP-CLI entry point and site context to launch Runners.
There are no executable-path settings on the WP-Cron tab.

## CLI processing

```bash
wp joup queue run --mode=manager --runtime=60
wp joup queue run --runtime=60 --processes=3
wp joup queue run --queue=jobqueue_keepalive --runtime=60
```

CLI defaults to Manager mode and sequential single-process execution. It polls
until its runtime expires, finishing an active Job before returning. The process
supervision details below apply only in multi-process mode. One Manager selects
registered Queues and creates all Runner registrations for that invocation. Children are launched internally as:

```bash
wp joup queue run --mode=runner --runner-id=2dcb7d19d8a044afbe345f7a93a79862
```

The ID is the Manager-created registration's unguessable random primary key. The Runner startup path
loads the assigned Queue and execution settings from that record. Runner mode
does not accept Queue, runtime, Runner-count, or Manager-limit arguments. A Runner
never creates or removes its own registration; it reports activity and the Manager
owns cleanup after process exit. Do not reuse IDs to start additional Runners.

Plugin initialization in `joup-job-queue.php` checks installation for both servers and
Runners, including when they use different application hosts. Schema changes are
serialized by the fixed MySQL advisory lock `JOUP_QUEUE_INSTALL` (30-second wait).
After locking, the installer refreshes its version check; current schemas skip
DDL unless force update is enabled. The lock is released on success or failure.
Missing or differing schema versions apply CurrentSchema. Activation uses the
same path and provisions storage before consumers submit Jobs. Explicit force
updates reapply the baseline. No historical migrations or data conversions are
included; reset obsolete test tables before installing this baseline.
JobQueueManager itself does not install schema.

Each invocation creates one Manager registration. Each selected Queue receives one
Runner in single-process mode. Multi-process mode uses **Runners per Queue**, or
`--processes=N`, uniformly across selected Queues. `--parents=N` sets the concurrent
Manager limit for that trigger; it does not limit the total number of Runners.

System Cron Runtime defaults to 600 seconds. All Runners stop claiming at Runtime
minus Runtime Buffer and finish an active Job. In multi-process mode the Manager
retains every native handle through exit, reads the Runner report, and finishes its
registration. Terminal diagnostics remain for one day by default under
**Settings > History**. Job recovery waits for the Job's stored inactivity timeout.

Runners report lifecycle state through `RunnerStatus` and completion or execution
failure through `RunnerResult`. A handled Job failure stays in `JobResult` and does
not stop its Runner. Startup failures before WordPress loads appear in the child
log. The Manager reports startup failures when it observes the process exit.

Runtime does not authorize termination. In multi-process mode, missing Runner or
Job activity beyond **Inactivity Timeout (seconds)** allows the Manager to request
termination. It waits **Termination Grace Period (seconds)** before forcing the
process to stop if needed. Idle Runners report their own activity. In single-process
mode, descendant activity establishes the Manager's health; waiting Runners do not
time out independently.

Admission uses a short database lock and separate limits for WP-Cron and System
Cron. Each Manager and Runner has a unique registration ID. Later invocations can
terminate stale local orphan Runners only after verifying PID, host/boot scope and
process-start identity. Unknown identities and Manager processes are never targets.
Atomic Job claims coordinate Runners across both triggers.

## System cron and Docker

Compose mounts the development-only `wordpress-docker/scripts/local-cron-loopback.php`
as a WordPress MU plugin. It routes localhost cron loopbacks to the WordPress
service over the Compose network, retaining WordPress's lock token and request
arguments. This allows native cron requests to work when the browser-facing URL
is `localhost:8080`, which is not a listener inside the container. The Status tab
requests `wp-cron.php` directly from the browser. The local routing helper is not
part of the published JobQueue package.


Invoke the Manager regularly. This example runs every minute; choose a schedule
your host permits:

```cron
* * * * * wp joup queue run --runtime=60 --path=/path/to/wordpress >> /path/to/queue.log 2>&1
```

The Manager waits for native Runners to exit, so temporary containers also work. The supplied
`wordpress-docker/scripts/run-jobqueue.sh` uses `docker compose run --rm --no-deps
wpcli`; no persistent CLI container is required. Database admission limits
concurrent Managers. `scripts/setup-jobqueue-cron.sh` installs the local cron entry.

Child stdout/stderr, including startup failures before WordPress loads, use
`Debug::openLogStream()`. Debug opens the configured JobQueue log, falling back
to PHP's file log or standard error when a file destination is unavailable.
The launcher forwards the WordPress path,
site URL, user and relevant local WP-CLI context to each child.

Containers and hosting services may forcibly stop processes; the plugin cannot
prevent shutdown by the host. A later invocation retries overdue in-progress Jobs within their stored retry
limit, otherwise marking them Failed
using the heartbeat timeout stored by each claiming Runner. This database recovery
works across replacement containers and hosts and does not change stored timeout
values. Process termination is a separate operation: orphan cleanup is local to the host/container that can verify the stored process
identity. Linux uses /proc kernel start ticks and boot/PID-namespace scope; macOS
uses ps start time (whole-second precision) and boot identity; Windows uses UTC
start ticks and a process handle. Process titles are not used. Unreadable identities
are unknown, not proof of exit, and are never killed. Unix orphan inspection and
signaling are separate calls, with a small unavoidable PID-reuse race.

## Logging

Enable `WP_DEBUG` and select **Log Level** under
**Settings > Joup JobQueue > Logging > Log Settings**. All nonfatal entries,
including ordinary errors, require `WP_DEBUG`. Fatal entries are always logged,
regardless of `WP_DEBUG` or Log Level. A constant can supply the initial
default before settings have been saved:

```php
define('WP_DEBUG', true);
define('JOUP_QUEUE_DEBUG_LOG_LEVEL', 4);
```

Levels are `0` disabled, `1` errors, `2` warnings, `3` information, and `4`
trace. Saved settings override the initial constant. Fatal errors always log.
Production deployments should choose the least verbose level that meets
their operational needs.

## Operational checks

- Confirm that WP-CLI loads WordPress and all required worker plugins.
- Confirm that the scheduler runs as a user permitted to read the WordPress
  installation and any application-owned files.
- Confirm that worker plugins register on every startup, including spawned CLI
  children. Registering a worker does not execute work during a web request.
- Monitor failed and stale Jobs through application-specific diagnostics.
- Keep application files and business records under application-owned
  retention policies; Joup JobQueue manages only its own Queue records.

The development-only **Joup Queue Keepalive** plugin can verify that Jobs
can be created and processed, but it is not required in production.

See the [client API](API.md), [lifecycle hooks](Hook-API.md), and
[admin settings reference](Settings.md) for all defaults, validation rules,
and configuration precedence. System cron timing itself remains managed by the
host scheduler.

Runner IDs contain 32 random hexadecimal characters. Unknown or finished IDs
cannot start a Runner. Keep IDs internal; they identify assignments and are not
an authorization boundary against privileged server or database users.

## Dedicated logging

Set **Log File** under Logging > Log Settings to an absolute filename, for example
`/home1/uuuxczmy/logs/joup-queue.log`. Leave it blank to use WordPress/PHP's
configured default log. Startup errors before settings load use the default log.

Debug creates missing parent directories with mode 0750, subject to the system
umask. PHP creates the log file on the first enabled message. Web PHP and WP-CLI
must both have write access. Use a location outside the public web directory.
Entries include UTC timestamps. Configuration or write failures fall back to the
normal PHP error log. With a blank setting, logging remains unchanged.
`Debug::setLogFile(null)` restores normal PHP logging. Log rotation is managed
outside the plugin; this change does not limit file growth.

Log File displays the detected PHP account home directory before its input. Relative
paths such as `logs/joup-queue.log` are resolved against that directory when saved.
The saved absolute destination is shared by web PHP and WP-CLI. Absolute paths
remain supported. When home detection is unavailable, enter the full path.

The Log File access indicator shows a green check for a writable saved destination
or red X when access fails. For a missing directory, it checks whether PHP can
create it under the nearest existing parent. The check does not create files and
refreshes when the page loads after saving. A blank setting uses the default log
and has no custom-file indicator.

### Logging tab log viewer

The Logging tab contains Log File and Log Level above a read-only viewer.
The viewer refreshes every five seconds while visible. Pause updates stops automatic
refresh; Resume updates restarts it. Polling never submits or replaces the form. The reader examines only the last 256 KB
and displays at most 500 lines in chronological order. Shared WordPress/PHP logs
are filtered for `[Joup][Queue]`; dedicated logs display all recent lines.
Missing or unreadable files display a message. Only administrators with
`manage_options` may access the page; its response disables browser caching.
The adapter selects the path from saved settings or WordPress/PHP configuration,
never from request parameters. Log text is escaped before display. Logging options
retain the existing Settings API authorization, nonce and partial-save handling.

Log polling uses an administrator-only, nonce-checked AJAX endpoint and the saved
log destination. Hidden pages stop polling and abort pending reads. Requests never
overlap; expired sessions stop further polling. Text updates use textContent, and
scrolling follows new entries only when the viewer was already at the bottom.

The viewer uses PHP’s active `ini_get('error_log')` destination when Log File is
blank; it does not interpret WP_DEBUG_LOG. An inaccessible configured file triggers
a visible warning and a filtered view of that default log. If neither file can be
read, the viewer reports both failures. A readable custom file is shown directly.

Default-log resolution belongs to the LogReader contract. Its PHP adapter resolves
null or blank input through `ini_get('error_log')`. The flow action passes the
saved filename and requests the default through that same contract on fallback;
UI adapters do not resolve filesystem destinations themselves.

## Table naming baseline

Queue storage uses the WordPress site prefix followed by `joup_queue_job`,
`joup_queue_manager`, `joup_queue_runner` and `joup_queue_heartbeat`.
Each CurrentSchema table definition has that exact suffix as its filename.
This remains a fresh baseline without historical data migration. Reactivate
Joup JobQueue to force CurrentSchema installation when testing an unchanged plugin
version. Existing tables under an older prefix are not renamed or deleted by
this installer, and their Jobs are not moved into the new tables.
