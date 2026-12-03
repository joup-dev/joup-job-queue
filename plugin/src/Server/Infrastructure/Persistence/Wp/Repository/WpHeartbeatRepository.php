<?php

/**
 * Joup Queue
 *
 * Hierarchical activity storage.
 *
 * File: WpHeartbeatRepository.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
// Heartbeats use direct SQL against plugin-owned tables to preserve atomic writes and ownership checks.
// Health reads must use current database activity; caching could hide a stalled execution.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository;

use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Server\Application\Service\RunnerActivity;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Shared\JobStatus;
use function JOUP\Queue\Shared\Html\esc_html;

/**
 * Record one heartbeat per component and read indexed descendant activity for health checks.
 * Reports use one SQL statement, accept zero changed rows and propagate database errors
 * without a fallback registration lookup.
 */
final class WpHeartbeatRepository {

    /** @var array<string,int> Next allowed write for each Job/Runner execution in this process. */
    private static array $nextJobHeartbeatAt = [];

    /**
     * @param string $managerId Active Manager identity.
     * @return void Record only its own activity.
     */
    public function manager(string $managerId): void {
        global $wpdb;
        $written = $wpdb->query($wpdb->prepare(
                        "INSERT INTO %i (component_key, manager_id, runner_id, job_id, heartbeat_at)
             SELECT CONCAT('manager:', id), id, NULL, NULL, UTC_TIMESTAMP() FROM %i
             WHERE id = %s AND status = 'active'
             ON DUPLICATE KEY UPDATE heartbeat_at = VALUES(heartbeat_at)",
                        WpJobQueueTables::heartbeat(), WpJobQueueTables::manager(), $managerId));
        $this->reportWrite('Manager', $managerId, $written);
    }

    /**
     * @param string $runnerId Active Runner identity.
     * @param \DateTimeImmutable $at Own activity time.
     */
    public function runner(string $runnerId, \DateTimeImmutable $at): void {
        global $wpdb;
        $written = $wpdb->query($wpdb->prepare(
                        "INSERT INTO %i (component_key, manager_id, runner_id, job_id, heartbeat_at)
             SELECT CONCAT('runner:', id), manager_id, id, NULL, %s FROM %i
             WHERE id = %s AND status = 'active'
             ON DUPLICATE KEY UPDATE heartbeat_at = VALUES(heartbeat_at)",
                        WpJobQueueTables::heartbeat(), $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                        WpJobQueueTables::runner(), $runnerId));
        $this->reportWrite('Runner', $runnerId, $written);
    }

    /**
     * Record the initial activity of a newly owned claim, including retries by the same Runner.
     * A rolled-back claim must never suppress the next claim's initial heartbeat.
     *
     * @param Job $job Newly claimed Job inside its claim transaction.
     * @return void
     */
    public function startJob(Job $job): void {
        unset(self::$nextJobHeartbeatAt[$job->runnerId() . ':' . $job->id()]);
        $this->job($job);
    }

    /**
     * Throttle actual writes per assigned Job attempt using integer time and the Runner's interval.
     * @param Job $job Claimed execution; stale owners cannot overwrite another attempt's heartbeat.
     */
    public function job(Job $job): void {
        $key = $job->runnerId() . ':' . $job->id();
        $now = time();
        if ($now < (self::$nextJobHeartbeatAt[$key] ?? 0)) {
            return;
        }
        // Set the next attempt before writing, including when persistence fails.
        self::$nextJobHeartbeatAt[$key] = $now + RunnerActivity::heartbeatIntervalSeconds();
        global $wpdb;
        $written = $wpdb->query($wpdb->prepare(
                        "INSERT INTO %i (component_key, manager_id, runner_id, job_id, heartbeat_at)
             SELECT CONCAT('job:', j.id), r.manager_id, r.id, j.id, UTC_TIMESTAMP()
             FROM %i j JOIN %i r ON r.id = j.runner_id
             WHERE j.id = %d AND j.runner_id = %s AND j.status = %d AND r.status = 'active'
             ON DUPLICATE KEY UPDATE manager_id = VALUES(manager_id), runner_id = VALUES(runner_id),
                 heartbeat_at = VALUES(heartbeat_at)",
                        WpJobQueueTables::heartbeat(), WpJobQueueTables::job(), WpJobQueueTables::runner(),
                        $job->id(), $job->runnerId(), JobStatus::IN_PROGRESS->code()));
        $this->reportWrite('Job', (string) $job->id(), $written);
    }

