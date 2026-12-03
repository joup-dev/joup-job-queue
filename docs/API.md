<!-- Joup JobQueue. Copyright John Upchurch. MIT; retain copyright and license notices. -->

# Joup JobQueue client API and integration guide

Joup JobQueue provides one public PHP API. A consuming WordPress plugin calls the
classes loaded by the active Joup JobQueue plugin directly. It does not need to bundle
Joup JobQueue, copy its client classes, add a Joup JobQueue namespace mapping, or call Queue
operations through WordPress hooks.

| Public type | Role |
|---|---|
| [`Client\Api\JobQueueFactory`](../plugin/src/Client/Api/JobQueueFactory.php) | Concrete factory; create it directly with `new JobQueueFactory()`. |
| [`Client\Api\JobQueue`](../plugin/src/Client/Api/JobQueue.php) | Concrete named Queue; creates and inspects Jobs, registers a worker, and records activity. |
| [`Client\Application\JobWorker`](../plugin/src/Client/Application/JobWorker.php) | Interface your worker implements. |
| [`Shared\Job`](../plugin/src/Shared/Job.php) | Immutable Job metadata and optional final outcome. |
| [`Shared\JobPayload`](../plugin/src/Shared/JobPayload.php) | Separately loaded worker input. |
| [`Shared\JobProgress`](../plugin/src/Shared/JobProgress.php) | Validated total, successful, and failed item counts. |
| [`Shared\JobResult`](../plugin/src/Shared/JobResult.php) | Worker outcome returned to the Runner. |
| [`Shared\JobStatus`](../plugin/src/Shared/JobStatus.php) | Status enum used for inspection and filtering. |

All types above are under `JOUP\Queue`. `JobQueue` and `JobQueueFactory` each have
one concrete definition; there is no registry, runtime backend selection, or
separate native/WordPress client API. `JobWorker` is an interface because each
consumer provides its own application work.

## Integrate with the installed Joup JobQueue plugin

### 1. Install the provider and declare the dependency

Install and activate **Joup JobQueue** using its `jobqueue` plugin directory.
Include this header in your plugin's main PHP file:

```php
/**
 * Plugin Name: Acme Example Jobs
 * Requires PHP: 8.1
 * Requires Plugins: joup-job-queue
 */
```

`Requires Plugins` declares the WordPress plugin dependency. It does not guarantee
plugin file load order. Joup JobQueue loads its autoloader from its own main file and
initializes its schema and adapters from that main file for every process.
Schema changes use the global `JOUP_QUEUE_INSTALL` MySQL advisory lock.
Initialize your integration on `plugins_loaded` at priority 10 or later, after
all plugin files have loaded and after checking that the API is available.

Keep the `JOUP\Queue` imports as written; those classes belong to the provider.
Use your own namespace for your plugin and its worker. Do not import anything
from `Server` for ordinary integration, and do not load Joup JobQueue's autoloader
through a guessed `wp-content/plugins` path.

### 2. Register your worker on every WordPress startup

This complete example uses two files:

```text
acme-example-jobs/
  acme-example-jobs.php
  src/ExampleJobWorker.php
```

In `acme-example-jobs.php`:

```php
<?php
/**
 * Plugin Name: Acme Example Jobs
 * Requires PHP: 8.1
 * Requires Plugins: joup-job-queue
 */
declare(strict_types=1);

namespace Acme\ExampleJobs;

use JOUP\Queue\Client\Api\JobQueueFactory;

if (!defined('ABSPATH')) {
    exit;
}

add_action('plugins_loaded', static function (): void {
    if (!class_exists(JobQueueFactory::class)) {
        $message = 'Acme Example Jobs requires the active Joup JobQueue plugin.';
        error_log($message);
        add_action('admin_notices', static function () use ($message): void {
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        });
        return;
    }

    // Load the worker only after its JobQueue interface is available.
    require_once __DIR__ . '/src/ExampleJobWorker.php';
    $queue = (new JobQueueFactory())->createQueue('acme_example');
    $queue->registerJobWorker(new ExampleJobWorker());
}, 10);
```

Your own Composer autoloader can replace the explicit worker `require_once`, but
still defer loading/instantiating a class implementing `JobWorker` until the
provider's interface is available.

