<?php

/**
 * Joup Queue
 *
 * Each invocation owns one Manager; each Manager owns its Runners. IDs are opaque random primary keys.
 * Manager/Runner reports are best-effort: log failures without throwing.
 * Registration, process identity and health reads remain strict.
 *
 * File: ProcessRegistrationRepository.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Repository;

use JOUP\Queue\Server\Application\RunnerStatus;
use JOUP\Queue\Server\Application\RunnerResult;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;

/**
 * Each invocation owns one Manager; each Manager owns its Runners. IDs are opaque random primary keys.
 * Manager/Runner reports are best-effort: log failures without throwing.
 * Registration, process identity and health reads remain strict.
 */
interface ProcessRegistrationRepository {

    /**
     * Atomically admit one Manager invocation, independently of its Runner queues.
     * @param int $limit Maximum concurrent invocations in this context, independent of queue count.
     * @param int $jobTimeout Assigned inactivity timeout in seconds.
     * @param array{process_pid:int,host_id:string,process_start_id:?string}|array{} $identity Shared supervising process identity.
     * @param string $context system_cron or wp_cron.
     * @param string $executionMode single_process or multi_process.
     * @return string|null New Manager ID, or null when admission is full.
     */
    public function reserveManager(int $limit, int $jobTimeout, array $identity = [], string $context = 'system_cron', string $executionMode = 'multi_process'): ?string;

    /**
     * @param string $managerId Owning Manager registration.
     * @param JobQueueRunnerSettings $settings Individual Runner identity and assignment, created by the Manager.
     * @return string New runner registration ID.
     */
    public function createRunner(string $managerId, JobQueueRunnerSettings $settings): string;

    /**
     * @param string $runnerId Assigned child registration.
     * @param array{process_pid:int,host_id:string,process_start_id:?string} $identity Launched process identity.
     * @return void
     */
    public function recordChildProcess(string $runnerId, array $identity): void;

    /**
     * @param string $runnerId Assigned ID.
     * @return JobQueueRunnerSettings|null Existing runner assignment.
     */
    public function getRunnerSettings(string $runnerId): ?JobQueueRunnerSettings;

    /**
     * @param string $id Unique manager ID.
     * @return void
     */
    public function heartbeatManager(string $id): void;

    /**
     * @param string $runnerId Assigned child registration.
     * @param RunnerStatus $status Current state and activity time.
     * @return void
     */
    public function reportRunnerStatus(string $runnerId, RunnerStatus $status): void;

    /**
     * Report only Runner activity without updating state or checking affected-row counts.
     * @param string $runnerId Assigned Runner identity.
     * @param \DateTimeImmutable $at Own activity timestamp.
     */
    public function heartbeatRunner(string $runnerId, \DateTimeImmutable $at): void;

    /**
     * @param string $runnerId Assigned child registration.
     * @param RunnerResult $result Final startup/execution outcome.
     * @return void
     */
    public function reportRunnerResult(string $runnerId, RunnerResult $result): void;

    /**
     * @param string $runnerId Child registration.
     * @return RunnerStatus|null State/activity report, or null when missing.
     */
    public function getRunnerStatus(string $runnerId): ?RunnerStatus;

    /**
     * @param string $runnerId Child registration.
     * @return RunnerResult|null Final outcome; null while unfinished or unable to report.
     */
    public function getRunnerResult(string $runnerId): ?RunnerResult;

    /**
     * @param string $id Runner registration ID.
     * @return int|null Seconds since activity, or null when absent.
     */
    public function getRunnerHeartbeatAge(string $id): ?int;

    /**
     * @param string $id Manager ID.
     * @param string|null $error Failure, or null for normal completion.
     */
    public function finishManager(string $id, ?string $error = null): void;

    /**
     * @param string $id Runner ID.
     * @param string|null $error Failure, or null to use its reported outcome.
     */
    public function finishRunner(string $id, ?string $error = null): void;

    /**
     * Fail stale Managers in both modes and their active inline Runners, then purge old history.
     * Inline Runner health follows its Manager; native Runner monitoring is separate.
     * Called on Manager startup before admission, not by an independent timer.
     * @param int $retentionHours Retain terminal diagnostics this many hours.
     * @return void Active registrations are never deleted by retention cleanup.
     */
    public function cleanupHistory(int $retentionHours): void;

    /**
     * @param string $id Explicit manager deletion; normal completion uses finishManager.
     * @return void
     */
    public function removeManager(string $id): void;

    /**
     * @param string $id Explicit runner deletion; normal completion uses finishRunner.
     * @return void
     */
    public function removeRunner(string $id): void;

    /**
     * @param string $hostId Local host/container identity.
     * @return array<int,array{id:string,process_pid:int,host_id:string,process_start_id:string}> Stale runners whose manager is absent or stale.
     */
    public function getOrphanedChildren(string $hostId): array;
}
