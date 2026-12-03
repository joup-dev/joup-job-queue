<?php

/**
 * Joup Queue
 *
 * Create or update the Job table and its claim, expiry and ownership indexes.
 *
 * File: joup_queue_job.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

// Schema installation must inspect and modify the actual custom table; cached metadata could hide required changes.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Create or update the queue job table.
 *
 * @return void
 */
function joup_queue_job(): void {
    Debug::trace('Entering', __METHOD__);
    try {
        global $wpdb;

        $tableJob = WpJobQueueTables::job();
        $charset = $wpdb->get_charset_collate();
        // Store canonical lowercase ASCII names using exact comparisons.

        $sql = "
        CREATE TABLE {$tableJob} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_token CHAR(64) NOT NULL,
            runner_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            type VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            data JSON NOT NULL,
            result JSON DEFAULT NULL,
            status TINYINT UNSIGNED NOT NULL,
            owner_user_id BIGINT UNSIGNED NOT NULL,
            owner_email VARCHAR(320) NOT NULL,
            total_items INT UNSIGNED NOT NULL DEFAULT 0,
            successful_items INT UNSIGNED NOT NULL DEFAULT 0,
            failed_items INT UNSIGNED NOT NULL DEFAULT 0,
            job_timeout INT UNSIGNED DEFAULT NULL,
            retry_count INT UNSIGNED NOT NULL DEFAULT 0,
            retry_limit INT UNSIGNED NOT NULL DEFAULT 3,
            error_message TEXT,
            created_at DATETIME NOT NULL,
            scheduled_at DATETIME DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            started_at DATETIME DEFAULT NULL,
            completed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_job_token (job_token),
            KEY idx_job_queue (status, created_at),
            KEY idx_job_type_status_created (type, status, created_at, id),
            KEY idx_job_type_status_scheduled (type, status, scheduled_at, created_at, id),
            KEY idx_job_expiration (expires_at, status),
            KEY idx_job_runner (runner_id, status),
            KEY idx_job_owner (owner_user_id)
        ) ENGINE=InnoDB {$charset};
    ";

        \dbDelta($sql);

        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Failed creating job queue table: ' . $wpdb->last_error);
        }

        $engine = $wpdb->get_var($wpdb->prepare(
                        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                        $tableJob
                ));

        if (\strtoupper((string) $engine) !== 'INNODB') {
            throw new \RuntimeException('The job queue table requires the InnoDB storage engine.');
        }
    } finally {
        Debug::trace('Exiting', __METHOD__);
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