Registration is in memory for the current PHP process. It must run on ordinary
web requests, WP-Cron startup, and every WP-CLI child startup. Do not register only
on activation, behind `is_admin()`, or inside the request that submits a Job.
JobQueueManager discovers Queues through their registered workers; creating a Job
alone does not make its Queue discoverable for processing. Avoid WP-CLI
`--skip-plugins` settings that omit either provider or worker plugin.

Use a Queue name specific to your plugin. Re-registering the identical worker
object is harmless, but registering a different object for the same canonical
Queue name throws `LogicException`, even if it has the same class.

### 3. Implement the application work

In `src/ExampleJobWorker.php`:

```php
<?php
declare(strict_types=1);

namespace Acme\ExampleJobs;

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobPayload;
use JOUP\Queue\Shared\JobProgress;
use JOUP\Queue\Shared\JobResult;

final class ExampleJobWorker implements JobWorker {
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
        $messages = $payload->data()['messages'] ?? null;
        if (!is_array($messages) || count($messages) !== $job->progress()->totalItems()) {
            return JobResult::failed('The message payload does not match the job item count.');
        }
        foreach ($messages as $message) {
            if (!is_string($message)) {
                return JobResult::failed('Each message must be a string.');
            }
        }

        $successfulItems = 0;
        foreach ($messages as $message) {
            $queue->heartbeatJob($job);

            // Replace this diagnostic operation with your application work.
            error_log('[Acme Example Jobs] ' . $message);

            ++$successfulItems;
            $queue->updateJobProgress($job, new JobProgress($job->progress()->totalItems(), $successfulItems, 0));
        }
        return JobResult::completed(['processed' => $successfulItems]);
    }
}
```

The worker receives its owning Queue from the Runner. It needs no type constructor
argument and does not pull, complete, or fail Queue records itself. It may use the
supplied Queue to report activity or create follow-up Jobs. Inject application
services into your worker's constructor when needed.

### 4. Submit work from an authorized application operation

After WordPress and the integration have initialized, your existing request handler
or application service can submit work:

```php
use JOUP\Queue\Client\Api\JobQueueFactory;

// In your existing admin request handler:
if (!current_user_can('manage_options')) {
    wp_die('You cannot submit this job.');
}
check_admin_referer('acme_example_enqueue');

$owner = wp_get_current_user();
$messages = ['First item', 'Second item']; // Validate actual request data here.
$queue = (new JobQueueFactory())->createQueue('acme_example');
$job = $queue->createJob(
    ownerUserId: (int) $owner->ID,
    ownerEmail: (string) $owner->user_email,
    data: ['messages' => $messages],
    totalItems: count($messages)
);
$jobToken = $job->token();
```

The corresponding form must include `wp_nonce_field('acme_example_enqueue')`.
Choose the capability and ownership rules appropriate to your plugin. Joup JobQueue
validates a positive owner ID, valid owner email, positive total, and JSON-encodable
array input; it does not authorize the caller or impersonate the stored owner when
running a worker. The worker runs under the scheduler's WordPress/OS context.

Do not enqueue a fresh Job unconditionally on every startup. Submit from a user
operation, an intentional application event, or a controlled scheduling decision.
Separate `peekQueue()` and `createJob()` calls are not an atomic uniqueness check.

### 5. Process and inspect the Job

Enable WP-Cron in **Settings > Joup JobQueue** for sequential in-request processing,
or enable System Cron and arrange a system-cron invocation for CLI Runners. After submitting the sample Job through your
application operation, process its Queue manually with:

```bash
wp joup queue run --queue=acme_example --runtime=60
```

This command uses the saved System Cron execution mode. Single-Process reuses
Runners inside WP-CLI; Multi-Process launches separate WP-CLI Runners, each of
which loads WordPress and registers your worker again. Runners stop claiming at
Runtime minus Runtime Buffer and finish an active Job. With the default five-second
buffer, use `--runtime=60` to leave time to claim work. See [deployment](Deployment.md) for
scheduler setup, concurrency, process recovery, and logging.

Read a fresh snapshot using the token returned when you submitted the Job:

