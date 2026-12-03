<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: job-heartbeat-timeout.php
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
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Shared\JobStatus;

function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$jobs = new ClientTestJobRepository();
$records = new ClientTestProcessRegistrations(); // Original runner registrations are deliberately absent.
$start = new DateTimeImmutable();
$jobs->now = $start;
$old = $jobs->createJob('shared', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(2));
$jobs->pullJob('shared', str_repeat('a', 32), 900);
$short = $jobs->createJob('shared', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(2));
$jobs->pullJob('shared', str_repeat('b', 32), 10);
$jobs->updateJobProgress($jobs->peekJob($short->token()), new \JOUP\Queue\Shared\JobProgress(2, 1, 0));
$fresh = $jobs->createJob('shared', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
$jobs->pullJob('shared', str_repeat('c', 32), 10);
$pending = $jobs->createJob('shared', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
$jobs->now = $start->modify('+19 seconds');
$jobs->pulseJob($jobs->peekJob($fresh->token()));
$jobs->now = $start->modify('+20 seconds');
$timeouts = $jobs->jobTimeouts;
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('f', 64), 'process_start_id' => 'replacement-host']; }
    public function terminate(array $identity): bool { throw new LogicException('Job timeout must not require a process signal'); }
};
$launcher = new class implements ProcessLauncher {
    public function launch(string $runnerId): int { throw new LogicException('Maintenance must not start runners'); }
    public function isRunning(int $pid): bool { throw new LogicException('No child handles exist'); }
    public function terminate(int $pid, bool $force = false): bool { throw new LogicException('No child handles exist'); }
    public function close(int $pid): ?int { throw new LogicException('No child handles exist'); }
};
(new JobQueueServer($records, $launcher, $processes, $jobs, JobWorkerCatalog::instance()))
        ->run(JobQueueServerSettings::fromArray(['job_timeout' => 60]));
check($jobs->peekJob($short->token())->status() === JobStatus::PENDING,
        'Replacement host requeues a job after its runner-assigned timeout without a runner registration or process signal');
check($jobs->peekJob($old->token())->status() === JobStatus::IN_PROGRESS,
        'New manager policy does not shorten an older job\'s stored timeout');
check($jobs->peekJob($fresh->token())->status() === JobStatus::IN_PROGRESS
        && $jobs->peekJob($pending->token())->status() === JobStatus::PENDING,
        'Recent heartbeat and pending jobs are left alone');
check($jobs->peekJob($short->token())->progress()->successfulItems() === 0
        && $jobs->peekJob($short->token())->progress()->failedItems() === 0,
        'A new attempt starts with cleared progress');
check($jobs->jobTimeouts === $timeouts, 'Heartbeats and cleanup never change stored timeout values');
check($jobs->recoverStaleJobs() === 0, 'Repeated timeout cleanup is idempotent');
$jobs->now = $start->modify('+901 seconds');
check($jobs->recoverStaleJobs() === 2 && $jobs->peekJob($old->token())->status() === JobStatus::PENDING,
        'Remaining jobs return to pending only when their own stored heartbeat deadlines pass');
try {
    $jobs->pulseJob($short);
    throw new LogicException('Late heartbeat revived a requeued job');
} catch (RuntimeException $error) {
    check($jobs->peekJob($short->token())->status() === JobStatus::PENDING, 'Late heartbeat cannot revive a timed-out execution');
}
