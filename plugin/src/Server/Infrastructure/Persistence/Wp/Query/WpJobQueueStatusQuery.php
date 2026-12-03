<?php

/**
 * Joup Queue
 *
 * Retrieve live queue metadata through WordPress database access.
 *
 * File: WpJobQueueStatusQuery.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Query;

use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;
use JOUP\Queue\Server\Application\Query\JobQueueStatusQuery;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;

// Monitoring reads live cross-process state; payloads are excluded and caching would obscure progress.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Bounded metadata reads for the administrator's live status page.
 */
final class WpJobQueueStatusQuery implements JobQueueStatusQuery {

    /**
     * @inheritDoc
     */
    public function getStatus(): JobQueueStatusDto {
        global $wpdb;
        // Capture failures for the adapter to report; raw wpdb HTML would corrupt AJAX JSON.
        $previous = $wpdb->suppress_errors(true);
        try {
            $totals = $wpdb->get_results($wpdb->prepare(
                            'SELECT status, COUNT(*) AS job_count,
                        SUM(status = %d AND scheduled_at > UTC_TIMESTAMP()) AS scheduled_count
                     FROM %i GROUP BY status', JobStatus::PENDING->code(), WpJobQueueTables::job()
                    ), ARRAY_A);
            $this->checkDatabase();
            $counts = ['pending' => 0, 'scheduled' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0, 'expired' => 0];
            foreach ($totals as $row) {
                $key = match ((int) $row['status']) {
                    JobStatus::PENDING->value => 'pending', JobStatus::IN_PROGRESS->value => 'running',
                    JobStatus::COMPLETED->value => 'completed', JobStatus::FAILED->value => 'failed',
                    JobStatus::EXPIRED->value => 'expired', default => null,
                };
                if ($key !== null) {
                    $counts[$key] = (int) $row['job_count'];
                }
                if ($key === 'pending') {
                    $counts['scheduled'] = (int) $row['scheduled_count'];
                    $counts['pending'] -= $counts['scheduled'];
                }
            }
            $jobs = $wpdb->get_results($wpdb->prepare(
                            'SELECT id, type, runner_id, status, total_items, successful_items, failed_items,
                        created_at, scheduled_at, started_at, completed_at, (SELECT h.heartbeat_at FROM %i h WHERE h.job_id = j.id ORDER BY h.heartbeat_at DESC LIMIT 1) AS heartbeat_at,
                        LEFT(error_message, 2000) AS error_message,
                        (scheduled_at > UTC_TIMESTAMP()) AS is_scheduled
                     FROM %i j ORDER BY id DESC LIMIT 50', WpJobQueueTables::heartbeat(), WpJobQueueTables::job()
                    ), ARRAY_A);
            $this->checkDatabase();
            $retention = JobQueueServerSettings::current()->getInt('history_retention_hours');
            $managers = $wpdb->get_results($wpdb->prepare(
                            "SELECT m.id, m.process_pid, m.created_at,
                        COALESCE((SELECT heartbeat_at FROM %i h WHERE h.manager_id = m.id
                            ORDER BY heartbeat_at DESC LIMIT 1), m.completed_at, m.created_at) AS heartbeat_at,
                        m.execution_context, m.execution_mode, m.status, m.completed_at, LEFT(m.error_message, 2000) AS error_message,
                        (m.status = 'active' AND COALESCE((SELECT heartbeat_at FROM %i h WHERE h.manager_id = m.id
                            ORDER BY heartbeat_at DESC LIMIT 1), m.created_at)
                            <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL m.job_timeout SECOND)) AS is_stale
                     FROM %i m WHERE m.status = 'active' OR m.completed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)
                     ORDER BY (m.status = 'active') DESC, m.created_at DESC, m.id DESC LIMIT 100",
                            WpJobQueueTables::heartbeat(), WpJobQueueTables::heartbeat(), WpJobQueueTables::manager(), $retention
                    ), ARRAY_A);
            $this->checkDatabase();
            $runners = $wpdb->get_results($wpdb->prepare(
                            "SELECT r.id, r.manager_id, r.queue_name, r.process_pid, r.runner_state, r.created_at,
                        COALESCE((SELECT heartbeat_at FROM %i h WHERE h.runner_id = r.id
                            ORDER BY heartbeat_at DESC LIMIT 1), r.completed_at, r.created_at) AS heartbeat_at,
                        r.execution_context, r.execution_mode, r.status, r.started_at, r.completed_at,
                        (r.execution_context = 'wp_cron') AS is_wp_cron,
                        (r.status = 'active' AND r.execution_mode = 'multi_process'
                            AND COALESCE((SELECT heartbeat_at FROM %i h WHERE h.runner_id = r.id
                                ORDER BY heartbeat_at DESC LIMIT 1), r.created_at)
                                <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL r.job_timeout SECOND)) AS is_stale,
                        LEFT(COALESCE(r.error_message, CASE WHEN JSON_TYPE(JSON_EXTRACT(r.runner_result, '$.error_message')) = 'STRING'
                            THEN JSON_UNQUOTE(JSON_EXTRACT(r.runner_result, '$.error_message')) ELSE NULL END), 2000) AS error_message
                     FROM %i r WHERE r.status = 'active' OR r.completed_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)
                     ORDER BY (r.status = 'active') DESC, r.created_at DESC, r.id DESC LIMIT 100",
                            WpJobQueueTables::heartbeat(), WpJobQueueTables::heartbeat(), WpJobQueueTables::runner(), $retention
                    ), ARRAY_A);
            $this->checkDatabase();
            $timezone = \wp_timezone();
            foreach ([&$jobs, &$managers, &$runners] as &$rows) {
                foreach ($rows as &$row) {
                    foreach (['created_at', 'scheduled_at', 'started_at', 'completed_at', 'heartbeat_at'] as $column) {
                        if (!empty($row[$column])) {
                            $row[$column] = (new \DateTimeImmutable($row[$column], new \DateTimeZone('UTC')))
                                            ->setTimezone($timezone)->format('Y-m-d H:i:s');
                        }
                    }
                }
                unset($row);
            }
            unset($rows);
            return new JobQueueStatusDto($counts, $jobs, $managers, $runners,
                    (new \DateTimeImmutable('now', $timezone))->format('Y-m-d H:i:s'));
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    /**
     * @return void
     * @throws \RuntimeException When a live status query fails.
     */
    private function checkDatabase(): void {
        global $wpdb;
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Could not load Joup JobQueue status: ' . \esc_html($wpdb->last_error));
        }
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
