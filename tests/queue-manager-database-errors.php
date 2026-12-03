<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: queue-manager-database-errors.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/process-registrations.php';
require __DIR__ . '/fixtures/queue-repository.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\JobQueueProcessSupervisor;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\JobQueueServer;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobResult;

function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL; }
class FaultyProcessRecords extends ClientTestProcessRegistrations {
    public array $failures = [], $attempts = [];
    private function attempt(string $key): void {
        $n = $this->attempts[$key] = ($this->attempts[$key] ?? 0) + 1;
        if (in_array($n, $this->failures[$key] ?? [], true)) { throw new RuntimeException('Injected database failure: ' . $key); }
    }
    public function createRunner(string $managerId, \JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings $settings): string {
        $this->attempt('register');
        return parent::createRunner($managerId, $settings);
    }
    public function heartbeatManager(string $id): void { $this->attempt('heartbeat'); parent::heartbeatManager($id); }
    public function recordChildProcess(string $id, array $identity): void { $this->attempt('metadata'); parent::recordChildProcess($id, $identity); }
    public function getRunnerHeartbeatAge(string $id): ?int { $this->attempt('age'); return parent::getRunnerHeartbeatAge($id); }
    public function finishRunner(string $id, ?string $error = null): void { $this->attempt('remove'); parent::finishRunner($id, $error); }
    public function finishManager(string $id, ?string $error = null): void { $this->attempt('remove'); parent::finishManager($id, $error); }
}
class SupervisedHandles implements ProcessLauncher {
    public int $polls = 0, $closeCount = 0;
    public bool $stalled = false, $forced = false, $running = true;
    public array $signals = [];
    public function launch(string $id): int { return 12345; }
    public function isRunning(int $pid): bool { ++$this->polls; return $this->running = $this->stalled ? !$this->forced : $this->polls < 3; }
    public function terminate(int $pid, bool $force = false): bool { $this->signals[] = $force; $this->forced = $force; return true; }
    public function close(int $pid): ?int { if ($this->running) { throw new LogicException('Blocking close on a live process'); } ++$this->closeCount; return 0; }
}
$processes = new class implements ProcessControl {
    public int $inspections = 0;
    public function getIdentity(int $pid): array { $this->inspections++; return ['process_pid' => $pid, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'original']; }
    public function terminate(array $identity): bool { throw new LogicException('Native handles own these children'); }
};
function supervise(JobQueueProcessSupervisor $manager): void {
    for ($i = 0; $i < 20; $i++) { if ($manager->poll()) { return; } }
    throw new RuntimeException('Manager failed to complete');
}
foreach (['metadata', 'age', 'remove'] as $operation) {
    $records = new FaultyProcessRecords(); $handles = new SupervisedHandles();
    $settings = testQueueSetup($records, 'database_errors', 1, 10, 1, 1);
    $records->failures[$operation] = [1];
    if ($operation === 'age') { $records->age = 10; $handles->stalled = true; }
    $manager = new JobQueueProcessSupervisor($settings->managerId, $settings->queueName, $settings->claimDeadline, $settings->settings, $records, $handles, $processes);
    $before = $processes->inspections; $manager->start(); supervise($manager);
    check($handles->closeCount === 1 && count($records->removed) === ($operation === 'remove' ? 0 : 1) && isset($records->rows[$settings->managerId]),
            ucfirst($operation) . ' failure does not abandon native handles; final status failures are not retried');
    if ($operation === 'age') { check($handles->signals === [false, true], 'Failed heartbeat read does not terminate; a later confirmed timeout permits escalation'); }
    if ($operation === 'metadata') { check($processes->inspections - $before === 1, 'Metadata retry uses the cached original process identity'); }
}
$records = new FaultyProcessRecords();
$handles = new SupervisedHandles();
$settings = testQueueSetup($records, 'health_cadence', heartbeat: 60);
$manager = new JobQueueProcessSupervisor($settings->managerId, $settings->queueName, $settings->claimDeadline, $settings->settings, $records, $handles, $processes);
$manager->start();
supervise($manager);
check($records->attempts['age'] === 1 && $handles->polls === 3 && $handles->closeCount === 1,
        'The heartbeat interval limits health reads without delaying process exit handling');

$jobs = new ClientTestJobRepository();
(new JobQueueFactory())->createQueue('database_errors')->registerJobWorker(new class implements JobWorker {
    public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
});
$records = new FaultyProcessRecords(); $records->failures['register'] = [2]; $handles = new SupervisedHandles();
try {
    (new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance()))
            ->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'queue_name' => 'database_errors', 'processes' => 2, 'runtime_seconds' => 1, 'system_cron_multi_process_runtime_seconds' => 1]));
    throw new LogicException('Startup failure was swallowed');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'register') && $handles->closeCount === 1 && $records->rows === [],
            'Partial startup failure propagates only after QueueServer supervises children and finishes all registrations');
}
$records = new FaultyProcessRecords(); $records->failures['remove'] = [2]; $handles = new SupervisedHandles();
(new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance()))
        ->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'queue_name' => 'database_errors', 'runtime_seconds' => 1, 'system_cron_multi_process_runtime_seconds' => 1]));
check($handles->closeCount === 1 && count($records->rows) === 1 && $records->attempts['remove'] === 2,
        'Manager exits after one failed final status write, leaving its registration for cleanup');

$records = new FaultyProcessRecords(); $records->failures['heartbeat'] = [1]; $handles = new SupervisedHandles();
(new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance()))
    ->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'queue_name' => 'database_errors',
        'heartbeat_interval_seconds' => 1, 'job_timeout' => 10,
        'system_cron_multi_process_runtime_seconds' => 1, 'runtime_buffer_seconds' => 0]));
check(($records->attempts['heartbeat'] ?? 0) >= 1 && $handles->closeCount === 1 && $records->rows === [],
    'The Manager continues native supervision after its own heartbeat report fails');

$records = new class extends FaultyProcessRecords {
    public int $managerWrites = 0;
    /** Simulate a persistent outage only while writing the Manager's final status. */
    public function finishManager(string $id, ?string $error = null): void {
        $this->managerWrites++;
        throw new RuntimeException('Persistent final Manager status failure');
    }
};
$handles = new SupervisedHandles();
$result = (new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance()))
    ->run(Settings::fromArray(['system_cron_multi_process' => true, 'queue_name' => 'database_errors',
        'system_cron_multi_process_runtime_seconds' => 1, 'runtime_buffer_seconds' => 0]));
check($result['admitted'] && $records->managerWrites === 1 && $handles->closeCount === 1 && count($records->rows) === 1,
    'Persistent final status failure neither retries nor prevents native handle cleanup and Manager exit');

$records = new class extends FaultyProcessRecords {
    public int $runnerWrites = 0;
    /** Simulate a persistent outage during final Runner status reporting. */
    public function finishRunner(string $id, ?string $error = null): void {
        $this->runnerWrites++;
        throw new RuntimeException('Persistent final Runner status failure');
    }
};
$handles = new SupervisedHandles();
$result = (new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance()))
    ->run(Settings::fromArray(['system_cron_multi_process' => true, 'queue_name' => 'database_errors',
        'system_cron_multi_process_runtime_seconds' => 1, 'runtime_buffer_seconds' => 0]));
check($result['admitted'] && $records->runnerWrites === 1 && $handles->closeCount === 1 && count($records->rows) === 1,
    'Persistent final Runner status failure does not prevent Manager exit and leaves cleanup to handle the stale registration');
