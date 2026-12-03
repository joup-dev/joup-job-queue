<?php

/**
 * Joup Queue
 *
 * Create the current manager registration table.
 *
 * File: joup_queue_manager.php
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
 * Create the current manager registration table.
 * @return void
 */
function joup_queue_manager(): void {
    Debug::trace('Entering', __METHOD__);
    try {
        global $wpdb;
        $tableManager = WpJobQueueTables::manager();
        $charset = $wpdb->get_charset_collate();
        \dbDelta("CREATE TABLE {$tableManager} (
        id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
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
        KEY idx_manager_host (host_id),
        KEY idx_manager_active (execution_context, status),
        KEY idx_manager_history (status, completed_at)
    ) ENGINE=InnoDB {$charset};");
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Could not install queue manager registrations: ' . $wpdb->last_error);
        }
    } finally {
        Debug::trace('Exiting', __METHOD__);
    }
}
