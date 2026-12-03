<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: job-completion.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// php tests/job-completion.php
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\JobQueueRunner;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;

function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL; }
$jobs = new ClientTestJobRepository();
$records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
$queue = (new JobQueueFactory())->createQueue('completion_regression');
$cases = [
    'omitted_single' => [1, JobStatus::COMPLETED, 1, 0, null],
    'omitted_multi' => [3, JobStatus::COMPLETED, 3, 0, null],
    'named_result' => [3, JobStatus::COMPLETED, 3, 0, ['output' => 'done']],
    'empty_exception' => [1, JobStatus::FAILED, 0, 0, null],
    'failed_default' => [3, JobStatus::FAILED, 0, 0, null],
    'failed_partial' => [3, JobStatus::FAILED, 1, 1, ['details' => true]],
    'exception_after_progress' => [3, JobStatus::FAILED, 1, 1, null],
];
$created = [];
foreach ($cases as $name => [$total]) {
    $created[$name] = $queue->createJob(7, 'fixture@example.invalid', ['case' => $name], $total);
}
$worker = new class implements JobWorker {
    public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult {
        if ($payload->data()['case'] === 'exception_after_progress') {
            $queue->updateJobProgress($job, new \JOUP\Queue\Shared\JobProgress(3, 1, 1));
            throw new RuntimeException('Expected exception after progress');
        }
        return match ($payload->data()['case']) {
            'omitted_single', 'omitted_multi' => JobResult::completed(),
            'named_result' => JobResult::completed(returnData: ['output' => 'done']),
            'empty_exception' => throw new RuntimeException(),
            'failed_default' => JobResult::failed('Expected failure'),
            'failed_partial' => (function () use ($queue, $job) { $queue->updateJobProgress($job, new \JOUP\Queue\Shared\JobProgress(3, 1, 1)); return JobResult::failed('Expected partial failure', ['details' => true]); })(),
        };
    }
};
$id = testRunner($records, $queue->name());
$processed = (new JobQueueRunner($records->getRunnerSettings($id), $jobs, $worker, $records))->run();
check($processed === count($cases), 'Every completed or failed result is persisted and counted');
foreach ($cases as $name => [$total, $status, $successes, $failures, $result]) {
    $job = $queue->getJob($created[$name]->token())['job'];
    check($job->status() === $status && $job->progress()->successfulItems() === $successes && $job->progress()->failedItems() === $failures && $job->result()->returnData() === $result, $name . ': expected terminal status, counts and result');
}
check(JobResult::completed()->isSuccessful() && JobResult::completed()->returnData() === null && !JobResult::failed('Reason')->isSuccessful(), 'Completion succeeds with no counts or return data');
foreach ([[0], [1, -1], [1, 2], [2, 1, 2]] as $counts) {
    try { new \JOUP\Queue\Shared\JobProgress(...$counts); throw new LogicException('Invalid progress accepted'); }
    catch (InvalidArgumentException $e) { check(true, 'Invalid progress counts are rejected'); }
}

check($queue->getJob($created['empty_exception']->token())['job']->result()->errorMessage() === RuntimeException::class, 'Empty exception messages fall back to the exception class');
