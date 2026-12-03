<?php
/**
 * Joup Queue
 *
 * * All runner modes stop claiming at Runtime minus Buffer without a PHP-derived cap.
 *
 * File: runtime-buffer.php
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
 * Assert the same cutoff across sequential and independently launched runners.
 */
function checkRuntimeBuffer(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$previousStart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
try {
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 1000;
    foreach (['system_cron', 'wp_cron', 'runner'] as $mode) {
        $jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
        (new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
        (new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
        $name = 'buffer_' . $mode;
        $queue = (new JobQueueFactory())->createQueue($name);
        $worker = new class implements JobWorker {
            public int $calls = 0;
            /**
             * Model a whole Job that finishes after the one-second claiming window.
             */
            public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
                $this->calls++;
                usleep(1100000);
                return JobResult::completed();
            }
        };
        $queue->registerJobWorker($worker);
        $queue->createJob(1, 'fixture@example.test'); $queue->createJob(1, 'fixture@example.test');
        if ($mode === 'runner') {
            $id = testRunner($records, $name);
            $count = (new JobQueueRunner(new JobQueueRunnerSettings($id, $name, microtime(true) + 1, 10, 1, 900),
                $jobs, $worker, $records))->run();
        } else {
            $settings = JobQueueServerSettings::fromArray(['wp_cron_enabled' => true,
                'runtime_seconds' => 2, 'runtime_buffer_seconds' => 1,
                'wp_cron_runtime_seconds' => 2, 'wp_cron_runtime_buffer_seconds' => 1]);
            $count = JobQueueManager::create($mode, $records, $jobs, JobWorkerCatalog::instance(), settings: $settings)
                ->run($settings)['started'];
        }
        checkRuntimeBuffer($count === 1 && $worker->calls === 1,
            'Runtime 2 minus Buffer 1 lets the active Job finish and prevents a second claim: ' . $mode);
    }
} finally {
    if ($previousStart === null) { unset($_SERVER['REQUEST_TIME_FLOAT']); }
    else { $_SERVER['REQUEST_TIME_FLOAT'] = $previousStart; }
}
