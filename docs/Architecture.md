<!-- Joup JobQueue. Copyright John Upchurch. MIT; retain copyright and license notices. -->

# Joup JobQueue Architecture

## Purpose

Joup JobQueue separates work requested during an HTTP request from work that may be
too slow or resource-intensive to complete within that request. The web-facing
application records a Job, while a WP-CLI process or WP-Cron callback later pulls and executes it.

Joup JobQueue owns Queue state and Queue persistence. An integrating plugin owns the
meaning of its Job type, input data, work, result data, and any related business
records or files.

## Source layout

```text
src/
  Client/
    Application/ # JobWorker interface implemented by consuming plugins
    Api/         # JobQueueFactory and JobQueue concrete public classes
  Shared/      # Job, JobPayload, JobProgress, JobStatus, JobResult, Debug
  Server/
    JobQueueServer.php # Compatibility entry for CLI integrations
    Bootstrap/ # Wiring registers the server adapters
    Adapter/   # JobQueueWpCliAdapter and JobQueueWpCronAdapter
    Application/
    Infrastructure/
    Ui/
```

Shared types have no Client or Server dependency. Client/Api implements the public PHP API
and delegates storage and worker registration to Server. Server owns execution, persistence, supervision and
settings. These folders organize the two sides of one Queue capability rather
than creating separate business domains.

## Bootstrap and lifecycle

The main `joup-job-queue.php` loads Debug directly before Composer, then configures settings
and logging inside the bootstrap try/catch. It then registers activation and
deactivation callbacks, initializes schema, and calls
`Server/Bootstrap/Wiring::register()` outside that try/catch. Both server and Runner
processes initialize through this file. Installation is plugin lifecycle work,
not a responsibility of `JobQueueManager` or `JobQueueRunner`.

The WordPress `JobQueueInstaller` checks the stored schema version. When an update
is needed or forced, it acquires the single MySQL advisory lock
`JOUP_QUEUE_INSTALL`, waiting up to 30 seconds. It discards the cached version
option and rechecks after acquiring the lock so a waiting host can skip an update
already completed by another host. Missing or differing versions apply the complete
`CurrentSchema` baseline and save its version after success. Explicit force updates
also reapply that baseline. No versioned migrations or historical data conversions
are included. Existing test installations with obsolete structures require a table
reset. All schema work runs under the lock, released in `finally` on failure too.

`CurrentSchema` defines all four tables. Schema targets use the plugin version.
Future schema changes must update this baseline.
A lock timeout/error stops initialization rather than proceeding without a lock.

The lock intentionally has no database or prefix suffix. All instances sharing
the MySQL server coordinate through the same lock, including processes on different
application hosts. DDL implicitly commits in MySQL, so this is an advisory lock,
not a transaction. Forced updates remain serialized; a current version otherwise
returns without locking or DDL.

`Server/Bootstrap/Wiring` registers the CLI, WP-Cron, and admin settings adapters.
Activation uses the same baseline installation path and reconciles the
recurring event; deactivation
removes that event while retaining queued data. The main file owns this lifecycle
directly; there is no module/runtime or application schema-installer abstraction.

## Client contract

`Client/Api` contains the concrete `JobQueueFactory` and `JobQueue` classes. Consumers
instantiate the factory directly; Queues with the same normalized name share one
instance within the process. No registry or interchangeable client backend is
needed. `Client/Application/JobWorker` remains an interface because consumers
implement their own work. Workers receive the concrete API Queue and Shared values.

The installed plugin and embedded engine expose the same API. Consumers of the
installed plugin depend on its autoloader and initialize after it on
`plugins_loaded` at priority 10 or later, after all plugin files have loaded.
The engine initializes schema and adapters from its main plugin file for every
process; the installer coordinates schema changes through its advisory lock.
The dependency header does not establish plugin file load order. Workers must be
registered again in each child process; their registration is not persisted.
Keepalive is the working integration example. See the
[client guide](API.md) for installed-plugin integration and explicit bundled-engine
bootstrap/lifecycle wiring. Both modes require the WordPress-backed engine.

## Core concepts

### Logical Queues

