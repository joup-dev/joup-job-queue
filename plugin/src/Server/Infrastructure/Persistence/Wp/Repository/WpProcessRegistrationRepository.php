<?php

/**
 * Joup Queue
 *
 * Server-owned managers and manager-owned runners; one Manager registration per invocation.
 *
 * File: WpProcessRegistrationRepository.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\RunnerStatus;
use JOUP\Queue\Server\Application\RunnerResult;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

// Process admission, ownership and heartbeat checks require direct SQL and current cross-process state.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Server-owned managers and manager-owned runners; one Manager registration per invocation.
 */
final class WpProcessRegistrationRepository implements ProcessRegistrationRepository {

    /**
     * @inheritDoc
     */
    public function reserveManager(int $limit, int $jobTimeout, array $identity = [], string $context = 'system_cron', string $executionMode = 'multi_process'): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($limit < 1 || $jobTimeout < 1) {
                throw new \InvalidArgumentException('Parent limit and job timeout must be positive.');
            }
            if (!in_array($context, ['system_cron', 'wp_cron'], true) || !in_array($executionMode, ['single_process', 'multi_process'], true)
                    || ($context === 'wp_cron' && $executionMode !== 'single_process')) {
                throw new \InvalidArgumentException('Invalid execution context or mode.');
            }
            $tableManager = WpJobQueueTables::manager();
            $database = $wpdb->get_var('SELECT DATABASE()');
            $this->checkDatabase();
            $lock = 'joup_queue_parents_' . \substr(\hash('sha256', $database . '.' . $tableManager), 0, 44);
            $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock));
            $this->checkDatabase();
            if ((string) $locked !== '1') {
                throw new \RuntimeException('Could not lock server admission.');
            }
            try {
                $count = $wpdb->get_var(
                        $wpdb->prepare(
                                "SELECT COUNT(*) FROM %i
                                 WHERE COALESCE((SELECT heartbeat_at FROM %i h WHERE h.manager_id = %i.id
                                    ORDER BY heartbeat_at DESC LIMIT 1), created_at)
                                    > DATE_SUB(UTC_TIMESTAMP(), INTERVAL job_timeout SECOND)
                                    AND status = 'active' AND execution_context = %s",
                                $tableManager, WpJobQueueTables::heartbeat(), $tableManager, $context
                        )
                );
                $this->checkDatabase();
                if ((int) $count >= $limit) {
                    Debug::info('Manager admission denied: trigger=' . $context . ', active=' . $count . ', limit=' . $limit, __METHOD__);
                    return null;
                }
                if ($wpdb->query('START TRANSACTION') === false) {
                    throw new \RuntimeException('Could not start manager registration transaction.');
                }
                try {
                    $id = $this->insert(WpJobQueueTables::manager(), ['job_timeout' => $jobTimeout,
                        'execution_context' => $context, 'execution_mode' => $executionMode], $identity);
                    if ($wpdb->query('COMMIT') === false) {
                        throw new \RuntimeException('Could not commit manager registrations.');
                    }
                    Debug::info('Manager registered: id=' . $id . ', trigger=' . $context . ', mode=' . $executionMode, __METHOD__);
                    return $id;
                } catch (\Throwable $error) {
                    $wpdb->query('ROLLBACK');
                    throw $error;
                }
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function createRunner(string $managerId, JobQueueRunnerSettings $settings): string {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $manager = $wpdb->get_row($wpdb->prepare(
                            "SELECT id, execution_context, execution_mode FROM %i
                     WHERE id = %s AND status = 'active'", WpJobQueueTables::manager(),
                            $managerId
                    ), ARRAY_A);
            $this->checkDatabase();
            if ($manager === null) {
                throw new \RuntimeException('The Manager registration is no longer active.');
            }
            if ($wpdb->query('START TRANSACTION') === false) {
                throw new \RuntimeException('Could not start Runner registration transaction.');
            }
            try {
                $id = $this->insert(WpJobQueueTables::runner(), [
                    'id' => $settings->runnerId, 'manager_id' => $managerId, 'queue_name' => $settings->queueName,
                    'execution_context' => $manager['execution_context'], 'execution_mode' => $manager['execution_mode'],
                    'started_at' => $manager['execution_mode'] === 'single_process' ? gmdate('Y-m-d H:i:s') : null,
                    'runner_state' => RunnerStatus::PENDING_STARTUP,
                    'claim_deadline' => $settings->claimDeadline,
                    'poll_interval_ms' => $settings->pollIntervalMs,
                    'heartbeat_interval_seconds' => $settings->heartbeatIntervalSeconds, 'job_timeout' => $settings->jobTimeout,
                ]);
                if ($wpdb->query('COMMIT') === false) {
                    throw new \RuntimeException('Could not commit Runner registration.');
                }
                Debug::info('Runner registered: id=' . $id . ', manager=' . $managerId . ', queue=' . $settings->queueName . ', claiming_deadline=' . gmdate('Y-m-d H:i:s', (int) $settings->claimDeadline) . ' UTC', __METHOD__);
                return $id;
            } catch (\Throwable $error) {
                $wpdb->query('ROLLBACK');
                throw $error;
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function recordChildProcess(string $runnerId, array $identity): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $this->validateIdentity($identity);
            // Empty identities are invalid; NULLIF preserves SQL NULL for a missing identity.
            // Only the manager records startup identity; children never adopt or rewrite it.
            $updated = $wpdb->query($wpdb->prepare(
                            "UPDATE %i
                     SET process_pid = %d, host_id = %s, process_start_id = NULLIF(%s, ''),
                         started_at = UTC_TIMESTAMP()
                     WHERE id = %s AND status = 'active' AND started_at IS NULL",
                            WpJobQueueTables::runner(),
                            $identity['process_pid'],
                            $identity['host_id'],
                            $identity['process_start_id'] ?? '',
                            $runnerId
                    ));
            $this->checkDatabase();
            if ($updated === 0) {
                // An earlier write may have committed before its connection failed. Accept an
                // identical retry without changing the recorded process or its original start time.
                $row = $wpdb->get_row($wpdb->prepare(
                                'SELECT process_pid, host_id, process_start_id, started_at FROM %i
                     WHERE id = %s', WpJobQueueTables::runner(), $runnerId
                        ), ARRAY_A);
                $this->checkDatabase();
                if (\is_array($row) && $row['started_at'] !== null && (int) $row['process_pid'] === $identity['process_pid'] && $row['host_id'] === $identity['host_id'] && $row['process_start_id'] === $identity['process_start_id']) {
                    return;
                }
            }
            if ($updated !== 1) {
                throw new \RuntimeException('Could not record the launched runner process.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function getRunnerSettings(string $runnerId): ?JobQueueRunnerSettings {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                            'SELECT id, queue_name, claim_deadline, poll_interval_ms, heartbeat_interval_seconds, job_timeout
                 FROM %i
                 WHERE id = %s AND status = %s AND execution_mode = %s', WpJobQueueTables::runner(), $runnerId, 'active', 'multi_process'
                    ), ARRAY_A);
            $this->checkDatabase();
            if (!\is_array($row)) {
                return null;
            }
            return new JobQueueRunnerSettings(
                    (string) $row['id'], (string) $row['queue_name'], (float) $row['claim_deadline'],
                    (int) $row['poll_interval_ms'], (int) $row['heartbeat_interval_seconds'], (int) $row['job_timeout']
            );
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function heartbeatManager(string $id): void {
        Debug::trace('Entering', __METHOD__);
        try {
            (new WpHeartbeatRepository())->manager($id);
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function reportRunnerStatus(string $runnerId, RunnerStatus $status): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $updated = $wpdb->query($wpdb->prepare('UPDATE %i
                SET runner_state = %s WHERE id = %s AND status = %s', WpJobQueueTables::runner(),
                            $status->state(), $runnerId, 'active'));
            $this->checkDatabase();
            if ($updated === 0 && !$this->isActive(WpJobQueueTables::runner(), $runnerId)) {
                throw new \RuntimeException('The runner registration is no longer active.');
            }
            (new WpHeartbeatRepository())->runner($runnerId, $status->heartbeatAt());
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function heartbeatRunner(string $runnerId, \DateTimeImmutable $at): void {
        try {
            (new WpHeartbeatRepository())->runner($runnerId, $at);
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function reportRunnerResult(string $runnerId, RunnerResult $result): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $json = \json_encode(['exception_class' => $result->exceptionClass(), 'error_message' => $result->errorMessage(),
                'exception_trace' => $result->exceptionTrace()], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $updated = $wpdb->query($wpdb->prepare('UPDATE %i
                SET runner_result = %s WHERE id = %s AND status = %s', WpJobQueueTables::runner(), $json, $runnerId, 'active'));
            $this->checkDatabase();
            if ($updated === 0 && !$this->isActive(WpJobQueueTables::runner(), $runnerId)) {
                throw new \RuntimeException('The runner registration is no longer active.');
            }
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function getRunnerStatus(string $runnerId): ?RunnerStatus {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare('SELECT r.runner_state, COALESCE((SELECT h.heartbeat_at FROM %i h
                    WHERE h.runner_id = r.id ORDER BY h.heartbeat_at DESC LIMIT 1), r.completed_at, r.created_at) AS heartbeat_at FROM %i r
                WHERE r.id = %s', WpJobQueueTables::heartbeat(), WpJobQueueTables::runner(), $runnerId), ARRAY_A);
            $this->checkDatabase();
            return \is_array($row) ? new RunnerStatus($row['runner_state'], new \DateTimeImmutable($row['heartbeat_at'], new \DateTimeZone('UTC'))) : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function getRunnerResult(string $runnerId): ?RunnerResult {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $json = $wpdb->get_var($wpdb->prepare('SELECT runner_result FROM %i
                WHERE id = %s', WpJobQueueTables::runner(), $runnerId));
            $this->checkDatabase();
            if ($json === null) {
                return null;
            }
            $data = \json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            return new RunnerResult($data['exception_class'], $data['error_message'], $data['exception_trace']);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function getRunnerHeartbeatAge(string $id): ?int {
        return (new WpHeartbeatRepository())->runnerAge($id);
    }

    /**
     * @inheritDoc
     */
    public function finishManager(string $id, ?string $error = null): void {
        try {
            global $wpdb;
            $wpdb->query($wpdb->prepare(
                            "UPDATE %i SET status = %s, error_message = NULLIF(%s, ''), completed_at = UTC_TIMESTAMP()
                     WHERE id = %s AND status = 'active'", WpJobQueueTables::manager(),
                            $error === null ? 'finished' : 'failed', $error ?? '', $id));
            $this->checkDatabase();
            (new WpHeartbeatRepository())->remove('manager:' . $id);
            Debug::info('Manager terminal report saved: id=' . $id . ', reported_error=' . ($error ?? 'none'), __METHOD__);
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function finishRunner(string $id, ?string $error = null): void {
        try {
            global $wpdb;
            $wpdb->query($wpdb->prepare(
                            "UPDATE %i SET
                        status = CASE WHEN %s <> '' OR JSON_TYPE(JSON_EXTRACT(runner_result, '$.error_message')) = 'STRING'
                            THEN 'failed' ELSE 'finished' END,
                        error_message = CASE WHEN %s <> '' THEN %s
                            WHEN JSON_TYPE(JSON_EXTRACT(runner_result, '$.error_message')) = 'STRING'
                                THEN JSON_UNQUOTE(JSON_EXTRACT(runner_result, '$.error_message')) ELSE NULL END,
                        completed_at = UTC_TIMESTAMP(), runner_state = %s
                     WHERE id = %s AND status = 'active'", WpJobQueueTables::runner(),
                            $error ?? '', $error ?? '', $error ?? '', RunnerStatus::SHUTTING_DOWN, $id));
            $this->checkDatabase();
            (new WpHeartbeatRepository())->remove('runner:' . $id);
            Debug::info('Runner terminal report saved: id=' . $id . ', reported_error=' . ($error ?? 'none'), __METHOD__);
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        }
    }

    /**
     * Apply Manager health before retention cleanup and subsequent admission.
     * Mark stale Managers in both modes; only inline Runners fail with their Manager.
     * A waiting Runner's own heartbeat cannot fail a healthy shared process.
     * @inheritDoc
     */
    public function cleanupHistory(int $retentionHours): void {
        if ($retentionHours < 1) {
            throw new \InvalidArgumentException('History retention must be positive.');
        }
        global $wpdb;
        $heartbeats = new WpHeartbeatRepository();
        $heartbeats->cleanup();
        // Time out Managers in both modes; native Runners retain independent health checks.
        $wpdb->query($wpdb->prepare(
                        "UPDATE %i SET status = 'failed', completed_at = UTC_TIMESTAMP(),
                    error_message = 'Manager stopped reporting activity.'
                 WHERE status = 'active'
                    AND COALESCE((SELECT heartbeat_at FROM %i h WHERE h.manager_id = %i.id
                        ORDER BY heartbeat_at DESC LIMIT 1), created_at)
                        <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL job_timeout SECOND)",
                        WpJobQueueTables::manager(), WpJobQueueTables::heartbeat(), WpJobQueueTables::manager()));
        $this->checkDatabase();
        if ($wpdb->rows_affected > 0) {
            Debug::info('Manager cleanup: timed_out=' . $wpdb->rows_affected, __METHOD__);
        }
        $wpdb->query($wpdb->prepare(
                        "UPDATE %i r LEFT JOIN %i m ON m.id = r.manager_id
                 SET r.status = 'failed', r.completed_at = UTC_TIMESTAMP(),
                     r.error_message = 'Single-process manager is no longer active.'
                 WHERE r.status = 'active' AND r.execution_mode = 'single_process'
                     AND (m.id IS NULL OR m.status <> 'active')",
                        WpJobQueueTables::runner(), WpJobQueueTables::manager()));
        $this->checkDatabase();
        if ($wpdb->rows_affected > 0) {
            Debug::info('Runner cleanup: failed_inline=' . $wpdb->rows_affected, __METHOD__);
        }
        $heartbeats->cleanup();
        foreach ([WpJobQueueTables::runner(), WpJobQueueTables::manager()] as $table) {
            $wpdb->query($wpdb->prepare(
                            "DELETE FROM %i WHERE status <> 'active'
                        AND completed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)", $table, $retentionHours));
            $this->checkDatabase();
            if ($wpdb->rows_affected > 0) {
                Debug::info('History cleanup: table=' . $table . ', deleted=' . $wpdb->rows_affected, __METHOD__);
            }
        }
    }

    /**
     * @param string $table Trusted registration table.
     * @param string $id Identity.
     * @return bool Still active.
     */
    private function isActive(string $table, string $id): bool {
        global $wpdb;
        $live = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE id = %s AND status = 'active'", $table, $id));
        $this->checkDatabase();
        return $live !== null;
    }

    /**
     * @inheritDoc
     */
    public function removeManager(string $id): void {
        $this->removeRegistration(WpJobQueueTables::manager(), $id);
    }

    /**
     * @inheritDoc
     */
    public function removeRunner(string $id): void {
        $this->removeRegistration(WpJobQueueTables::runner(), $id);
    }

    /**
     * @param string $table Trusted registration table.
     * @param string $id Registration ID.
     * @return void
     */
    private function removeRegistration(string $table, string $id): void {
        global $wpdb;
        $wpdb->delete($table, ['id' => $id], ['%s']);
        $this->checkDatabase();
        (new WpHeartbeatRepository())->remove(($table === WpJobQueueTables::manager() ? 'manager:' : 'runner:') . $id);
    }

    /**
     * @inheritDoc
     */
    public function getOrphanedChildren(string $hostId): array {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $tableRunner = WpJobQueueTables::runner();
            $tableManager = WpJobQueueTables::manager();
            $rows = $wpdb->get_results($wpdb->prepare(
                            "SELECT c.id, c.process_pid, c.host_id, c.process_start_id FROM %i c
                 LEFT JOIN %i p ON p.id = c.manager_id
                 WHERE c.host_id = %s AND c.status = 'active' AND c.execution_mode = 'multi_process'
                   AND c.process_pid > 1 AND c.process_start_id IS NOT NULL
                   AND COALESCE((SELECT heartbeat_at FROM %i h WHERE h.runner_id = c.id
                        ORDER BY heartbeat_at DESC LIMIT 1), c.created_at) <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL c.job_timeout SECOND)
                   AND (p.id IS NULL OR p.status <> 'active'
                        OR COALESCE((SELECT heartbeat_at FROM %i h WHERE h.manager_id = p.id
                            ORDER BY heartbeat_at DESC LIMIT 1), p.created_at) <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL p.job_timeout SECOND))",
                            $tableRunner,
                            $tableManager,
                            $hostId, WpJobQueueTables::heartbeat(), WpJobQueueTables::heartbeat()
                    ), ARRAY_A);
            $this->checkDatabase();
            foreach ($rows as &$row) {
                $row['id'] = (string) $row['id'];
                $row['process_pid'] = (int) $row['process_pid'];
            }
            return $rows;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $table Trusted manager or runner table name.
     * @param array<string,int|float|string|null> $values Component fields, including the Manager-assigned Runner ID when registering a Runner.
     * @param array{process_pid:int,host_id:string,process_start_id:?string}|array{} $identity Manager identity, if available.
     * @return string New random registration primary key; existing records are never overwritten.
     */
    private function insert(string $table, array $values, array $identity = []): string {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($identity !== []) {
                $this->validateIdentity($identity);
            }
            $now = $wpdb->get_var('SELECT UTC_TIMESTAMP()');
            $this->checkDatabase();
            // Managers assign Runner IDs before registration. Manager registrations generate their own ID here.
            // Database primary keys reject reuse; neither path overwrites an existing identity.
            $id = $values['id'] ?? \bin2hex(\random_bytes(16));
            $inserted = $wpdb->insert($table,
                    ['id' => $id] + $values + ['created_at' => $now] + $identity);
            $this->checkDatabase();
            if ($inserted !== 1) {
                throw new \RuntimeException('Could not register queue process.');
            }
            $heartbeats = new WpHeartbeatRepository();
            if ($table === WpJobQueueTables::manager()) {
                $heartbeats->manager($id);
            } else {
                $heartbeats->runner($id, new \DateTimeImmutable($now, new \DateTimeZone('UTC')));
            }
            return $id;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<string,mixed> $identity OS identity; interpreted only by management infrastructure.
     * @return void
     */
    private function validateIdentity(array $identity): void {
        Debug::trace('Entering', __METHOD__);
        try {
            if (!\is_int($identity['process_pid'] ?? null) || $identity['process_pid'] < 1 || $identity['process_pid'] > 2_147_483_647 || !\is_string($identity['host_id'] ?? null) || !\preg_match('/\A[a-f0-9]{64}\z/', $identity['host_id']) || !\array_key_exists('process_start_id', $identity) || ($identity['process_start_id'] !== null && (!\is_string($identity['process_start_id']) || $identity['process_start_id'] === '' || \strlen($identity['process_start_id']) > 255))) {
                throw new \InvalidArgumentException('Invalid process identity.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return void
     */
    private function checkDatabase(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($wpdb->last_error !== '') {
                throw new \RuntimeException('Process database error: ' . $wpdb->last_error);
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