    /**
     * @param string $runnerId Runner identity whose own and Job activity establish health.
     * @return int|null Age of latest Runner or Job activity.
     */
    public function runnerAge(string $runnerId): ?int {
        global $wpdb;
        $age = $wpdb->get_var($wpdb->prepare(
                        'SELECT TIMESTAMPDIFF(SECOND, heartbeat_at, UTC_TIMESTAMP()) FROM %i
             WHERE runner_id = %s ORDER BY heartbeat_at DESC LIMIT 1',
                        WpJobQueueTables::heartbeat(), $runnerId));
        $this->checkDatabase();
        return $age === null ? null : max(0, (int) $age);
    }

    /**
     * @param string $key Stable component key.
     * @return void Remove only this component's row.
     */
    public function remove(string $key): void {
        global $wpdb;
        $wpdb->delete(WpJobQueueTables::heartbeat(), ['component_key' => $key], ['%s']);
        $this->checkDatabase();
    }

    /**
     * @param Job $job Finished attempt; never remove another Runner's current Job heartbeat.
     */
    public function removeJob(Job $job): void {
        global $wpdb;
        $wpdb->delete(WpJobQueueTables::heartbeat(), ['component_key' => 'job:' . $job->id(), 'runner_id' => $job->runnerId()], ['%s', '%s']);
        $this->checkDatabase();
        unset(self::$nextJobHeartbeatAt[$job->runnerId() . ':' . $job->id()]);
    }

    /**
     * Remove heartbeat rows for components that finished or whose execution ownership changed.
     */
    public function cleanup(): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
                        "DELETE h FROM %i h
                 LEFT JOIN %i m ON m.id = h.manager_id
                 LEFT JOIN %i r ON r.id = h.runner_id
                 LEFT JOIN %i j ON j.id = h.job_id AND j.runner_id = h.runner_id
                 WHERE (h.job_id IS NOT NULL AND (j.id IS NULL OR j.status <> %d))
                    OR (h.job_id IS NULL AND h.runner_id IS NOT NULL AND (r.id IS NULL OR r.status <> 'active'))
                    OR (h.runner_id IS NULL AND (m.id IS NULL OR m.status <> 'active'))",
                        WpJobQueueTables::heartbeat(), WpJobQueueTables::manager(), WpJobQueueTables::runner(),
                        WpJobQueueTables::job(), JobStatus::IN_PROGRESS->code()));
        $this->checkDatabase();
    }

    /**
     * Report one actual heartbeat statement without additional database reads.
     * Zero affected rows is successful SQL execution, not a failed write.
     *
     * @param string $component Manager, Runner or Job.
     * @param string $id Component identity.
     * @param int|false $written SQL affected rows, or false on failure.
     * @throws \RuntimeException When the database statement failed.
     */
    private function reportWrite(string $component, string $id, int|false $written): void {
        global $wpdb;
        $success = $written !== false && $wpdb->last_error === '';
        $message = $component . ' heartbeat: id=' . $id . ', result=' . ($success ? 'true' : 'false');
        if (!$success) {
            Debug::error($message . ', error=' . ($wpdb->last_error ?: 'SQL statement failed'), __METHOD__);
            throw new \RuntimeException('Heartbeat database error: ' . esc_html($wpdb->last_error ?: 'SQL statement failed'));
        }
        Debug::info($message, __METHOD__);
    }

    /**
     * @throws \RuntimeException When heartbeat storage is unavailable.
     */
    private function checkDatabase(): void {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Heartbeat database error: ' . esc_html($wpdb->last_error));
        }
    }
}