Each Job has a string type. That type acts as the logical Queue name and links a
client to the worker registered to process that work.

### `JobQueue`

A configured `JobQueue` instance owns one logical Job type and provides Job creation,
inspection, and worker registration. It gives application code a client API for
status and results without exposing tables. Application-specific services can
coordinate those operations; no separate client base class is required.

### Worker

A worker implements `Client/Application/JobWorker` and receives a pulled `Job` plus the owning `JobQueue`. The Queue registers it for a type; the worker does not store a type
or register itself. It returns a `JobResult` and does not pull, complete, or fail
Queue records directly. The Runner dispatches Jobs using the registration mapping.

### Job values and storage mapping

`Job` holds immutable metadata and nested `JobProgress` counts. `JobStatus` describes
its lifecycle, `JobPayload` contains worker input, and `JobResult` contains optional
returned data and an error. There is no metadata superclass or duplicate model.

`peekQueue()`, `peekJob()`, and claiming read metadata projections that exclude
input JSON, returned JSON, and error text. The Runner explicitly loads the claimed
Job and payload together before execution. `getJob()` also loads the final outcome
for completed/failed Jobs. `getJobPayload()` loads input alone. `getJobResult()` loads only the finished outcome, without the payload.

The application finishes an owned Job using `withResult()`; repositories map that
snapshot to storage. SQL columns and JSON remain infrastructure details.

### Factory

The public `JobQueueFactory` creates configured Queues and caches them by canonical
trimmed, lowercase ASCII name within the PHP process. Names allow 1-100 letters,
digits, underscores, or hyphens. Case variants are aliases, not separate Queues. Factory instances share that cache and storage.
Workers need no factory dependency because execution receives the owning Queue.

### Server, Manager, and Runner

`Server/Application/JobQueueManager` is the context-selected Manager contract/factory.
It always selects `SingleProcessManager` for WP-Cron; System Cron can also select the Pro `MultiProcessManager`. `JobQueueServer` delegates existing CLI
integrations to the factory. The
existing CLI modes remain `manager` (default, the server orchestration branch)
and `runner` (one assigned System Cron Runner). System Cron starts its Manager in WP-CLI. WP-Cron deliberately has no native process-launch path.

- **Server settings:** normalized configuration, selected Queues, counts, admission
  limit, execution mode and optional Runner ID.
- **Manager configuration:** invocation-wide Runtime, Runtime Buffer, admission,
  Runner count and termination grace. These orchestration controls do not belong
  in an individual Runner assignment.
- **Runner settings:** required Runner ID and its Queue/timing assignment loaded
  from its registration. The Runner neither creates nor removes registrations.

On startup, a Multi-Process Manager cleans verified stale local orphaned Runners. It returns overdue Jobs to pending using the timeout
stored with each execution, expires old Jobs, and admits a new server invocation.
Only then does it start its Queue Runner supervisors. Unknown/foreign process identities are never
signaled; database Job recovery does not depend on host identity.

Each invocation creates one Manager registration. Its Runners may process different
Queues, but every Runner references the same Manager ID. Queues belong only to
Runner assignments, and Jobs reference their assigned Runner IDs. Manager records
contain neither a Queue name nor a separate server-group ID. A short named lock
and transaction admit one Manager against the trigger's concurrency limit.

The Multi-Process Manager uses per-Queue supervisors to register its Runners, launch them, and retain their native
handles. The Multi-Process Manager starts the Queue supervisors, then polls them
in turn.
`JobQueueProcessSupervisor::poll()` performs one supervision pass without sleeping or waiting
for a live child. Database failures retry on later polls while every other Queue
continues receiving supervision. The Manager sleeps between supervision passes.

When a Runner exits, its Manager collects the dead process handle and finishes its
registration. No Job is recovered simply because its Runner exited. When all native Runner handles have closed, the Manager attempts final Runner
and Manager status reports once. Failed reports are logged; they do not delay exit. Completed Manager and Runner diagnostics are retained for the configured period (24 hours by default). Partial
startup errors still supervise all previously launched children before propagating.

