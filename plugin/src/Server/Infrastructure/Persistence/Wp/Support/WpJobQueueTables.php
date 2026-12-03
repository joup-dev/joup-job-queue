<?php

/**
 * Joup Queue
 *
 * Resolve JobQueue-owned table names using the current WordPress site prefix.
 *
 * File: WpJobQueueTables.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support;

use JOUP\Queue\Shared\Debug;

/**
 * Resolve JobQueue-owned table names using the current WordPress site prefix.
 */
final class WpJobQueueTables {

    /**
     * Return the job storage table.
     *
     * @return string Site-prefixed table name.
     */
    public static function job(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;

            return $wpdb->prefix . 'joup_queue_job';
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string One Manager registration per invocation, owning all its Runners.
     */
    public static function manager(): string {
        global $wpdb;
        return $wpdb->prefix . 'joup_queue_manager';
    }

    /**
     * @return string Runner assignments, process identities, activity and results.
     */
    public static function runner(): string {
        global $wpdb;
        return $wpdb->prefix . 'joup_queue_runner';
    }

    /**
     * @return string Current component heartbeats and their execution hierarchy.
     */
    public static function heartbeat(): string {
        global $wpdb;
        return $wpdb->prefix . 'joup_queue_heartbeat';
    }
}
