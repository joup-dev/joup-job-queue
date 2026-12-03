<?php

/**
 * Joup Queue
 *
 * Explicit WordPress database diagnostics, separate from the shared logger.
 *
 * File: WpEnvironment.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support;

use JOUP\Queue\Shared\Debug;

/**
 * Explicit WordPress database diagnostics, separate from the shared logger.
 */
final class WpEnvironment {

    /**
     * @return array<string,mixed> Database environment or an unavailable indication.
     */
    public static function dbInfo(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if (!isset($wpdb) || !\is_object($wpdb) || !\method_exists($wpdb, 'get_var')) {
                return ['error' => 'wpdb not available'];
            }
            $version = null;
            try {
                // Explicit diagnostics report the connected server directly rather than a cached environment.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $version = $wpdb->get_var('SELECT VERSION()');
            } catch (\Throwable $error) {
                Debug::exception($error, __METHOD__);
            }
            return [
                'db_server' => $version,
                'db_name' => $wpdb->dbname ?? null,
                'db_host' => $wpdb->dbhost ?? null,
                'db_user' => $wpdb->dbuser ?? null,
                'db_charset' => $wpdb->charset ?? null,
                'db_collate' => $wpdb->collate ?? null,
            ];
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return void Log the PHP and WordPress database environment on explicit request.
     */
    public static function dumpEnv(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            Debug::dumpEnv();
            $json = \json_encode(self::dbInfo(), JSON_PARTIAL_OUTPUT_ON_ERROR);
            Debug::info('ENV DB: ' . ($json !== false ? $json : '[json_encode failed]'));
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
