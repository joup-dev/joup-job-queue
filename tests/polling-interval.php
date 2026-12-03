<?php
/**
 * Joup Queue
 *
 * * Verify that polling waits apply only when no runnable work remains.
 *
 * File: polling-interval.php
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
use JOUP\Queue\Server\Application\Settings\{JobQueueServerSettings, JobQueueRunnerSettings};
use JOUP\Queue\Shared\{Job, JobPayload, JobResult};

/**
 * Assert queue-draining behavior with a polling wait as long as the whole runtime.
 */
function checkPolling(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
foreach (['runner', 'single_process'] as $mode) {
    (new ReflectionProperty(JobWorkerCatalog::class, 'instance'))->setValue(null, null);
    $jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
    (new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
    (new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
    $queueName = 'poll_' . $mode;
    $queue = (new JobQueueFactory())->createQueue($queueName);
    $worker = new class implements JobWorker {
        public array $times = [];
        /**
         * Record the execution time without adding any artificial delay.
         */
        public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
            $this->times[] = microtime(true);
            return JobResult::completed();
        }
    };
    $queue->registerJobWorker($worker);
    for ($i = 0; $i < 5; $i++) { $queue->createJob(1, 'poll@example.test'); }
    $before = microtime(true);
    if ($mode === 'runner') {
        $id = testRunner($records, $queueName);
        $count = (new JobQueueRunner(new JobQueueRunnerSettings($id, $queueName, microtime(true) + 1, 1000, 1, 900),
            $jobs, $worker, $records))->run();
    } else {
        $settings = JobQueueServerSettings::fromArray(['runtime_seconds' => 1, 'runtime_buffer_seconds' => 0, 'poll_interval_ms' => 1000]);
        $manager = JobQueueManager::create('system_cron', $records, $jobs, JobWorkerCatalog::instance(), settings: $settings);
        $count = $manager->run($settings)['started'];
    }
    checkPolling($count === 5 && count($worker->times) === 5 && $worker->times[4] - $worker->times[0] < 0.5,
        'Queued Jobs run without a polling wait: ' . $mode);
    checkPolling(microtime(true) - $before >= 0.8 && $jobs->pullAttempts === 6,
        'Empty queue waits rather than repeatedly claiming work: ' . $mode);
}
