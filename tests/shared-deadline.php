<?php
/**
 * Joup Queue
 *
 * Shared Manager deadlines include startup and survive native Runner launch.
 *
 * File: shared-deadline.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\{JobQueueFactory, JobQueue};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\{JobQueueManager, JobQueueRunner, JobWorkerCatalog, RunnerResult};
use JOUP\Queue\Server\Application\Settings\{JobQueueServerSettings, JobQueueRunnerSettings};
use JOUP\Queue\Server\Application\Process\{ProcessLauncher, ProcessControl};
use JOUP\Queue\Shared\{Job, JobPayload, JobResult};

/**
 * Assert behavior across actual Manager/Runner orchestration with controlled launch latency.
 */
function checkSharedDeadline(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$jobs = new ClientTestJobRepository();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
$worker = new class implements JobWorker {
    public int $calls = 0;
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult { $this->calls++; return JobResult::completed(); }
};
foreach (['deadline_a', 'deadline_b'] as $name) {
    $queue = (new JobQueueFactory())->createQueue($name);
    $queue->registerJobWorker($worker);
    $queue->createJob(1, 'fixture@example.test');
}
$records = new ClientTestProcessRegistrations();
$launcher = new class($records) implements ProcessLauncher {
    public array $ids = [];
    public function __construct(private ClientTestProcessRegistrations $records) {}
    public function launch(string $runnerId): int {
        $this->ids[] = $runnerId;
        usleep(1100000);
        $this->records->reportRunnerResult($runnerId, RunnerResult::completed());
        return 100 + count($this->ids);
    }
    public function isRunning(int $pid): bool { return false; }
    public function close(int $pid): ?int { return 0; }
    public function terminate(int $pid, bool $force = false): bool { throw new LogicException('No termination expected'); }
};
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'fixture']; }
    public function terminate(array $identity): bool { throw new LogicException('No termination expected'); }
};
$settings = JobQueueServerSettings::fromArray(['system_cron_multi_process' => true,
    'system_cron_multi_process_runtime_seconds' => 2, 'runtime_buffer_seconds' => 1]);
$before = microtime(true);
JobQueueManager::create('system_cron', $records, $jobs, JobWorkerCatalog::instance(), $launcher, $processes, $settings)->run($settings);
checkSharedDeadline(count($launcher->ids) === 1, 'Slow initial launch consumes the shared window; later Queues cannot start fresh Runners');
$assigned = $records->history[$launcher->ids[0]]['settings'];
checkSharedDeadline($assigned->claimDeadline >= $before + 1 && $assigned->claimDeadline < $before + 1.1,
    'Manager assigns its original cutoff before any launch');
// Use a fresh active fixture registration with the same elapsed Manager cutoff.
$id = testRunner($records, 'deadline_a');
$late = new JobQueueRunnerSettings($id, 'deadline_a', $assigned->claimDeadline, 10, 1, 900);
checkSharedDeadline((new JobQueueRunner($late, $jobs, $worker, $records))->run() === 0 && $worker->calls === 0,
    'A late-starting native Runner honors the saved cutoff instead of taking a fresh Runtime');
