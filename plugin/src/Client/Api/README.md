<!-- Joup JobQueue. Copyright John Upchurch. MIT; retain copyright and license notices. -->

# Joup JobQueue client API

Your plugin uses the PHP classes loaded by the active **Joup JobQueue** plugin.
Install Joup JobQueue once; your plugin does not need its own copy of the engine or API.

The API has three main types:

- `JobQueueFactory` creates or retrieves a named Queue.
- `JobQueue` submits and inspects Jobs and registers a worker.
- `JobWorker` is the interface your application worker implements.

## Register a worker

Add `Requires Plugins: joup-job-queue` to your plugin header. Register your worker on
`plugins_loaded` at priority 10, after all plugin files have loaded. Joup JobQueue
initializes schema and adapters from its own main plugin file in every process.
Schema updates are coordinated by the global `JOUP_QUEUE_INSTALL` MySQL lock.

For example, in your plugin's main file:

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
        error_log('Acme Example Jobs requires Joup JobQueue.');
        return;
    }

    require_once __DIR__ . '/src/ExampleJobWorker.php';

    $queue = (new JobQueueFactory())->createQueue('acme_example');
    $queue->registerJobWorker(new ExampleJobWorker());
}, 10);
```

The dependency header does not guarantee plugin file load order. Loading the worker
inside this callback ensures its Joup JobQueue interface is available. If your plugin
has an autoloader, it can load the worker instead of the explicit `require_once`.

Registration must run on every startup, including spawned WP-CLI processes.
Registering a worker does not execute it or submit a Job. Keep Job submission in
the application operation that requests the work.

## Implement the worker

Create `src/ExampleJobWorker.php` in your plugin:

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
        $message = $payload->data()['message'] ?? null;
        if (!is_string($message)) {
            return JobResult::failed('A message is required.');
        }

        // Replace this example operation with your application work.
        error_log('[Acme Example Jobs] ' . $message);

        return JobResult::completed();
    }
}
```

This example processes one item. `JobResult::completed()` marks the Job
successful and completes its total item count. Return `JobResult::failed('Reason')` for an expected failure;
unexpected exceptions are caught by the Runner and recorded as failures.
The worker receives its owning Queue and does not update terminal status itself.

Keep your own namespace for your worker. The `JOUP\Queue` imports refer to
types supplied by the provider plugin.

## Submit a Job

From an authorized application operation, after WordPress has initialized:

```php
use JOUP\Queue\Client\Api\JobQueueFactory;

$owner = wp_get_current_user();
$queue = (new JobQueueFactory())->createQueue('acme_example');
$job = $queue->createJob(
    ownerUserId: (int) $owner->ID,
    ownerEmail: (string) $owner->user_email,
    data: ['message' => 'Hello from my plugin'],
    totalItems: 1
);
$jobToken = $job->token();
```

Validate permissions and request data in your handler. The owner must have a
positive user ID and valid email; storing an owner does not authorize access or
make the worker run as that user. Payloads must be JSON-encodable arrays.

`createJob()` returns the saved `Job`, including its token. It Queues work for
later execution; it does not call the worker immediately.

## Schedule a future Job

Pass `scheduledAt` to keep a Job pending until that time:

```php
$job = $queue->createJob(
    ownerUserId: (int) $owner->ID,
    ownerEmail: (string) $owner->user_email,
    data: ['path' => $archivePath],
    scheduledAt: $archiveExpiresAt
);
```

Null means immediately eligible. Past times are also immediately eligible. Times
are stored in UTC with second precision. This is the earliest execution time;
the Job runs when a Runner next polls the Queue. A future Job does not block ready
Jobs behind it. `Job::scheduledAt()` exposes the time in metadata reads.

Default expiration is calculated from the later of creation and scheduled time.
An explicit `expiresAt` must be later than both now and `scheduledAt`. Future Jobs
use the normal worker, progress, timeout, and retry behavior.

## Inspect the result

Using the token returned when you submitted the Job:

```php
use JOUP\Queue\Client\Api\JobQueueFactory;

$queue = (new JobQueueFactory())->createQueue('acme_example');
$loaded = $queue->getJob($jobToken);
$job = $loaded['job'] ?? null;

if ($job !== null) {
    $status = $job->status()->label();
    $error = $job->result()?->errorMessage();
    $result = $job->result()?->returnData();
}
```

Snapshots are immutable; call `peekJob()` again for current progress. A missing
Job or token belonging to another Queue returns `null`. Authorize access before
showing Job details to a user.

For lightweight Job listings, use `peekQueue()`. It returns `Job` objects
without loading payloads, results, or error text. `peekJob()` is also metadata-only.
Use `getJobResult($jobToken)` for a finished outcome without its input (null for missing or unfinished Jobs).
Use `getJobPayload($jobToken)` for input alone; `getJob($jobToken)` returns
`array{job:Job,payload:JobPayload}` with the final outcome when available:

```php
use JOUP\Queue\Shared\JobStatus;

$activeJobs = $queue->peekQueue([JobStatus::PENDING, JobStatus::IN_PROGRESS]);
```

## Process queued work

Configure WP-Cron in **Settings > Joup JobQueue**, or invoke processing through WP-CLI:

```bash
wp joup queue run --queue=acme_example --runtime=60
```

The command defaults to Manager mode and the saved System Cron execution mode.
Single-Process registers and reuses Runners inside WP-CLI; Multi-Process launches
separate registered WP-CLI Runners. Runners stop taking new Jobs at Runtime minus
Runtime Buffer and finish any active Job. Your worker plugin must register its
JobWorker in every processing context, including native Runner startup.

## Details to keep in mind

- Use a Queue name specific to your plugin. Names are trimmed, lowercased ASCII
  identifiers of 1–100 letters, digits, underscores, or hyphens. Factory instances
  share the same named Queues within a PHP process.
- The default `totalItems` is one. `JobResult::completed()` marks every item successful.
  Progress counts belong to `JobProgress`, separately from returned data.
- During long work, call `$queue->heartbeatJob($job)` periodically, or report
  absolute cumulative counts with `$queue->updateJobProgress($job, new JobProgress($total, $successful, $failed))`.
  Progress updates also heartbeat. The default inactivity timeout is 15 minutes.
- Jobs expire after the configured interval, initially five days. An explicit
  future `DateTimeImmutable` can be passed through `expiresAt` when creating a Job.
- Database failures throw. Worker-reported failures remain terminal; heartbeat
  timeouts retry up to the Job’s stored limit. Joup JobQueue does not undo your
  application’s file changes or external operations.

See the [full API reference](../../../docs/API.md#factory-and-queue-method-reference)
for signatures, shared values, results, progress, and expiry behavior. See
[deployment](../../../docs/Deployment.md) for scheduling and logging, and
[Keepalive](../../../../jobqueuekeepalive/docs/Integration-Example.md) for a running
integration. [Bundling the complete engine](../../../docs/API.md#embedding-the-complete-engine-instead)
is also possible using the same API, with explicit bootstrap/lifecycle wiring.
