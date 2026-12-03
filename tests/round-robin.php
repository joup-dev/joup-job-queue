<?php
/**
 * Joup Queue
 *
 * * Round-robin claims process whole Jobs and keep idle Runners healthy.
 *
 * File: round-robin.php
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
use JOUP\Queue\Server\Application\{JobQueueManager, JobQueueRunner, JobWorkerCatalog};
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Shared\{Job, JobPayload, JobResult};

/**
 * Assert sequential claims, competing ownership, and idle health.
 */
function checkRoundRobin(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
(new ReflectionProperty(JobWorkerCatalog::class, 'instance'))->setValue(null, null);
$queue = (new JobQueueFactory())->createQueue('round_robin');
$worker = new class implements JobWorker {
    public int $calls = 0;
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult { $this->calls++; return JobResult::completed(); }
};
$queue->createJob(1, 'fixture@example.test');
$id = testRunner($records, 'round_robin');
$runner = new JobQueueRunner($records->getRunnerSettings($id), $jobs, $worker, $records);
checkRoundRobin($jobs->pullAttempts === 0, 'Construction does not inspect or claim Queue contents');
$other = testRunner($records, 'round_robin');
$jobs->pullJob('round_robin', $other, 900);
checkRoundRobin($runner->runOnce() === null && $worker->calls === 0,
    'A Runner cannot execute a Job claimed by a competing Runner');

$jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
(new ReflectionProperty(JobWorkerCatalog::class, 'instance'))->setValue(null, null);
$catalog = JobWorkerCatalog::instance();
$second = (new JobQueueFactory())->createQueue('second');
$first = (new JobQueueFactory())->createQueue('first');
$worker = new class($second) implements JobWorker {
    public array $order = [];
    public function __construct(private JobQueue $second) {}
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
        $this->order[] = $queue->name();
        if ($queue->name() === 'first') { $this->second->createJob(1, 'fixture@example.test'); }
        return JobResult::completed();
    }
};
$second->registerJobWorker($worker); $first->registerJobWorker($worker);
$first->createJob(1, 'fixture@example.test');
$policy = JobQueueServerSettings::fromArray(['wp_cron_enabled' => true, 'wp_cron_runtime_seconds' => 2, 'wp_cron_runtime_buffer_seconds' => 0]);
$result = JobQueueManager::create('wp_cron', $records, $jobs, $catalog)->run($policy);
checkRoundRobin($worker->order === ['first', 'second'] && $result['started'] === 2,
    'An initially empty Queue receives its Job on a later round');

$jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
$policy = JobQueueServerSettings::fromArray(['runtime_seconds' => 1, 'runtime_buffer_seconds' => 0, 'poll_interval_ms' => 100]);
$result = JobQueueManager::create('system_cron', $records, $jobs, $catalog)->run($policy);
$runners = array_filter($records->history, static fn(array $row): bool => $row['manager_id'] !== null);
checkRoundRobin($result['started'] === 0 && $jobs->pullAttempts > count($runners),
    'Idle System Cron keeps polling Runner queues');
foreach ($runners as $runnerId => $row) {
    checkRoundRobin(in_array($runnerId, $records->beats, true), 'Each Runner reports its own activity when polling its Queue');
}