Runner IDs are random 32-character hexadecimal primary keys. The launcher passes
only `--mode=runner --runner-id=ID`; Queue and timing come from the registration.
`RunnerActivity` reports a `RunnerStatus` containing lifecycle state and last
own activity time. Job reports never call Runner or Manager heartbeat methods. Startup and shutdown
reports are immediate. Waiting and processing state changes are kept in memory
and included in the next heartbeat when the reporting interval elapses. Only a
changed state writes to the Runner table. Routine reports call `heartbeatRunner()`
and write only to shared heartbeat storage. Zero changed rows are accepted without
a fallback registration lookup; actual database errors still propagate.

`Server/Application/RunnerStatus` has four states: `PENDING_STARTUP`,
`WAITING_FOR_JOB`, `PROCESSING_JOB`, and `SHUTTING_DOWN`.
`Server/Application/RunnerResult` records normal completion or the exception class,
message, source location, and stack trace that stopped startup/execution. A handled
worker failure belongs to `JobResult` and does not make the Runner fail.

The Manager creates each registration as pending startup. The Runner reports
waiting only after initialization succeeds and reports processing before loading
and executing claimed input. On normal completion it reports shutdown and a
successful result; an escaping exception records a failed result and is rethrown.
If failure occurs before WordPress/provider code can report, the registration
stays pending and the diagnostic remains in the child log.

After observing exit, the Manager closes the native handle and keeps its exit
code while reading status/result. An exited pending Runner is reported as a startup
failure, including its exception message or exit-code/log fallback. Execution
errors remain in the Runner log. If report reads fail after process exit, the Manager logs the error and uses the
native exit code without waiting for the database or closing the handle twice. The Manager then finishes the Runner registration;
status/results are retained diagnostics, subject to shared History Retention (hours).

## Scheduling adapters

Both trigger adapters select execution mode through the Manager factory. The
single-process implementation is the compatible default for WP-Cron and CLI. It
rotates whole Jobs across all registered selected Queue Runners. WP-Cron returns on idle; CLI polls
within its runtime and heartbeats while idle. The multi-process implementation
retains per-Queue native supervision through `JobQueueProcessSupervisor` and can
be explicitly enabled for System Cron with a Pro license. CLI-assigned child invocations always
use their active, multi-process registration regardless of later settings changes.

`JobQueueRunner::run()` polls in native children; `runOnce()` handles one complete
Job in the sequential Manager. Both call the same ownership-checked execution and
completion method. Inline activity retains heartbeat intervals between Jobs.

Registrations store execution context/mode, Active/Finished/Failed status,
completion time and diagnostics. Finishing is idempotent; terminal records cannot
be replayed or heartbeated and are excluded from capacity and process termination.
Cleanup marks Managers with overdue heartbeats Failed in both modes, making their
diagnostics eligible for retention cleanup. Native Runners retain independent
health and process-identity checks. Cleanup purges only expired terminal history.
Single-process health is determined
by the latest activity in the Manager hierarchy; waiting Runners are not monitored independently. If the
Manager times out or is no longer active, its active inline Runners are marked failed without pretending to terminate a web-server process. A completed
Job retains its Runner ID even after diagnostic history expires. CurrentSchema defines the Manager, Runner and heartbeat tables.

## Concurrency and recovery

FIFO `FOR UPDATE SKIP LOCKED` claims let multiple workers safely share a Queue.
There is no global child-process cap or Queue ownership lock. Runtime ends new
claims only; active Jobs may finish later. Each Manager terminates an inactive
child through its retained handle, escalating after the grace period. Only
verified local PID/start identities may be used for orphan Runner process signals.
Single-process Managers run in the invoking request or WP-CLI process. Only System Cron supports Multi-Process execution. Manager process identities are diagnostic
only; cleanup never terminates a Manager
or a web-server process. WP-Cron and system-cron admission limits are independent.

## Lifecycle

```text
PENDING -> IN_PROGRESS -> COMPLETED
                       -> FAILED
PENDING -> EXPIRED
```

Workers report heartbeats and progress through the owning `JobQueue`, passing the
`Job` snapshot supplied to `executeJob()`. Claiming stores the Runner ID and
`job_timeout`. Heartbeats update activity without changing that timeout.

