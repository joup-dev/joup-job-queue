<?php
/**
 * Joup Queue
 *
 * * Failed runners are replaced only inside the manager window and after history is saved.
 *
 * File: runner-replacements.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/process-registrations.php';
require __DIR__ . '/fixtures/queue-repository.php';

use JOUP\Queue\Server\Application\{JobQueueProcessSupervisor, RunnerStatus, RunnerResult};
use JOUP\Queue\Server\Application\Process\{ProcessLauncher, ProcessControl};

/**
 * Assert process replacement and deadline behavior without launching native processes.
 */
function checkReplacement(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
/**
 * Controlled child outcomes; each launched process has a unique native and database identity.
 */
final class ReplacementHandles implements ProcessLauncher {
    public array $ids = [], $signals = [], $closed = [];
    public ?\JOUP\Queue\Shared\Job $abandoned = null;
    public function __construct(private ClientTestProcessRegistrations $records, private string $failure, private ?ClientTestJobRepository $jobs = null) {}
    /**
     * Fail the first child, then report successful completion for its replacement.
     */
    public function launch(string $id): int {
        $pid = 100 + count($this->ids); $this->ids[$pid] = $id;
        $fails = count($this->ids) === 1 || $this->failure === 'always';
        if ($pid === 100 && $this->failure === 'terminated' && $this->jobs !== null) {
            $this->jobs->createJob('replacement', 1, 'fixture@example.test', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
            $this->abandoned = $this->jobs->pullJob('replacement', $id, 10);
            $this->jobs->now = $this->abandoned->heartbeatAt()->modify('+11 seconds');
        }

        if ($fails && in_array($this->failure, ['startup', 'always'], true)) { throw new RuntimeException('Cannot start runner'); }
        $this->records->reportRunnerStatus($id, new RunnerStatus(RunnerStatus::WAITING_FOR_JOB, new DateTimeImmutable()));
        if (!$fails || !in_array($this->failure, ['missing', 'terminated'], true)) {
            $this->records->reportRunnerResult($id, $fails && $this->failure === 'failed'
                ? RunnerResult::failed(new RuntimeException('Runner failed')) : RunnerResult::completed());
        }
        return $pid;
    }
    public function isRunning(int $pid): bool { return $pid === 100 && $this->failure === 'terminated' && $this->signals === []; }
    public function terminate(int $pid, bool $force = false): bool { $this->signals[] = [$pid, $force]; return true; }
    public function close(int $pid): ?int { $this->closed[] = $pid; return $pid === 100 && $this->failure === 'exit' ? 7 : 0; }
}
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('b', 64), 'process_start_id' => (string) $pid]; }
    public function terminate(array $identity): bool { throw new LogicException('Only retained runner handles may be stopped'); }
};
foreach (['failed', 'missing', 'terminated', 'exit', 'startup', 'always', 'success', 'buffer', 'expired'] as $failure) {
    $records = new ClientTestProcessRegistrations(); $records->age = $failure === 'terminated' ? 10 : 0;
    $base = testQueueSetup($records, 'replacement', 1, 10, 10, 1);
    $assignment = testQueueSetupForManager($base->managerId, $base->queueName, 1, 10, 1, 10, 0, claimDeadline: microtime(true) + (10) - ($failure === 'buffer' ? 10 : 2));
    $jobs = new ClientTestJobRepository();
    $handles = new ReplacementHandles($records, $failure === 'buffer' || $failure === 'expired' ? 'failed' : $failure, $jobs);
    $manager = new JobQueueProcessSupervisor($assignment->managerId, $assignment->queueName, $assignment->claimDeadline, $assignment->settings, $records, $handles, $processes, $jobs);
    $manager->start();
    if ($failure === 'expired') { (new ReflectionProperty($manager, 'replacementDeadline'))->setValue($manager, microtime(true) - 1); }
    $done = false;
    for ($poll = 0; $poll < 12 && !$done; $poll++) { $done = $manager->poll(); }
    $expected = match ($failure) { 'always' => 4, 'buffer' => 0, 'success', 'missing', 'expired' => 1, default => 2 };
    checkReplacement($done && count($handles->ids) === $expected && count(array_unique($handles->ids)) === $expected,
        'Replacement count and new identities follow the policy: ' . $failure);
    checkReplacement(count($records->rows) === 1 && isset($records->rows[$assignment->managerId]),
        'Every runner history is finished while manager ownership is preserved: ' . $failure);
    if ($failure === 'terminated') {
        $recovered = $jobs->peekJob($handles->abandoned->token());
        checkReplacement($recovered->status() === \JOUP\Queue\Shared\JobStatus::PENDING && $recovered->retryCount() === 1,
            'Timed-out Job is requeued through normal retry recovery before its replacement starts');
    }
    if ($expected > 1 && $failure !== 'always') {
        $id = array_values($handles->ids)[1];
        checkReplacement($records->history[$id]['settings']->claimDeadline === $assignment->claimDeadline,
            'Replacement receives the original absolute cutoff without a fresh Runtime');
    }
}

$records = new class extends ClientTestProcessRegistrations {
    public bool $failFinish = true;
    public function finishRunner(string $id, ?string $error = null): void {
        if ($this->failFinish) { $this->failFinish = false; throw new RuntimeException('History write failed'); }
        parent::finishRunner($id, $error);
    }
};
$assignment = testQueueSetup($records, 'replacement', 1, 10, 10, 1);
$handles = new ReplacementHandles($records, 'failed');
$manager = new JobQueueProcessSupervisor($assignment->managerId, $assignment->queueName, $assignment->claimDeadline, $assignment->settings, $records, $handles, $processes);
$manager->start(); $manager->poll();
checkReplacement(count($handles->ids) === 2, 'Failed Runner status write does not delay replacement');
$manager->poll();
checkReplacement(count($handles->ids) === 2, 'No extra replacement is created after the reporting failure');
$manager->poll();
