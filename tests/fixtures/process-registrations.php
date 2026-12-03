<?php

/**
 * Joup Queue
 *
 * In-memory active-row projection plus retained terminal diagnostics in history.
 *
 * File: process-registrations.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// Process-supervision fixtures explicitly exercise Pro execution.
require_once __DIR__ . '/license.php';
\JOUP\Queue\Server\Application\JobQueueLicense::configure(ClientTestLicense::service());

use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\RunnerStatus;
use JOUP\Queue\Server\Application\RunnerResult;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;

/**
 * In-memory active-row projection plus retained terminal diagnostics in history.
 */
class ClientTestProcessRegistrations implements ProcessRegistrationRepository {
    public array $rows = [], $removed = [], $history = [], $beats = [], $orphans = [];
    public bool $admit = true, $failHeartbeat = false;
    public int $age = 0;

    public function reserveManager(int $limit, int $jobTimeout, array $identity = [], string $context = 'system_cron', string $executionMode = 'multi_process'): ?string {
        if (!$this->admit) { return null; }
        $id = bin2hex(random_bytes(16));
        $this->history[$id] = $this->rows[$id] = ['manager_id' => null, 'identity' => $identity,
            'job_timeout' => $jobTimeout, 'status' => 'active',
            'execution_context' => $context, 'execution_mode' => $executionMode];
        return $id;
    }
    public function createRunner(string $managerId, JobQueueRunnerSettings $settings): string {
        if (!isset($this->rows[$managerId])) { throw new RuntimeException('Missing manager registration'); }
        $id = $settings->runnerId;
        $this->history[$id] = $this->rows[$id] = ['manager_id' => $managerId,
            'status' => 'active', 'execution_context' => $this->rows[$managerId]['execution_context'],
            'execution_mode' => $this->rows[$managerId]['execution_mode'],
            'runner_status' => new RunnerStatus(RunnerStatus::PENDING_STARTUP, new DateTimeImmutable()),
            'settings' => $settings];
        return $id;
    }
    public function recordChildProcess(string $runnerId, array $identity): void {
        $this->rows[$runnerId]['identity'] = $identity; $this->history[$runnerId] = $this->rows[$runnerId];
    }
    public function getRunnerSettings(string $runnerId): ?JobQueueRunnerSettings { return ($this->rows[$runnerId]['execution_mode'] ?? null) === 'multi_process' ? ($this->rows[$runnerId]['settings'] ?? null) : null; }
    public function heartbeatManager(string $id): void {
        if ($this->failHeartbeat) { throw new RuntimeException('Injected activity persistence failure'); }
        if (!isset($this->rows[$id])) { throw new RuntimeException('Missing registration'); }
        $this->beats[] = $id;
    }
    public function reportRunnerStatus(string $runnerId, RunnerStatus $status): void {
        if ($this->failHeartbeat) { throw new RuntimeException('Injected activity persistence failure'); }
        if (!isset($this->rows[$runnerId])) { throw new RuntimeException('Missing runner registration'); }
        $this->beats[] = $runnerId; $this->rows[$runnerId]['runner_status'] = $status;
        $this->history[$runnerId] = $this->rows[$runnerId];
    }
    public function heartbeatRunner(string $runnerId, DateTimeImmutable $at): void {
        if ($this->failHeartbeat) { throw new RuntimeException('Injected activity persistence failure'); }
        if (!isset($this->rows[$runnerId])) { throw new RuntimeException('Missing runner registration'); }
        $this->beats[] = $runnerId;
        $this->rows[$runnerId]['runner_status'] = new RunnerStatus($this->rows[$runnerId]['runner_status']->state(), $at);
        $this->history[$runnerId] = $this->rows[$runnerId];
    }
    public function reportRunnerResult(string $runnerId, RunnerResult $result): void {
        if (!isset($this->rows[$runnerId])) { throw new RuntimeException('Missing registration'); }
        $this->rows[$runnerId]['runner_result'] = $result; $this->history[$runnerId] = $this->rows[$runnerId];
    }
    public function getRunnerStatus(string $runnerId): ?RunnerStatus { return $this->rows[$runnerId]['runner_status'] ?? null; }
    public function getRunnerResult(string $runnerId): ?RunnerResult { return $this->rows[$runnerId]['runner_result'] ?? null; }
    public function getRunnerHeartbeatAge(string $id): ?int { return isset($this->rows[$id]) ? $this->age : null; }
    private function finishRecord(string $id, ?string $error = null): void {
        $this->removed[] = $id;
        if (!isset($this->rows[$id])) { return; }
        $this->history[$id] = array_replace($this->rows[$id], ['status' => $error === null ? 'finished' : 'failed',
            'error_message' => $error, 'completed_at' => gmdate('Y-m-d H:i:s')]);
        unset($this->rows[$id]);
    }
    public function finishManager(string $id, ?string $error = null): void { $this->finishRecord($id, $error); }
    public function finishRunner(string $id, ?string $error = null): void {
        $result = $this->rows[$id]['runner_result'] ?? null;
        $this->finishRecord($id, $error ?? ($result !== null && !$result->isSuccessful() ? $result->errorMessage() : null));
    }
    public function cleanupHistory(int $retentionHours): void {}
    public function removeRunner(string $id): void { $this->removed[] = $id; unset($this->rows[$id]); }
    public function removeManager(string $id): void { $this->removed[] = $id; unset($this->rows[$id]); }
    public function getOrphanedChildren(string $hostId): array { return $this->orphans; }
}

/** Create isolated Manager configuration for native monitoring fixtures. */
function testQueueSetupForManager(string $managerId, string $queueName, int $processes, int $pollIntervalMs,
        int $heartbeatIntervalSeconds, int $jobTimeout, int $terminationGraceSeconds, ?float $claimDeadline = null): object {
    return (object) ['managerId' => $managerId, 'queueName' => $queueName, 'claimDeadline' => $claimDeadline,
        'settings' => \JOUP\Queue\Server\Application\Settings\JobQueueServerSettings::fromArray([
            'processes' => $processes, 'poll_interval_ms' => $pollIntervalMs,
            'heartbeat_interval_seconds' => $heartbeatIntervalSeconds, 'job_timeout' => $jobTimeout,
            'termination_grace_seconds' => $terminationGraceSeconds])];
}

/** Register one individual Runner using an isolated Queue setup. */
function registerTestRunner(ProcessRegistrationRepository $records, object $setup): string {
    $settings = $setup->settings;
    return $records->createRunner($setup->managerId, new JobQueueRunnerSettings(bin2hex(random_bytes(16)),
        $setup->queueName, $setup->claimDeadline, $settings->getInt('poll_interval_ms'),
        $settings->getInt('heartbeat_interval_seconds'), $settings->getInt('job_timeout')));
}

/** Create an admitted Manager with an explicit cutoff for isolated tests. */
function testQueueSetup(ProcessRegistrationRepository $records, string $name = 'one', int $count = 1,
        int $jobTimeout = 900, int $runtime = 1, int $heartbeat = 1): object {
    $id = $records->reserveManager(64, $jobTimeout);
    return testQueueSetupForManager($id, $name, $count, 10, $heartbeat, $jobTimeout, 0, microtime(true) + $runtime);
}

/** Register one Runner for isolated execution tests. */
function testRunner(ProcessRegistrationRepository $records, string $name, int $jobTimeout = 900, int $runtime = 1, int $heartbeat = 1): string {
    return registerTestRunner($records, testQueueSetup($records, $name, 1, $jobTimeout, $runtime, $heartbeat));
}
