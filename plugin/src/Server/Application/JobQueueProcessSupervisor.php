<?php

/**
 * Joup Queue
 *
 * Nonblocking Runner supervisor for one Queue, polled by the owning Manager.
 *
 * File: JobQueueProcessSupervisor.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;
use JOUP\Queue\Shared\Debug;

/**
 * Nonblocking Runner supervisor for one Queue, polled by the owning Manager.
 */
final class JobQueueProcessSupervisor {

    /**
     * Maximum replacements per original runner slot during one manager invocation.
     */
    private const MAX_RESTARTS = 3;

    /**
     * @var array<string,int> Failed Runner IDs mapped to the next slot replacement count.
     */
    private array $replacements = [];
    private float $replacementDeadline = 0.0;
    private bool $allowReplacements = false;

    /**
     * @var array<int,array{runner_id:string,identity:?array,recorded:bool,closed:bool,exit_code:?int,next_health_check_at:int,stopping_at:?float,forced:bool,restart_count:int}>
     */
    private array $children = [];

    /**
     * @var array<string,string|null> Exited/never-started registrations awaiting one best-effort terminal report.
     */
    private array $pendingRunnerReports = [];

    /**
     * @var array<int,string> Child startup errors only; workers log their own execution errors.
     */
    private array $errors = [];
    private bool $started = false;
    private int $startedCount = 0;

    /**
     * @param string $managerId Owning Manager registration.
     * @param string $queueName Queue handled by this Manager component.
     * @param float $claimDeadline Shared absolute claiming cutoff.
     * @param JobQueueServerSettings $settings Invocation-local Manager configuration; count and grace remain here.
     * @param ProcessRegistrationRepository $records Runner registration storage.
     * @param ProcessLauncher $launcher Retained native Runner process handles.
     * @param ProcessControl $processes Capture native Runner process identities for recovery.
     * @param JobRepository|null $jobs Normal timeout recovery before a replacement starts.
     * @return void
     */
    public function __construct(
            private readonly string $managerId,
            private readonly string $queueName,
            private readonly float $claimDeadline,
            private readonly JobQueueServerSettings $settings,
            private readonly ProcessRegistrationRepository $records,
            private readonly ProcessLauncher $launcher,
            private readonly ProcessControl $processes,
            private readonly ?JobRepository $jobs = null
    ) {
        
    }

