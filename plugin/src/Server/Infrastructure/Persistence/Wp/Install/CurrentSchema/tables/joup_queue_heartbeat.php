<?php

/**
 * Joup Queue
 *
 * Heartbeat schema.
 *
 * File: joup_queue_heartbeat.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables;

use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

/**
 * Create one current heartbeat per component, with indexed descendant activity lookups.
 */
function joup_queue_heartbeat(): void {
    global $wpdb;
    $tableHeartbeat = WpJobQueueTables::heartbeat();
    $charset = $wpdb->get_charset_collate();
    \dbDelta("CREATE TABLE {$tableHeartbeat} (
        component_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        manager_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        runner_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
        job_id BIGINT UNSIGNED DEFAULT NULL,
        heartbeat_at DATETIME NOT NULL,
        PRIMARY KEY  (component_key),
        KEY idx_heartbeat_manager (manager_id, heartbeat_at),
        KEY idx_heartbeat_runner (runner_id, heartbeat_at),
        KEY idx_heartbeat_job (job_id, heartbeat_at),
        KEY idx_heartbeat_manager_runner (manager_id, runner_id, heartbeat_at),
        KEY idx_heartbeat_manager_runner_job (manager_id, runner_id, job_id, heartbeat_at)
    ) ENGINE=InnoDB {$charset};");
    if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Could not install heartbeat storage: ' . \esc_html($wpdb->last_error));
    }
}