```php
use JOUP\Queue\Client\Api\JobQueueFactory;

$queue = (new JobQueueFactory())->createQueue('acme_example');
$loaded = $queue->getJob($jobToken);
$job = $loaded['job'] ?? null;
if ($job !== null) {
    $status = $job->status()->label();
    $result = $job->result()?->returnData();
    $error = $job->result()?->errorMessage();
}
```

Each snapshot is immutable. A previously returned `Job` does not change when the
worker updates storage; call `peekJob()` again for current progress. Your UI or
endpoint must authorize access before showing Job details. A token and stored
owner fields do not provide access control by themselves.

## Factory and Queue method reference

```php
// JOUP\Queue\Client\Api\JobQueueFactory
createQueue(string $name): JobQueue;

// JOUP\Queue\Client\Api\JobQueue
name(): string;
registerJobWorker(JobWorker $jobWorker): void;
createJob(
    int $ownerUserId,
    string $ownerEmail,
    array $data = [],
    int $totalItems = 1,
    ?\DateTimeImmutable $expiresAt = null,
    ?\DateTimeImmutable $scheduledAt = null
): Job;
peekJob(string $jobToken): ?Job;
peekQueue(array $statuses = []): array; // JobStatus[] in; lightweight Job[] out.
getJob(string $jobToken): ?array; // array{job:Job,payload:JobPayload}
getJobPayload(string $jobToken): ?JobPayload;
getJobResult(string $jobToken): ?JobResult;
heartbeatJob(Job $job): void;
updateJobProgress(Job $job, JobProgress $progress): void;
```

### Joup JobQueue identity and creation

`createQueue()` trims surrounding whitespace and lowercases ASCII letters. Names
must contain 1–100 ASCII letters, digits, underscores, or hyphens. Internal spaces,
other punctuation, and non-ASCII characters are rejected. `EMAIL`, `email`, and
` email ` identify the same Queue. `name()` returns its canonical lowercase name.
Factory instances share the same named Queue cache and storage within one process.
Creating a Queue does not insert a database record; creating a Job does.

`createJob()` persists input and returns initial `Job` metadata, including its
generated ID/token, owner, status, progress, and timestamps,
without another database lookup. Supply the payload through `data`; there is no
payload setter. Arrays must be JSON encodable, and JSON round-tripping determines
the input/result representation. Pass identifiers and ordinary values rather than
PHP service objects or closures.

Expiry defaults to the configured number of hours (one initially), measured from
the later of creation time and a future scheduled start.
An explicit future `DateTimeImmutable` overrides it and is normalized to UTC:

```php
$job = $queue->createJob(
    ownerUserId: $ownerUserId,
    ownerEmail: $ownerEmail,
    data: ['messages' => ['One item']],
    totalItems: 1,
    expiresAt: new DateTimeImmutable('+14 days', new DateTimeZone('UTC'))
);
```

### Inspection

`peekJob($jobToken)` returns Job metadata belonging to this Queue, or `null` for an
unknown/other-Queue token. A blank token throws. `peekQueue()` returns all matching
summaries ordered by creation time and ID; it currently has no pagination or limit
argument. It excludes input JSON, result JSON, and error text from its SQL query.
Use its token with `getJob()` for the Job, final outcome, and separate payload.
`getJobPayload()` loads input alone. `getJobResult()` loads the finished outcome without input data; it returns null for missing or unfinished Jobs. All lookups are scoped to this Queue.

```php
use JOUP\Queue\Shared\JobStatus;

$active = $queue->peekQueue([JobStatus::PENDING, JobStatus::IN_PROGRESS]);
$all = $queue->peekQueue(); // Empty status list means all states.
```

Inspection can expire overdue pending work; these methods are not guaranteed to
perform reads only. Database failures throw rather than returning an empty result.

Timed-out executions may be retried in full while their stored retry budget
remains. The default permits three retries after the initial attempt; zero
disables retry. The Job token stays the same; retry attempt progress/results reset. Workers should make externally visible operations
idempotent. Use the Job snapshot provided for that execution when reporting
activity; an earlier execution's snapshot cannot change a replacement execution.

### Progress and heartbeat

`heartbeatJob($job)` refreshes activity without changing counts.
`updateJobProgress($job, new JobProgress($totalItems, $successfulItems, $failedItems))` saves absolute cumulative
counts and also refreshes activity. Counts are totals, not increments. They must
be nonnegative and sum to at most `totalItems`.

