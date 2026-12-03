<?php
/**
 * Joup Queue
 *
 * Execution mode checks.
 *
 * File: execution-modes.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/process-registrations.php';
require __DIR__ . '/fixtures/queue-repository.php';
use JOUP\Queue\Client\Api\{JobQueue, JobQueueFactory};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\{JobQueueManager, JobWorkerCatalog, RunnerStatus, RunnerResult};
use JOUP\Queue\Server\Application\Manager\Adapter\SingleProcess\SingleProcessManager;
use JOUP\Queue\Server\Application\Manager\Adapter\MultiProcess\MultiProcessManager;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Application\Process\{ProcessLauncher, ProcessControl};
use JOUP\Queue\Shared\{Job, JobPayload, JobResult};
/**
 * Assert orthogonal trigger/mode selection.
 */
function checkMode(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL;
}
$records = new ClientTestProcessRegistrations(); $jobs = new ClientTestJobRepository();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
$catalog = JobWorkerCatalog::instance();
$queue = (new JobQueueFactory())->createQueue('mode_test');
$queue->registerJobWorker(new class implements JobWorker {
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
});
$default = Settings::fromArray(['runtime_seconds' => 1, 'runtime_buffer_seconds' => 0, 'poll_interval_ms' => 10]);
checkMode(!$default->getBool('system_cron_multi_process'),
    'Both triggers default to single-process mode');
$single = JobQueueManager::create('system_cron', $records, $jobs, $catalog, settings: $default);
checkMode($single instanceof SingleProcessManager, 'Default CLI needs no process launcher or process-control service');
$queue->createJob(1, 'mode@example.invalid');
$result = $single->run($default);
checkMode($result['started'] === 1 && $records->rows === []
    && count(array_filter($records->history, static fn(array $row): bool => $row['execution_context'] === 'system_cron'
        && $row['execution_mode'] === 'single_process' && $row['status'] === 'finished')) === 2,
    'Single-process CLI executes a job and retains finished manager and runner history');
$launcher = new class($records) implements ProcessLauncher {
    public int $starts = 0;
    public function __construct(private ClientTestProcessRegistrations $records) {}
    public function launch(string $runnerId): int {
        $this->records->reportRunnerStatus($runnerId, new RunnerStatus(RunnerStatus::WAITING_FOR_JOB, new DateTimeImmutable()));
        $this->records->reportRunnerResult($runnerId, RunnerResult::completed());
        return 200 + ++$this->starts;
    }
    public function isRunning(int $pid): bool { return false; }
    public function terminate(int $pid, bool $force = false): bool { throw new LogicException('No termination expected'); }
    public function close(int $pid): ?int { return 0; }
};
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('b', 64), 'process_start_id' => 'fixture']; }
    public function terminate(array $identity): bool { throw new LogicException('No orphans'); }
};
foreach (['system_cron'] as $context) {
    $policy = Settings::fromArray(['system_cron_multi_process' => true,
        'wp_cron_enabled' => true, 'runtime_seconds' => 1, 'wp_cron_runtime_seconds' => 6,
        'processes' => 3]);
    $multi = JobQueueManager::create($context, $records, $jobs, $catalog, $launcher, $processes, $policy);
    checkMode($multi instanceof MultiProcessManager, 'Licensed System Cron selects the multi-process implementation: ' . $context);
    $queue->createJob(1, 'mode@example.invalid');
    $before = $launcher->starts;
    $multi->run($policy);
    checkMode($launcher->starts - $before === ($context === 'system_cron' ? 3 : 2),
        'Multi-process execution uses trigger-specific worker counts: ' . $context);
}
// Runtime policy must not couple a CLI child to the invoking web request's budget.
$runtimePolicy = Settings::fromArray(['runtime_seconds' => 610, 'wp_cron_runtime_seconds' => 15,
    'system_cron_multi_process_runtime_seconds' => 720]);
checkMode($runtimePolicy->forContext('wp_cron')->getInt('runtime_seconds') === 15
    && $runtimePolicy->forContext('system_cron')->getInt('runtime_seconds') === 610,
    'Single-process triggers retain their independent invocation runtimes');
$runtimePolicy = Settings::fromArray(array_replace($runtimePolicy->toArray(),
    ['system_cron_multi_process' => true]));
checkMode($runtimePolicy->forContext('wp_cron')->getInt('runtime_seconds') === 15
    && $runtimePolicy->forContext('system_cron')->getInt('runtime_seconds') === 720,
    'System Cron Pro timing remains separate from inline WP-Cron timing');
