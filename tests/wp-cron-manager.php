<?php
/**
 * Joup Queue
 *
 * Inline manager checks.
 *
 * File: wp-cron-manager.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\{JobQueue, JobQueueFactory};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\{JobQueueManager, JobWorkerCatalog};
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Application\Service\RunnerActivity;
use JOUP\Queue\Shared\{Job, JobPayload, JobResult, JobStatus};

/**
 * Assert a single-process queue outcome.
 */
function checkInline(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
$catalog = JobWorkerCatalog::instance();
$worker = new class($records) implements JobWorker {
    public array $order = []; public bool $slow = false;
    public function __construct(private ClientTestProcessRegistrations $records) {}
    /**
     * Record whole-job execution, including a controlled application failure.
     */
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
        checkInline(count(array_filter($this->records->rows, static fn(array $row): bool => $row['manager_id'] !== null)) === 2,
            'All queue runners are registered before a Job executes');
        $this->order[] = $queue->name();
        if ($this->slow) { usleep(1100000); }
        if ($payload->data()['fail'] ?? false) { throw new RuntimeException('Expected worker failure'); }
        return JobResult::completed();
    }
};
$catalog->register('one', $worker); $catalog->register('two', $worker);
$one = (new JobQueueFactory())->createQueue('one'); $two = (new JobQueueFactory())->createQueue('two');
$manager = JobQueueManager::create(JobQueueManager::WP_CRON, $records, $jobs, $catalog);
$settings = Settings::fromArray(['wp_cron_enabled' => true, 'wp_cron_runtime_seconds' => 1, 'wp_cron_runtime_buffer_seconds' => 0]);
$start = microtime(true); $empty = $manager->run($settings);
checkInline($empty['admitted'] && $empty['started'] === 0 && count($records->history) === 3
    && $records->rows === [] && microtime(true) - $start < 0.5,
    'Empty WP-Cron registers all runners, checks each queue once and exits without sleeping');
$records->history = $records->removed = $records->beats = [];
$one->createJob(1, 'test@example.invalid'); $one->createJob(1, 'test@example.invalid', ['fail' => true]);
$two->createJob(1, 'test@example.invalid'); $two->createJob(1, 'test@example.invalid');
$scheduled = $one->createJob(1, 'test@example.invalid', scheduledAt: new DateTimeImmutable('+1 day'));
$disabled = $manager->run(Settings::fromArray([]));
checkInline(!$disabled['admitted'] && $worker->order === [], 'Disabled WP-Cron never starts work');
$records->admit = false; $manager->run($settings);
checkInline($worker->order === [], 'Admission prevents overlapping inline managers');
$records->admit = true; $result = $manager->run($settings);
checkInline($worker->order === ['one', 'two', 'one', 'two'] && $result['started'] === 4,
    'One inline manager alternates queues and finishes complete jobs without a process launcher');
checkInline($jobs->peekJob($scheduled->token())->status() === JobStatus::PENDING,
    'Scheduled jobs are never executed before their due time');
checkInline(count(array_filter($jobs->jobs, static fn(Job $job): bool => $job->status() === JobStatus::FAILED)) === 1,
    'Application failure is saved through the shared runner completion path');
checkInline(count($records->beats) === 2, 'Runners report their own activity without heartbeating the Manager');
checkInline($records->rows === [] && RunnerActivity::current() === null
    && count(array_filter($records->history, static fn(array $row): bool => !isset($row['manager_id']))) === 1,
    'One manager owns all queue runners and every registration is removed on exit');
checkInline(count(array_filter($jobs->jobTimeouts, static fn(int $timeout): bool => $timeout === 120)) === 4,
    'WP-Cron claims retain their own configured job timeout');
$worker->order = []; $worker->slow = true;
$one->createJob(1, 'test@example.invalid'); $two->createJob(1, 'test@example.invalid');
$result = $manager->run($settings);
checkInline($result['started'] === 1 && $worker->order === ['one'],
    'A whole job may finish after the budget, but no subsequent job is claimed');
$worker->slow = false; $records->failHeartbeat = true;
$result = $manager->run($settings);
checkInline($result['started'] > 0 && $records->rows === [] && RunnerActivity::current() === null,
    'Activity reporting failures do not stop inline Jobs and registrations still finish');

$previousLimit = ini_get('max_execution_time');
$previousStart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
$records->failHeartbeat = false;
try {
    ini_set('max_execution_time', '30');
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 26;
    $buffered = Settings::fromArray(['wp_cron_enabled' => true, 'wp_cron_runtime_seconds' => 25,
        'wp_cron_runtime_buffer_seconds' => 5]);
    $one->createJob(1, 'test@example.invalid');
    $result = $manager->run($buffered);
    checkInline($result['started'] > 0,
        'Runtime minus buffer remains independent of PHP limit and consumed request time');
} finally {
    ini_set('max_execution_time', $previousLimit);
    if ($previousStart === null) { unset($_SERVER['REQUEST_TIME_FLOAT']); }
    else { $_SERVER['REQUEST_TIME_FLOAT'] = $previousStart; }
}

$previousLimit = ini_get('max_execution_time');
try {
    ini_set('max_execution_time', '0');
    $worker->slow = true; $worker->order = [];
    $one->createJob(1, 'test@example.invalid'); $two->createJob(1, 'test@example.invalid');
    $result = $manager->run(Settings::fromArray(['wp_cron_enabled' => true,
        'wp_cron_runtime_seconds' => 2, 'wp_cron_runtime_buffer_seconds' => 1]));
    checkInline($result['started'] === 1 && count($worker->order) === 1,
        'Runtime minus buffer controls new claims even when PHP has no execution limit');
} finally {
    $worker->slow = false;
    ini_set('max_execution_time', $previousLimit);
}

$partialRecords = new class extends ClientTestProcessRegistrations {
    private int $created = 0;
    public function createRunner(string $managerId, \JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings $assignment): string {
        if (++$this->created === 2) { throw new RuntimeException('Second registration failed'); }
        return parent::createRunner($managerId, $assignment);
    }
};
$partialManager = JobQueueManager::create(JobQueueManager::WP_CRON, $partialRecords, $jobs, $catalog);
try {
    $partialManager->run($settings);
    throw new LogicException('Partial registration failure was swallowed');
} catch (RuntimeException $error) {
    checkInline($error->getMessage() === 'Second registration failed' && $partialRecords->rows === [],
        'Partial startup finishes the Manager and every Runner already registered');
}
