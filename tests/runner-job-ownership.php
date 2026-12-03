<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: runner-job-ownership.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// php tests/runner-job-ownership.php
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\JobQueueProcessSupervisor;
use JOUP\Queue\Server\Application\JobQueueRunner;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;

function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL; }
$jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
$queue = (new JobQueueFactory())->createQueue('shared');
$oldId = testRunner($records, 'shared', 900);
$newId = testRunner($records, 'shared', 10);
$old = $queue->createJob(7, 'fixture@example.invalid'); $old = $jobs->pullJob('shared', $oldId, 900);
$fresh = $queue->createJob(7, 'fixture@example.invalid');
$worker = new class implements JobWorker {
    public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
};
$count = (new JobQueueRunner($records->getRunnerSettings($newId), $jobs, $worker, $records))->run();
check($count === 1 && $queue->peekJob($fresh->token())->status() === JobStatus::COMPLETED
        && $queue->peekJob($old->token())->status() === JobStatus::IN_PROGRESS,
        "New short-timeout runner does not recover another runner's work");
check($jobs->jobTimeouts[$old->id()] === 900 && $jobs->jobTimeouts[$fresh->id()] === 10,
        'Each runner stores its own timeout on the claimed job');
$records->removeRunner($oldId);
check($jobs->peekJob($old->token())->status() === JobStatus::IN_PROGRESS, 'Deleting a completed runner registration does not recover its job early');
$unfinished = $queue->createJob(7, 'fixture@example.invalid', [], 2);
$snapshot = $jobs->pullJob('shared', $newId, 10);
$queue->updateJobProgress($snapshot, new \JOUP\Queue\Shared\JobProgress(2, 1, 0));
$jobs->now = $jobs->peekJob($unfinished->token())->heartbeatAt()->modify('+20 seconds');
check($jobs->recoverStaleJobs() === 1 && $jobs->peekJob($unfinished->token())->status() === JobStatus::PENDING,
        'Only the timed-out execution returns to the queue');
check($jobs->peekJob($unfinished->token())->progress()->successfulItems() === 0 && $jobs->jobTimeouts[$unfinished->id()] === 10,
        'Requeue resets attempt progress without replacing its stored timeout');
$replacementId = str_repeat('f', 32);
$current = $jobs->pullJob('shared', $replacementId, 30);
foreach ([
    'heartbeat' => static fn() => $queue->heartbeatJob($snapshot),
    'progress' => static fn() => $queue->updateJobProgress($snapshot, new \JOUP\Queue\Shared\JobProgress(2, 2, 0)),
    'completion' => static fn() => $jobs->finishJob($snapshot->withResult(JobResult::completed())),
    'failure' => static fn() => $jobs->finishJob($snapshot->withResult(JobResult::failed('Late failure'))),
] as $operation => $attempt) {
    try { $attempt(); throw new LogicException('Old runner mutated new attempt'); }
    catch (RuntimeException $error) { check($jobs->peekJob($current->token())->status() === JobStatus::IN_PROGRESS,
            'Old runner cannot overwrite replacement execution through ' . $operation); }
}
$jobs->finishJob($current->withResult(JobResult::completed()));
$jobs->finishJob($old->withResult(JobResult::completed()));
check($queue->peekJob($old->token())->status() === JobStatus::COMPLETED
        && $queue->peekJob($unfinished->token())->status() === JobStatus::COMPLETED,
        'The healthy original execution and replacement execution can finish under their own identities');