Both methods require a Job belonging to the Queue and a current stored status of
`IN_PROGRESS`. A stale snapshot cannot update a terminal Job. Call them periodically
inside long operations, before the configured inactivity timeout (900 seconds
initially). The claiming Runner stores that timeout with the Job's in-progress
status. Heartbeat/progress writes refresh the activity timestamp without changing
the stored timeout. JobQueueManager returns overdue work to pending across hosts using that
value; a later settings change does not change an existing Job's timeout. A long
blocking operation also needs an appropriate timeout or a way to report activity;
the Runner cannot heartbeat on its behalf while it is blocked.
Timed-out Jobs are retried up to their stored retry limit, then failed.

## Worker interface and results

```php
// JOUP\Queue\Client\Application\JobWorker
executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult;

// JOUP\Queue\Shared\JobResult
static completed(?array $returnData = null): self;
static failed(string $errorMessage, ?array $returnData = null): self;
isSuccessful(): bool;
errorMessage(): ?string;
returnData(): ?array;
```

`JobResult::completed()` means all Job items succeeded. Optional returned data is
interpreted by your application; the Runner only persists it. A failed result
requires a nonblank error message. Report partial progress separately:

```php
$queue->updateJobProgress($job, new JobProgress($job->progress()->totalItems(), $successfulItems, $failedItems));
return JobResult::failed('Some items could not be processed.', ['failed_item_ids' => $failedItemIds]);
```

The Runner catches worker exceptions and invalid worker results, then records a
failed Job. An empty exception message falls back to the exception class. If the
worker already saved progress, those stored counts are preserved when an exception
is converted to failure. Returning a `JobResult` does not itself save terminal
status; the Runner persists completion/failure afterward. Persistence failures
propagate and stop the Runner without counting the Job as processed.

Input and result arrays must be JSON encodable. Joup JobQueue does not roll back your
application's file changes, external calls, or business records when a Job fails.
Only heartbeat timeouts trigger automatic retries, up to the Job’s stored limit. Worker-reported failures remain terminal.

## Shared Job values

`Job` is immutable metadata, with no input array. It exposes:

| Accessors | Return type |
|---|---|
| `id()` | `int`, internal identity |
| `token()`, `type()`, `ownerEmail()` | `string` |
| `ownerUserId()`, `retryCount()`, `retryLimit()` | `int` |
| `status()` | `JobStatus` |
| `progress()` | `JobProgress` |
| `result()` | `?JobResult`; omitted by peeks, loaded by `getJob()` for completed/failed Jobs |
| `runnerId()` | `?string`, assigned execution owner |
| `createdAt()`, `expiresAt()` | UTC `DateTimeImmutable` |
| `scheduledAt()` | UTC `DateTimeImmutable` or null for immediate eligibility |
| `heartbeatAt()`, `startedAt()`, `completedAt()` | UTC `DateTimeImmutable` or `null` |

`JobProgress` is constructed with `(int $totalItems, int $successfulItems = 0,
int $failedItems = 0)`. Its getters use the same names. Total must be positive;
counts must be nonnegative and their sum must not exceed the total.

`JobPayload` holds the input array, exposed by `data(): array`. `peekJob()` and
`peekQueue()` never load input JSON, returned JSON, or error text. `getJobPayload()`
loads only input. `getJob()` returns `array{job:Job,payload:JobPayload}` from one
full storage read, or null when missing or belonging to another Queue.

| `JobStatus` case | Code | Label | Terminal |
|---|---:|---|---|
| `PENDING` | 0 | Pending | No |
| `IN_PROGRESS` | 10 | In Progress | No |
| `COMPLETED` | 20 | Completed | Yes |
| `FAILED` | 30 | Failed | Yes |
| `EXPIRED` | 40 | Expired | Yes |

The enum provides `code(): int`, `label(): string`, and `isTerminal(): bool`.
An atomic pending-to-in-progress database transition claims a Job. The worker
receives the claimed snapshot and does not manage a separate ownership token.

