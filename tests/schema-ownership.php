<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: schema-ownership.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Server\JobQueueServer;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Process\{ProcessControl, ProcessLauncher};
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Client\Api\{JobQueue, JobQueueFactory};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Shared\{Job, JobPayload, JobResult};

define('JOUP_QUEUE_FORCE_SCHEMA_UPDATE', true);
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$records = new ClientTestProcessRegistrations();
$launcher = new class implements ProcessLauncher {
    public function launch(string $id): int { throw new LogicException('This test must not launch processes'); }
    public function isRunning(int $pid): bool { throw new LogicException('No child handles'); }
    public function terminate(int $pid, bool $force = false): bool { throw new LogicException('No child handles'); }
    public function close(int $pid): ?int { throw new LogicException('No child handles'); }
};
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'test']; }
    public function terminate(array $identity): bool { throw new LogicException('No orphaned processes'); }
};
$jobs = new ClientTestJobRepository();
$server = new JobQueueServer($records, $launcher, $processes, $jobs, JobWorkerCatalog::instance());
$result = $server->run(Settings::fromArray([]));
check(!$result['admitted'] && $records->history === [],
        'Server can perform maintenance without installation or manager admission when no queues are registered');
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
$q = (new JobQueueFactory())->createQueue('schema_ownership');
$q->registerJobWorker(new class implements JobWorker {
    public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
});
$id = testRunner($records, $q->name());
$count = $server->run(Settings::fromArray(['mode' => 'runner', 'runner_id' => $id]));
check($count === 0, 'Runner dispatch only executes its assignment; schema belongs to plugin initialization');
try {
    $server->run(Settings::fromArray(['mode' => 'runner', 'runner_id' => str_repeat('f', 32)]));
    throw new LogicException('Unknown runner accepted');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'registration is missing'),
            'Missing runner registration fails without doing work');
}