JobQueueManager startup handles overdue in-progress Jobs across hosts using each
execution's stored timeout and retry limit. It returns Jobs with retries remaining
to pending and increments their retry counter; exhausted Jobs become Failed. It clears the previous attempt's owner,
progress, result and execution timestamps for another attempt; input, identity,
expiry and stored timeout remain. The retry count is never reset on claim. A new claim assigns the next Runner and its timeout. This is a
retry of the whole Job, so workers must make external effects idempotent where
repetition matters.

Every heartbeat, progress update and terminal write checks both in-progress
status and the assigned Runner ID atomically. A late write from a previous Runner
cannot change a Job already recovered or claimed by a replacement. Runner exits
and registration deletion never recover Jobs early. Managers invoke timeout recovery on startup and before Runner replacement.
Runners do not recover a Job simply because another Runner exited.

Pending Jobs expire when their configured deadline passes. Maintenance expires overdue
waiting Jobs with one guarded bulk update and logs the affected count. Terminal Job history uses a separate retention period measured from `completed_at`. Terminal records and results are eligible for removal only after that retention period. In-progress
Jobs are governed by heartbeat handling rather than ordinary expiration.

## Boundaries

Integrating plugins use concrete `JobQueueFactory` and `JobQueue` classes in
`JOUP\Queue\Client\Api`, implement `Client/Application/JobWorker`, and use
`Job`, `JobPayload`, `JobProgress`, `JobStatus`, and
`JobResult` in `JOUP\Queue\Shared`. Manager, Runner, and
JobWorker registration storage remain internal. Persistence classes,
database column names, repository operations, and Queue locking remain internal
to Joup JobQueue. Application-specific retry decisions, business records, generated
files, and cleanup policies remain the integrating plugin's responsibility.

## WordPress integration

`JobQueueWpCliAdapter` and `JobQueueWpCronAdapter` live directly under
`Server/Adapter`; their names identify the WordPress integrations. Joup JobQueue operations and
worker registration use `Client/Api` directly. There is no separate hook transport
or copied client package. See the [lifecycle hook reference](Hook-API.md).

## Configuration flow

Manager configuration and individual Runner assignments validate during construction and throw
`InvalidArgumentException` for invalid values. `JobQueueServerSettings::fromArray()`
creates through its private validating constructor; omitted fields use defaults,
but explicitly supplied nulls are rejected. The configuration and Runner constructors enforce
the same policy ranges from the server's rules and require heartbeat intervals to
be shorter than timeouts. Queue assignments use `Shared/Normalize::jobqueueIdentifier()` directly, without
constructing Queue or persistence objects. Parent-assigned identities remain opaque.

`Server/Application/Settings/JobQueueServerSettings` validates complete normalized
adapter input. CLI starts with repository defaults/saved configuration and overlays
only supplied options. Cron uses repository
configuration. Mode and Runner ID are execution-only and are neither persisted
nor editable through the admin form.

`JobQueueManager::create()` selects orchestration. The selected implementation prepares
an individual `JobQueueRunnerSettings` assignment with a new identity before
registration. Inline execution receives that same object; native Runners load
the saved assignment. There is no separate group-settings object. The Runner uses
its own settings, not Manager/global settings. The WordPress settings repository
owns option storage; both installed and embedded engines use WordPress persistence.

`Server/Ui/Flow/Configuration` uses Adapter, Endpoint/Action and Endpoint/Render
namespaces. The adapter owns WordPress menu registration, capabilities, and nonce
checks, the form destination, hidden nonce/referer fields, and the
effective logging policy. The request class normalizes tab selection. `JobQueueSettings` validates
configuration and obtains storage through `Options::create()`. The status action
loads monitoring data, and the renderer produces
plain HTML with PHP escaping. The renderer uses no WordPress functions or globals;
it accepts permission flags, a trusted form URL, hidden fields and a PHP time-limit
reference from its adapter. Interface text is English; no translation map, callback
or WordPress translation calls are used.
No classes from the separate AMSAS application plugin are imported. Successful saves
refresh the request snapshot and reconcile the recurring WordPress event.


