<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: php-api-contract.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// php tests/php-api-contract.php consumer-first|provider-first|missing-provider
require __DIR__ . '/fixtures/wordpress.php';

use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Shared\{Job, JobPayload, JobProgress, JobStatus, JobResult};

function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
function rejects(callable $operation, string $message): void {
    try { $operation(); } catch (Throwable $error) { check(true, $message); return; }
    throw new RuntimeException('Expected rejection: ' . $message);
}

$root = dirname(__DIR__, 2) . '/';
$order = $argv[1] ?? 'consumer-first';
if ($order === 'missing-provider') {
    require $root . 'jobqueuekeepalive/jobqueuekeepalive.php';
    check(!class_exists(JobQueueFactory::class, false), 'Consumer does not bundle or eagerly load a provider API');
    $log = tempnam(sys_get_temp_dir(), 'queue-missing-');
    $previousLog = ini_set('error_log', $log);
    try {
        do_action('plugins_loaded');
        check(str_contains(file_get_contents($log), 'public PHP API'), 'Missing provider logs a useful diagnostic');
        ob_start(); do_action('admin_notices'); $notice = ob_get_clean();
        check(str_contains($notice, 'Joup Queue Keepalive could not start'), 'Missing provider displays an administrator notice');
        rejects(fn() => ($GLOBALS['client_activation']['jobqueuekeepalive.php'])(), 'Activation without provider fails explicitly');
    } finally {
        ini_set('error_log', $previousLog);
        unlink($log);
    }
    exit;
}

if ($order === 'consumer-first') {
    require $root . 'jobqueuekeepalive/jobqueuekeepalive.php';
    check(!class_exists(JobQueueFactory::class, false), 'Consumer loads before provider without requiring its classes');
    check(!class_exists(JOUP\QueueKeepalive\Application\Service\KeepaliveJobWorker::class, false), 'Worker loading is deferred until provider initialization');
}
require dirname(__DIR__) . '/plugin/joup-job-queue.php';
if ($order === 'provider-first') { require $root . 'jobqueuekeepalive/jobqueuekeepalive.php'; }
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';
$repository = new ClientTestJobRepository();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $repository);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
do_action('plugins_loaded');

check(!class_exists('JOUP\\Queue\\Client\\Api\\Registry'), 'The API exposes no registry');
check(!interface_exists('JOUP\\Queue\\Client\\Application\\JobQueue') && !interface_exists('JOUP\\Queue\\Client\\Application\\JobQueueFactory'), 'Queue and factory have one concrete definition each');
$queue = (new JobQueueFactory())->createQueue(name: ' jobqueue_keepalive ');
check($queue instanceof JobQueue && $queue->name() === 'jobqueue_keepalive', 'Factory returns the concrete API Queue and normalizes names');
check($queue === (new JobQueueFactory())->createQueue('JOBQUEUE_KEEPALIVE'), 'Canonical aliases share one queue');
check($repository->jobs === [], 'Queue construction and worker registration create no jobs');
check(!is_dir($root . 'jobqueuekeepalive/src/Client') && !is_dir($root . 'jobqueuekeepalive/src/Shared'), 'Keepalive ships no copied API contracts or DTOs');
check(JobWorkerCatalog::instance()->find('jobqueue_keepalive') instanceof JobWorker, 'Dependent worker registers against the provider interface in ' . $order);
check(apply_filters('amsas_jobqueue_api_version', null) === null, 'No separate hook-based queue transport is published');

($GLOBALS['client_activation']['jobqueuekeepalive.php'])();
($GLOBALS['client_activation']['jobqueuekeepalive.php'])();
check(count($repository->jobs) === 1, 'Activation creates or reuses one keepalive job');
$claimed = $repository->pullJob('jobqueue_keepalive', str_repeat('a', 32), 900);
$result = JobWorkerCatalog::instance()->find('jobqueue_keepalive')->executeJob($claimed, $queue->getJobPayload($claimed->token()), $queue);
check($result instanceof JobResult && $result->isSuccessful() && count($repository->jobs) === 2, 'Keepalive uses the direct API and creates exactly one successor');
$job = $queue->peekJob($claimed->token());
check($job instanceof Job && $job->status() === JobStatus::IN_PROGRESS, 'Full lookup returns the provider Shared Job and status enum');
$queue->updateJobProgress(job: $job, progress: new JobProgress(1, 1, 0));
check($repository->peekJob($job->token())->progress()->successfulItems() === 1, 'Named progress arguments reach persistence');
$summaries = $queue->peekQueue([JobStatus::PENDING]);
check(count($summaries) === 1 && $summaries[0] instanceof Job && !method_exists($summaries[0], 'data'), 'Status filtering returns lightweight Shared summaries');
check($queue->peekJob('missing') === null, 'Missing job lookup returns null');