Pending Jobs expire when their deadline passes. In-progress Jobs use heartbeat
recovery instead of expiry. Terminal Jobs become eligible for deletion at their
original expiration time, rather than a separate retention interval after
completion. Cleanup runs during Queue processing; expired pending Jobs can also
be marked during inspection. Application-owned tables and files need their own
retention/cleanup policy.

## Embedding the complete engine instead

Bundling remains possible using this same API. This is still a WordPress-backed
engine: copying `Client/Api` alone does not provide persistence, installation,
scheduling, or execution.

Package the complete Joup JobQueue engine, including its autoloader, under a private
location in your plugin. Do not declare `Requires Plugins: joup-job-queue` for this mode.
Load the bundled `joup-job-queue.php` before `plugins_loaded` fires; it bootstraps and
initializes the engine immediately. The normal worker integration above still
runs on `plugins_loaded` at priority 10. For example, if you package it at `vendor/up/jobqueue`:

```php
// In the containing plugin's main file, before its plugins_loaded registration:
require_once __DIR__ . '/vendor/up/jobqueue/joup-job-queue.php';

// WordPress activates/deactivates the containing plugin, not the nested main file.
register_activation_hook(__FILE__, static function (): void {
    \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller::install(true);
    \JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter::register();
    \JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter::schedule();
});
register_deactivation_hook(__FILE__, static function (): void {
    \JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter::unschedule();
});
```

Those lifecycle calls are engine bootstrap wiring, not ordinary client operations.
Simply requiring the bundled autoloader is insufficient. Include the full source
and runtime dependencies in your package; adapt the path to your actual packaging.
Choose one engine owner per installation. Do not initialize a bundled copy
alongside the standalone plugin or a second unprefixed bundled copy: they share
PHP class names, constants, Queue tables, and scheduling state. Bundling does not
provide namespace or database isolation.

## Troubleshooting and verification

| Symptom | Check |
|---|---|
| `JobQueueFactory` unavailable | Provider is installed/active, autoloader is packaged, integration runs after plugins load. |
| `JobWorker` interface unavailable | Worker class was loaded before the provider; defer its load/instantiation. |
| Job stays pending or Queue is unknown to CLI | Worker plugin is active and registers on every child startup; check Queue spelling and skipped plugins. |
| Progress update is rejected | Construct `JobProgress` with the original positive total and nonnegative counts whose sum does not exceed it. |
| Job is failed/terminated during long work | Report heartbeats/progress before the inactivity timeout and bound blocking operations. |
| Fresh status is missing or a token returns `null` | Re-read a snapshot, use the owning Queue, and account for expiration/cleanup. |
| Work runs once per request unexpectedly | Move Job creation out of unconditional bootstrap; leave worker registration there. |

From the repository root, the isolated API tests cover both provider/consumer load
orders, missing-provider diagnostics, Queue identity, typed Jobs/results, progress,
failure propagation, and concrete-Queue Runner dispatch:

```bash
php tests/php-api-contract.php consumer-first
php tests/php-api-contract.php provider-first
php tests/php-api-contract.php missing-provider
php tests/job-completion.php
```

For a running example, see [Keepalive](../../jobqueuekeepalive/docs/Integration-Example.md).
For operations, see [deployment](Deployment.md), [settings](Settings.md), and the
[WordPress lifecycle/scheduling hooks](Hook-API.md). Server classes and storage
operations remain internal to the engine.

### Retry inspection

`Job::retryCount()` report timeout retries already
scheduled. `retryLimit()` reports the policy captured when the Job was created.
A later configuration change cannot extend an existing Job's budget. Exhausting
that budget marks the next timed-out execution Failed; its final progress and
error message remain available through `getJob()`. Worker-reported failures are
already terminal and are not automatically retried.

### Storage boundary

Repositories translate application objects to columns and JSON. Worker code uses
`Job`, `JobProgress`, `JobPayload`, and `JobResult` without depending on SQL records.
The Runner applies the worker result to the latest owned Job snapshot, then saves
that terminal snapshot. A stale Runner cannot overwrite a replacement execution.

Scheduled Jobs remain pending until `scheduledAt` (UTC); null means immediately eligible.
Default expiration is relative to the later of now and the schedule. Explicit expiration
must be later than the schedule. Metadata exposes `Job::scheduledAt()`.