## Logging

`Shared/Debug` formats and writes diagnostics using a numeric threshold supplied
through `Debug::setLogLevel()` and a caller-selected prefix through
`Debug::setPrefix()`. Its logging behavior follows AMSAS's utility, while its
diagnostics remain independent of WordPress. It reads no application settings,
environment variables, or WordPress configuration. Plugin startup and the settings adapter
supply the effective level, limiting output to errors when `WP_DEBUG` is off.
The logger defaults to disabled until configured.

The plugin supplies `[Joup][Queue]`; AMSAS supplies `[AMSAS]`. Trace (4) marks
function entry and exit; Info (3) describes operations and outcomes. Exception
stack traces are recorded at Error (1). `Debug::phpInfo()` and `Debug::dumpEnv()`
inspect only the PHP environment. WordPress database inspection belongs to
`Server/Infrastructure/Persistence/Wp/Support/WpEnvironment`: `dbInfo()` returns
database details, and `dumpEnv()` logs both PHP and database information on explicit
request. No shared logging code accesses `$wpdb`.

The public `JobQueueFactory` deliberately wires the concrete `WpJobRepository`;
that is composition, while all WordPress database operations remain inside the
repository. The child bootstrap `run-wp-cli.php` lives beside
`Infrastructure/Process/Wp/WpCliProcessLauncher.php`.


A Manager handles supervision database failures inside its main monitoring loop.
It retries necessary health reads and process identity capture while
continuing to inspect retained process handles. A failed query does not authorize
termination, and `proc_close()` is used only after exit is observed. Completion requires all native Runner processes to exit. Final reports are
best-effort and do not keep the Manager alive. The Manager attempts its final status write once, logs any failure and
exits. Startup cleanup detects a registration left active after reporting fails.
A database outage must not keep an otherwise finished Manager alive. Startup exceptions also pass through this supervised cleanup before
propagating.

## Function tracing

Methods with entry/exit tracing use this pattern:

```php
Debug::trace('Entering', __METHOD__);
try {
    // Function body, including validation and early returns.
} finally {
    Debug::trace('Exiting', __METHOD__);
}
```

An exit trace means control is leaving the function, including when an exception
propagates; it does not mean the operation succeeded. Existing transaction,
process-supervision and resource-cleanup blocks remain inside this outer block.
PHP process termination (`exit`, forced termination or a crash) cannot guarantee
an exit trace. Debug internals are excluded to avoid recursive logging, as are
startup-error callbacks that execute before the autoloader/logger is available.
Interfaces and third-party code are not instrumented. Simple constructors and
small heartbeat/normalization helpers need not add tracing-only bodies.

Trace output requires Log Level 4 and `WP_DEBUG` enabled. Every nonfatal
level, including Errors, requires `WP_DEBUG`; fatal reporting is unconditional. The
logger's `TRACE_MAX_DEPTH` constant filters deep PHP frames; INFO, WARN and ERROR
remain independent of that depth limit. Every emitted line includes the cached PID.

Run `php tests/function-tracing.php` from the repository root to
check entry/exit pairing through nested calls, early returns and exceptions.

## Claim deadlocks

A MySQL claim deadlock (error 1213) is rolled back and treated as no work for that
poll. The existing Runner takes its normal polling pause and tries again while
runtime remains; there is no separate retry loop, counter or deadline. The worker
has not executed, and the Job remains available. Other database errors, including
lock-wait timeouts, propagate. A rollback failure also propagates rather than
being treated as an empty poll.

Run `php tests/claim-deadlock.php` to verify rollback, subsequent
polling and propagation of non-deadlock errors.

## Retry policy

New Jobs snapshot the configured `retry_limit` (default 3). The persisted counter
counts timeout retries after the initial attempt. Cleanup conditionally updates
only an overdue in-progress row: retry if `retry_count < retry_limit`, otherwise
fail it. Concurrent sweeps therefore handle an attempt once. A final failure keeps
its last progress/result and records the exhausted-limit reason. Jobs explicitly
failed by workers do not enter automatic timeout recovery. Retry count/limit are
included in full snapshots and lightweight summaries without loading payloads.

