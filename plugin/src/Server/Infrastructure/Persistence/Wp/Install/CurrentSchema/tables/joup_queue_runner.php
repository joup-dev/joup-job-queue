<?php

/**
 * Joup Queue
 *
 * Create runner registrations; manager_id intentionally survives a missing manager for orphan recovery.
 *
 * File: joup_queue_runner.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

/**
 * Create runner registrations; manager_id intentionally survives a missing manager for orphan recovery.
 * @return void
 */
function joup_queue_runner(): void {
    Debug::trace('Entering', __METHOD__);
    try {
        global $wpdb;
        $tableRunner = WpJobQueueTables::runner();
        $charset = $wpdb->get_charset_collate();
        \dbDelta("CREATE TABLE {$tableRunner} (
        id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        manager_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        queue_name VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        claim_deadline DOUBLE DEFAULT NULL,
        poll_interval_ms INT UNSIGNED NOT NULL,
        heartbeat_interval_seconds INT UNSIGNED NOT NULL,
        started_at DATETIME DEFAULT NULL,
        runner_state VARCHAR(32) NOT NULL,
        runner_result JSON DEFAULT NULL,
        execution_context VARCHAR(16) NOT NULL DEFAULT 'system_cron',
        execution_mode VARCHAR(16) NOT NULL DEFAULT 'multi_process',
        status VARCHAR(16) NOT NULL DEFAULT 'active',
        completed_at DATETIME DEFAULT NULL,
        error_message TEXT DEFAULT NULL,
        process_pid BIGINT UNSIGNED DEFAULT NULL,
        host_id CHAR(64) DEFAULT NULL,
        process_start_id VARCHAR(255) DEFAULT NULL,
        created_at DATETIME NOT NULL,
        job_timeout INT UNSIGNED NOT NULL DEFAULT 900,
        PRIMARY KEY  (id),
        KEY idx_runner_manager (manager_id),
        KEY idx_runner_host (host_id),
        KEY idx_runner_active (execution_context, status),
        KEY idx_runner_history (status, completed_at)
    ) ENGINE=InnoDB {$charset};");
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Could not install queue runner registrations: ' . $wpdb->last_error);
        }
    } finally {
        Debug::trace('Exiting', __METHOD__);
    }
}