$other = (new JobQueueFactory())->createQueue('other');
$expiry = new DateTimeImmutable('2027-01-02T03:04:05+05:30');
$created = $other->createJob(ownerUserId: 9, ownerEmail: 'other@example.invalid', data: [0 => 'numeric', 'key' => ['nested' => true]], totalItems: 2, expiresAt: $expiry);
check($created instanceof Job && $other->getJobPayload($created->token())->data()[0] === 'numeric' && $created->expiresAt()->format(DATE_ATOM) === $expiry->format(DATE_ATOM), 'Creation preserves named arguments, payloads and expiry');
check($queue->peekJob($created->token()) === null, 'Lookups are scoped to the configured queue');
$worker = new class implements JobWorker {
    public ?JobQueue $seen = null;
    public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult {
        $this->seen = $queue;
        $queue->heartbeatJob($job);
        $queue->updateJobProgress($job, new JobProgress(2, 1, 1));
        return JobResult::failed('Expected failure', ['details' => true]);
    }
};
$other->registerJobWorker(jobWorker: $worker);
$other->registerJobWorker($worker);
$otherJob = $repository->pullJob('other', str_repeat('b', 32), 900);
$failedResult = JobWorkerCatalog::instance()->find('other')->executeJob($otherJob, $other->getJobPayload($otherJob->token()), $other);
check($worker->seen === $other && !$failedResult->isSuccessful() && $failedResult->returnData() === ['details' => true], 'A worker receives its owning concrete queue and returns typed failure data');
$repository->finishJob($other->peekJob($otherJob->token())->withResult($failedResult));
$failed = $other->getJob($otherJob->token())['job'];
check($failed->status() === JobStatus::FAILED && $failed->result()->errorMessage() === 'Expected failure', 'Failure message and result remain available through the API');
rejects(fn() => $queue->heartbeatJob($created), 'Cross-queue heartbeat is rejected');
rejects(fn() => $queue->updateJobProgress($job, new JobProgress(1, -1, 0)), 'Negative progress is rejected');
rejects(fn() => $queue->updateJobProgress($job, new JobProgress(1, 2, 0)), 'Excess progress is rejected');
$repository->finishJob($job->withResult(JobResult::completed(['complete' => true])));
rejects(fn() => $queue->heartbeatJob($job), 'Stale in-progress snapshots cannot mutate completed jobs');
check($queue->getJob($job->token())['job']->result()->returnData() === ['complete' => true], 'Full lookup returns stored result data');
$repository->failCreate = true;
rejects(fn() => $other->createJob(9, 'other@example.invalid'), 'Persistence failures propagate');
$repository->failCreate = false;
rejects(fn() => (new JobQueueFactory())->createQueue(''), 'Invalid queue names are rejected');

// Exercise the runner's concrete JobQueue parameter and the worker callback together.
$runnerQueue = (new JobQueueFactory())->createQueue('runner_contract');
$runnerQueue->registerJobWorker(new class implements JobWorker {
    public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult {
        $queue->updateJobProgress($job, new JobProgress(1, 1, 0));
        return JobResult::completed(['queue' => $queue->name()]);
    }
});
$runnerJob = $runnerQueue->createJob(9, 'runner@example.invalid');
$records = new ClientTestProcessRegistrations();
$runnerId = testRunner($records, 'runner_contract');
$processed = (new JOUP\Queue\Server\Application\JobQueueRunner(
        $records->getRunnerSettings($runnerId), $repository, JobWorkerCatalog::instance()->find('runner_contract'), $records))->run();
check($records->removed === [] && in_array($runnerId, $records->beats, true), 'Runner reports its assigned identity without closing its registration');
$finished = $runnerQueue->getJob($runnerJob->token())['job'];
check($processed === 1 && $finished->status() === JobStatus::COMPLETED && $finished->result()->returnData() === ['queue' => 'runner_contract'], 'Runner executes a worker with the concrete API queue and persists completion');

echo 'PHP API contract passed (' . $order . ').' . PHP_EOL;

check($queue->peekJob($job->token())->result() === null, 'Peeking omits potentially large return data');
check($queue->getJob($created->token()) === null && $queue->getJobPayload($created->token()) === null, 'Full and payload lookups enforce queue scope');
check($queue->getJob('missing') === null && $queue->getJobPayload('missing') === null, 'Missing full and payload lookups return null');
check($other->getJob($created->token())['payload']->data() === [0 => 'numeric', 'key' => ['nested' => true]], 'Full lookup returns the separate payload intact');

check($queue->getJobResult($job->token())?->returnData() === ['complete' => true], 'Result-only API returns completed data');
check($other->getJobResult($otherJob->token())?->errorMessage() === 'Expected failure', 'Result-only API returns failure outcomes');
check($queue->getJobResult($otherJob->token()) === null && $queue->getJobResult('missing') === null,
        'Result-only API enforces queue scope and returns null for missing jobs');
$pendingResult = $queue->createJob(9, 'pending@example.invalid');
check($queue->getJobResult($pendingResult->token()) === null, 'Pending jobs have no result');
