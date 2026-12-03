<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: queue-manager.php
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
use JOUP\Queue\Shared\JobStatus;

function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL; }
$jobs = new ClientTestJobRepository(); $records = new ClientTestProcessRegistrations();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
foreach (['one', 'two'] as $name) {
    (new JobQueueFactory())->createQueue($name)->registerJobWorker(new class implements JobWorker {
        public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
    });
}
$processes = new class implements ProcessControl {
    public array $terminated = [];
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'original']; }
    public function terminate(array $identity): bool { $this->terminated[] = $identity['id']; return true; }
};
$handles = new class($records, $jobs) implements ProcessLauncher {
    public array $ids = [], $polls = [], $events = [], $closed = [];
    public ?Job $abandoned = null;
    public function __construct(private ClientTestProcessRegistrations $records, private ClientTestJobRepository $jobs) {}
    public function launch(string $id): int {
        $pid = 100 + count($this->ids); $this->ids[$pid] = $id;
        $queue = $this->records->rows[$id]['settings']->queueName; $this->events[] = 'start:' . $queue;
        if ($queue === 'one' && $this->abandoned === null) {
            $this->jobs->createJob('one', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
            $this->abandoned = $this->jobs->pullJob('one', $id, 900);
        }
        return $pid;
    }
    public function isRunning(int $pid): bool {
        $name = $this->records->history[$this->ids[$pid]]['settings']->queueName;
        $this->events[] = 'poll:' . $name;
        return ($this->polls[$pid] = ($this->polls[$pid] ?? 0) + 1) < ($name === 'one' ? 3 : 1);
    }
    public function terminate(int $pid, bool $force = false): bool { throw new LogicException('No child is stale'); }
    public function close(int $pid): ?int { $this->closed[] = $pid; return 0; }
};
$server = new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance());
$result = $server->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'runtime_seconds' => 1, 'system_cron_multi_process_runtime_seconds' => 1]));
$managers = array_filter($records->history, static fn(array $row): bool => $row['manager_id'] === null);
check($result['started'] === 2 && count($managers) === 1,
        'One Manager registration owns Runners across all Queues');
check(array_slice($handles->events, 0, 2) === ['start:one', 'start:two'] && $handles->closed === [101, 100],
        "All queues start before polling; a slower queue does not delay another queue's completion");
$runnerHistory = array_filter($records->history, static fn(array $row): bool => $row['manager_id'] !== null);
check(count(array_unique(array_column($runnerHistory, 'manager_id'))) === 1,
    'Every Runner references the same invocation Manager ID');
check($records->rows === [] && count($records->removed) === 3, 'Completed registrations leave the active projection and remain in diagnostic history');
check($jobs->peekJob($handles->abandoned->token())->status() === JobStatus::IN_PROGRESS,
        'Runner exit removes its registration without prematurely recovering unfinished jobs');
$jobs->now = $handles->abandoned->heartbeatAt()->modify('+901 seconds'); $records->admit = false;
$server->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'runtime_seconds' => 1, 'system_cron_multi_process_runtime_seconds' => 1]));
check($jobs->peekJob($handles->abandoned->token())->status() === JobStatus::PENDING,
        'A later QueueServer startup returns overdue work to pending even when admission is full');

// Directly polling a manager never deletes the registration owned by QueueServer.
$records2 = new ClientTestProcessRegistrations(); $assignment = testQueueSetup($records2, 'two');
$instant = new class implements ProcessLauncher {
    public array $ids = [];
    public function launch(string $id): int { $this->ids[] = $id; return 123; }
    public function isRunning(int $pid): bool { return false; }
    public function terminate(int $pid, bool $force = false): bool { return false; }
    public function close(int $pid): ?int { return 0; }
};
$manager = new JobQueueProcessSupervisor($assignment->managerId, $assignment->queueName, $assignment->claimDeadline, $assignment->settings, $records2, $instant, $processes); $manager->start();
check($manager->poll() && isset($records2->rows[$assignment->managerId]) && !isset($records2->rows[$instant->ids[0]]),
        'Manager owns runner deletion; QueueServer retains ownership of manager deletion');

// Cleanup may terminate orphaned runner children, but must never target server/manager processes.
$records3 = new ClientTestProcessRegistrations(); $records3->admit = false;
$records3->rows[str_repeat('d', 32)] = ['manager_id' => null, 'process_pid' => 4001, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'old'];
$records3->orphans = [['id' => str_repeat('e', 32), 'process_pid' => 4002, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'old']];
$before = count($processes->terminated);
(new JobQueueServer($records3, $instant, $processes, $jobs, JobWorkerCatalog::instance()))->run(Settings::fromArray(['system_cron_multi_process' => true]));
check(array_slice($processes->terminated, $before) === [str_repeat('e', 32)]
        && $records3->removed === [str_repeat('e', 32)], 'QueueServer terminates only orphaned runners, never server/manager processes');

check(isset($records3->rows[str_repeat('d', 32)]), 'Runner cleanup leaves the server/manager registration untouched');