WP-Cron intentionally supports only Single-Process execution. Multi-Process was left out to keep web requests simple and compatible with shared hosting. For Multi-Process execution, use System Cron with a Pro license and a host that allows child processes.

Failed native Runners can be replaced within the Manager's original runtime
window minus its context-specific buffer. The Manager attempts to save terminal
Runner history before replacement, logs failure without waiting, runs normal Job
timeout recovery, and reuses the original cutoff. Each Runner slot allows up to three replacements
per Manager invocation to bound crash loops. Partial startup failure cancels
replacement while preserving supervision of existing child handles.

The Manager is the official timekeeper in both modes. It computes one cutoff at
Manager execution start plus Runtime minus Runtime Buffer, before maintenance or
startup. All Runners and replacements use that exact cutoff, saved as
`claim_deadline` in their registrations. No Runner starts a new clock after launch. Individual Runner assignments require an explicit valid cutoff. Runtime is user-controlled; PHP limits
are informational and may supply the initial WP-Cron single-process default but
never cap the configured value or deadline. Runtime and Runtime Buffer remain top-level Manager configuration only; per-Queue assignment objects carry the already-calculated cutoff. Runner registrations and
Runner settings contain only the absolute claiming cutoff. Replacements reuse
that cutoff without recalculation.

Managers do not inspect Queue contents in either execution mode. They create
Runners for the registered selected Queues regardless of current work. Each
Runner checks/claims its own Queue. Single-process Managers use `runOnce()` results
to detect a fully empty round; multi-process Managers supervise processes without
ready-Queue queries.

## Hierarchical heartbeat storage

`joup_queue_heartbeat` stores one current row per component. Stable keys are
`manager:ID`, `runner:ID` and `job:ID`. All rows contain `manager_id`; Runner rows
also contain `runner_id`, and Job rows contain all three IDs. `heartbeat_at` is UTC.
Each component updates only its own row. No report updates an ancestor row.
Heartbeat reports never write timestamps to Job, Manager or Runner tables.
Metadata and status queries read shared activity. Legacy component timestamp
columns remain nullable for compatibility and receive no runtime writes.

Manager health reads the newest timestamp for its Manager ID; Runner health
reads the newest timestamp for its Runner ID; Job recovery reads its Job ID.
These lookups use ID/time indexes with descending timestamp order and LIMIT 1.
The table also indexes Manager/Runner and Manager/Runner/Job combinations.

Heartbeat Interval throttles Manager/Runner reporting and native Runner health
checks. Workers must report Job activity during long tasks. Maintenance removes
inactive or stale-owner rows before health checks; normal completion removes
the component's own row. Diagnostic timestamp snapshots in the component tables
remain for existing metadata/history readers; shared heartbeat rows alone supply
current health.

Queue names and Job-token inputs share `Normalize::jobqueueIdentifier()`: trim
surrounding whitespace, require 1–100 ASCII letters/digits/underscores/hyphens,
and lowercase ASCII letters. Invalid characters are rejected, never silently
removed. Generated Job tokens remain 64 lowercase hexadecimal characters.
Manager/Runner identities and OS process-start values are passed through unchanged.

Manager and Runner status, completion and scheduled heartbeat reports are
best-effort. Failed reports log an error and return; they never change a Job result
or replace a real execution error. Native exit status remains authoritative when
reports are missing or unreadable. Registration and Job state writes remain strict.
The CurrentSchema table files contain schema declarations and checks only. Queue names are normalized on API writes; the baseline declares their collation.

### Log-reader boundary

`Infrastructure/Logging/LogReader` defines bounded snapshot reads and selects its
adapter through `create()`. WordPress/PHP platforms use
`Adapter/Php/PhpLogReader`; `UP_LOG_READER_IMPLEMENTATION` selects a contract
implementation for tests. The Configuration logging action accepts `LogReader`,
and its callers use the factory without naming the concrete filesystem adapter.
Null or blank destinations select PHP’s active default inside the PHP reader
adapter; the flow and WordPress adapters do not select an implementation or
resolve default filenames.