    /**
     * @return void Launch this queue's runners, retaining every handle even if a later startup fails.
     */
    public function start(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($this->started) {
                throw new \LogicException('This queue manager has already started.');
            }
            $this->started = true;
            $this->replacementDeadline = $this->claimDeadline;
            try {
                for ($index = 0; $index < $this->settings->getInt('processes'); $index++) {
                    if (microtime(true) >= $this->replacementDeadline) {
                        break;
                    }
                    $this->launchRunner(0);
                }
                $this->allowReplacements = true;
            } catch (\Throwable $error) {
                // Partial startup still supervises every existing handle, but cannot add children.
                $this->replacements = [];
                throw $error;
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Create and save an individual Runner assignment, then launch it.
     * Preserve its registration even if startup fails.
     * @param int $restartCount Replacements already used by this slot.
     * @return void
     */
    private function launchRunner(int $restartCount): void {
        $assignment = new JobQueueRunnerSettings(bin2hex(random_bytes(16)), $this->queueName, $this->claimDeadline,
                $this->settings->getInt('poll_interval_ms'), $this->settings->getInt('heartbeat_interval_seconds'),
                $this->settings->getInt('job_timeout'));
        $runnerId = $this->records->createRunner($this->managerId, $assignment);
        if (microtime(true) >= $this->replacementDeadline) {
            $this->pendingRunnerReports[$runnerId] = 'Manager claiming window closed before launch.';
            return;
        }
        try {
            $pid = $this->launcher->launch($runnerId);
        } catch (\Throwable $error) {
            $this->pendingRunnerReports[$runnerId] = $error->getMessage();
            $this->errors[] = $error->getMessage();
            $this->queueReplacement($runnerId, $restartCount);
            return;
        }
        $this->children[$pid] = ['runner_id' => $runnerId, 'identity' => null, 'recorded' => false,
            'closed' => false, 'exit_code' => null, 'next_health_check_at' => 0,
            'stopping_at' => null, 'forced' => false, 'restart_count' => $restartCount];
        $this->startedCount++;
        Debug::info('Runner process launched: id=' . $runnerId . ', manager=' . $this->managerId . ', queue=' . $this->queueName . ', pid=' . $pid . ', replacement=' . ($restartCount > 0 ? 'true' : 'false'), __METHOD__);
        try {
            $this->children[$pid]['identity'] = $this->processes->getIdentity($pid);
        } catch (\Throwable $error) {
            // Keep the handle supervised; poll retries identity capture before recording it.
            Debug::exception($error, __METHOD__);
        }
    }

    /**
     * @param string $runnerId Failed registration.
     * @param int $restartCount Restarts used by its slot.
     * @return void
     */
    private function queueReplacement(string $runnerId, int $restartCount): void {
        if ($restartCount < self::MAX_RESTARTS) {
            $this->replacements[$runnerId] = $restartCount + 1;
        } else {
            Debug::warn('Runner replacement limit reached for queue ' . $this->queueName . '.', __METHOD__);
        }
    }

    /**
     * Perform one supervision pass without sleeping or waiting for a running process.
     * Control-operation failures retain native supervision; terminal reports are attempted once.
     * @return bool True when all Runner handles have closed, terminal reports were attempted and no replacements remain.
     */
    public function poll(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            $now = microtime(true);
            $healthCheckTime = \time();
            foreach ($this->children as $pid => &$child) {
                if (!$child['recorded']) {
                    try {
                        $child['identity'] ??= $this->processes->getIdentity($pid);
                        $this->records->recordChildProcess($child['runner_id'], $child['identity']);
                        $child['recorded'] = true;
                    } catch (\Throwable $error) {
                        Debug::exception($error, __METHOD__);
                    }
                }
                if (!$child['closed'] && !$this->launcher->isRunning($pid)) {
                    // Reap only an exited child. Its exit code remains available if diagnostic reports cannot be read.
                    $child['exit_code'] = $this->launcher->close($pid);
                    $child['closed'] = true;
                    Debug::info('Runner process exited: id=' . $child['runner_id'] . ', pid=' . $pid . ', exit_code=' . ($child['exit_code'] ?? 'unknown'), __METHOD__);
                }
                if ($child['closed']) {
                    try {
                        $status = $this->records->getRunnerStatus($child['runner_id']);
                        $result = $this->records->getRunnerResult($child['runner_id']);
                    } catch (\Throwable $error) {
                        Debug::exception($error, __METHOD__);
                        $status = null;
                        $result = null;
                    }
                    $failure = null;
                    if (($status === null || $status->state() === RunnerStatus::PENDING_STARTUP) && $child['exit_code'] !== 0) {
                        $message = 'Queue runner startup failed for ' . $child['runner_id'];
                        if ($child['exit_code'] !== null) {
                            $message .= ' (exit code ' . $child['exit_code'] . ')';
                        }
                        $failure = $message . ': ' . ($result?->errorMessage() ?? 'Runner did not finish initialization; see the child log.');
                        $this->errors[] = $failure;
                    } elseif ($result === null && $child['exit_code'] !== 0) {
                        $failure = 'Runner exited without a completion report.';
                    } elseif ($result !== null && !$result->isSuccessful()) {
                        // Execution failures belong to the runner log, not the parent's startup error list.
                        Debug::error('Runner ' . $child['runner_id'] . ' failed: ' . $result->errorMessage(), __METHOD__);
                    }
                    if ($failure === null && $child['exit_code'] !== null && $child['exit_code'] !== 0) {
                        $failure = 'Runner exited with code ' . $child['exit_code'] . '.';
                    }
                    $this->pendingRunnerReports[$child['runner_id']] = $failure ?? ($child['stopping_at'] !== null ? 'Runner terminated after its heartbeat timeout.' : null);
                    if ($failure !== null || $child['stopping_at'] !== null || ($result !== null && !$result->isSuccessful())) {
                        Debug::info('Runner replacement requested: id=' . $child['runner_id'] . ', reason=' . ($failure ?? ($child['stopping_at'] !== null ? 'inactivity timeout' : $result?->errorMessage())), __METHOD__);
                        $this->queueReplacement($child['runner_id'], $child['restart_count']);
                    }
                    unset($this->children[$pid]);
                    continue;
                }
                if ($child['stopping_at'] === null) {
                    if ($healthCheckTime < $child['next_health_check_at']) {
                        continue;
                    }
                    try {
                        $age = $this->records->getRunnerHeartbeatAge($child['runner_id']);
                        $child['next_health_check_at'] = $healthCheckTime + $this->settings->getInt('heartbeat_interval_seconds');
                    } catch (\Throwable $error) {
                        Debug::exception($error, __METHOD__);
                        // A failed activity read is not permission to terminate a child.
                        continue;
                    }
                    if ($age !== null && $age >= $this->settings->getInt('job_timeout') && $this->launcher->terminate($pid)) {
                        $child['stopping_at'] = $now;
                        Debug::warn('Requested termination of inactive runner PID ' . $pid . '.', __METHOD__);
                    }
                } elseif (!$child['forced'] && $now - $child['stopping_at'] >= $this->settings->getInt('termination_grace_seconds')) {
                    $child['forced'] = $this->launcher->terminate($pid, true);
                }
            }
            unset($child);
            foreach ($this->pendingRunnerReports as $id => $failure) {
                try {
                    // Retain diagnostics; unfinished jobs still wait for their own stored timeout.
                    $this->records->finishRunner($id, $failure);
                } catch (\Throwable $error) {
                    Debug::exception($error, __METHOD__);
                }
                // Final reporting is best-effort; cleanup handles registrations left active.
                unset($this->pendingRunnerReports[$id]);
            }
            if (!$this->allowReplacements || $this->replacementDeadline - microtime(true) < 1) {
                $this->replacements = [];
            }
            foreach ($this->replacements as $failedId => $restartCount) {
                $remaining = (int) floor($this->replacementDeadline - microtime(true));
                if ($remaining < 1) {
                    unset($this->replacements[$failedId]);
                    continue;
                }
                try {
                    // Recovery keeps Job timeout/ownership/retry rules; runner exit never forces an early retry.
                    $this->jobs?->recoverStaleJobs();
                    $remaining = (int) floor($this->replacementDeadline - microtime(true));
                    if ($remaining < 1) {
                        unset($this->replacements[$failedId]);
                        continue;
                    }
                    $this->launchRunner($restartCount);
                    unset($this->replacements[$failedId]);
                } catch (\Throwable $error) {
                    // Retry persistence on a later poll without losing supervision or launching a duplicate slot.
                    Debug::exception($error, __METHOD__);
                }
            }
            return $this->children === [] && $this->pendingRunnerReports === [] && $this->replacements === [];
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return void Stop adding runners while retaining supervision of existing handles.
     */
    public function stopReplacements(): void {
        $this->allowReplacements = false;
        $this->replacements = [];
    }

    /**
     * @return int Number of runner processes launched.
     */
    public function getStartedCount(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->startedCount;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<int,string> Runner startup errors.
     */
    public function getErrors(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->errors;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
