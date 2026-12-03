<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: runner-reporting.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

$loader = require dirname(__DIR__) . '/plugin/vendor/autoload.php';
$loader->setClassMapAuthoritative(true);
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\{JobQueue, JobQueueFactory};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Shared\{Job, JobPayload, JobResult};
use JOUP\Queue\Server\Application\{JobQueueProcessSupervisor, JobQueueRunner, RunnerStatus};
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Infrastructure\Process\Wp\WpCliProcessLauncher;

function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
class ReportingRecords extends ClientTestProcessRegistrations {
    public array $states = [];
    public bool $failReportRead = false;
    public function reportRunnerStatus(string $id, RunnerStatus $status): void {
        parent::reportRunnerStatus($id, $status); $this->states[] = $status->state();
    }
    public function getRunnerStatus(string $id): ?RunnerStatus {
        if ($this->failReportRead) { $this->failReportRead = false; throw new RuntimeException('Transient report read failure'); }
        return parent::getRunnerStatus($id);
    }
}
$jobs = new ClientTestJobRepository(); $records = new ReportingRecords();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
$queue = (new JobQueueFactory())->createQueue('runner_reports');
$job = $queue->createJob(7, 'fixture@example.invalid');
$id = testRunner($records, $queue->name(), heartbeat: 60);
$worker = new class($records, $id) implements JobWorker {
    public function __construct(private ReportingRecords $records, private string $id) {}
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
        check($this->records->getRunnerStatus($this->id)->state() === RunnerStatus::WAITING_FOR_JOB,
                'A short job does not force an extra runner heartbeat');
        throw new RuntimeException('Handled worker exception');
    }
};
check((new JobQueueRunner($records->getRunnerSettings($id), $jobs, $worker, $records))->run() === 1,
        'Handled worker exception is persisted as a job failure');
check($records->states === [RunnerStatus::WAITING_FOR_JOB, RunnerStatus::SHUTTING_DOWN]
        && $records->getRunnerResult($id)->isSuccessful(),
        'Startup and shutdown are recorded without extra writes around a short job');
check($queue->getJob($job->token())['job']->result()->errorMessage() === 'Handled worker exception',
        'Job failure stays separate from the runner outcome');
$bad = testRunner($records, $queue->name()); $records->failHeartbeat = true;
try {
    $count = (new JobQueueRunner($records->getRunnerSettings($bad), $jobs, $worker, $records))->run();
    check($count === 0 && $records->getRunnerResult($bad)->isSuccessful(),
        'Runner activity reporting failures do not stop execution or turn completion into a failure');
} finally { $records->failHeartbeat = false; }

// Exercise the real launcher: a delayed failure happens before any provider code can report status.
$folder = sys_get_temp_dir() . '/runner-report-' . bin2hex(random_bytes(5)); mkdir($folder);
define('ABSPATH', $folder . '/'); define('WP_CONTENT_DIR', $folder);
file_put_contents($folder . '/broken-cli.php', '<?php usleep(200000); fwrite(STDERR,"Cannot load WordPress.\\n"); exit(7);');
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'test']; }
    public function terminate(array $identity): bool { throw new LogicException('This test must never send a process signal'); }
};
try {
    \JOUP\Queue\Shared\Debug::setLogFile($folder . '/debug.log');
    $assignment = testQueueSetup($records, 'startup_failure');
    $launcher = new WpCliProcessLauncher(PHP_BINARY, $folder . '/broken-cli.php', []);
    $manager = new JobQueueProcessSupervisor($assignment->managerId, $assignment->queueName, $assignment->claimDeadline, $assignment->settings, $records, $launcher, $processes); $manager->start();
    $records->failReportRead = true;
    $done = false; $deadline = microtime(true) + 5;
    while (!$done && microtime(true) < $deadline) { $done = $manager->poll(); if (!$done) { usleep(10000); } }
    check($done && count($manager->getErrors()) === 1
            && str_contains($manager->getErrors()[0], 'startup failed')
            && str_contains($manager->getErrors()[0], 'exit code 7'),
            'Delayed WP-CLI failure reaches the manager with its exit code, even after a report-read retry');
    check(str_contains(file_get_contents($folder . '/debug.log'), 'Cannot load WordPress.'),
            'Early startup diagnostic remains in the child log');
} finally {
    \JOUP\Queue\Shared\Debug::setLogFile(null);
    foreach (glob($folder . '/*') as $file) { unlink($file); } rmdir($folder);
}

// Force reporting deadlines without sleeps to distinguish activity from state persistence.
$activityId = testRunner($records, 'activity_only');
$activity = \JOUP\Queue\Server\Application\Service\RunnerActivity::start($records, $activityId, 60);
try {
    $initialStates = count($records->states);
    $activity->heartbeat(RunnerStatus::WAITING_FOR_JOB);
    (new ReflectionProperty($activity, 'nextHeartbeatAt'))->setValue($activity, 0);
    $initialBeats = count($records->beats);
    $activity->heartbeat(RunnerStatus::WAITING_FOR_JOB);
    check(count($records->states) === $initialStates + 1 && count($records->beats) === $initialBeats + 1,
        'Repeated state reports persist only a heartbeat');
    (new ReflectionProperty($activity, 'nextHeartbeatAt'))->setValue($activity, 0);
    $activity->heartbeat(RunnerStatus::PROCESSING_JOB);
    check(count($records->states) === $initialStates + 2,
        'A changed state is persisted at the next report');
    $records->failHeartbeat = true;
    (new ReflectionProperty($activity, 'nextHeartbeatAt'))->setValue($activity, 0);
    $activity->heartbeat();
    check((new ReflectionProperty($activity, 'nextHeartbeatAt'))->getValue($activity) > time(),
        'Failed routine heartbeat is best-effort and does not trigger immediate retries');
} finally {
    $records->failHeartbeat = false;
    \JOUP\Queue\Server\Application\Service\RunnerActivity::stop();
}

$resultRecords = new class extends ClientTestProcessRegistrations {
    public int $resultWrites = 0;
    public function reportRunnerResult(string $id, \JOUP\Queue\Server\Application\RunnerResult $result): void {
        $this->resultWrites++;
        throw new RuntimeException('Completion reporting unavailable');
    }
};
$resultId = testRunner($resultRecords, 'result_reporting');
$resultQueue = (new JobQueueFactory())->createQueue('result_reporting');
$resultJob = $resultQueue->createJob(7, 'fixture@example.invalid');
$resultWorker = new class implements JobWorker {
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
};
check((new JobQueueRunner($resultRecords->getRunnerSettings($resultId), $jobs, $resultWorker, $resultRecords))->run() === 1
    && $resultRecords->resultWrites === 1 && $resultQueue->peekJob($resultJob->token())->status() === \JOUP\Queue\Shared\JobStatus::COMPLETED,
    'Failed Runner completion report neither changes the saved Job outcome nor causes a second failure report');
