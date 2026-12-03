<?php

/**
 * Joup Queue
 *
 * Apply the complete current schema under the installer lock.
 *
 * File: JobQueueInstaller.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install;

use JOUP\Queue\Shared\Debug;

/**
 * Apply CurrentSchema for missing, changed or explicitly forced installations.
 * Matching versions skip schema work. No historical data transformations run.
 * Save the version only after installation succeeds and release the lock in finally.
 */
final class JobQueueInstaller {

    private const CURRENT_SCHEMA_VERSION_OPT = 'amsas_job_queue_schema_version';
    private const INSTALL_LOCK = 'JOUP_QUEUE_INSTALL';

    /**
     * apply current schema while install holds JOUP_QUEUE_INSTALL.
     *
     * @return void
     */
    private static function applyCurrentSchema(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            Debug::info(sprintf('[Joup][Queue][%s] applying current schema.', __METHOD__));
            require_once __DIR__ . '/CurrentSchema/install.php';
            CurrentSchema\install();
            Debug::info(sprintf('[Joup][Queue][%s] Schema version updated to %s', __METHOD__, \JOUP_QUEUE_PLUGIN_VERSION));
            update_option(self::CURRENT_SCHEMA_VERSION_OPT, \JOUP_QUEUE_PLUGIN_VERSION, false);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Apply the current baseline when the saved version differs or installation is forced.
     *
     * @param bool $forceUpdate Force update.
     * @return void
     */
    public static function install(bool $forceUpdate = false): void {
        Debug::trace('Entering', __METHOD__);
        try {
            $currentSchemaVersion = \JOUP_QUEUE_PLUGIN_VERSION;
            $installedSchemaVersion = get_option(self::CURRENT_SCHEMA_VERSION_OPT, null);

            Debug::info(sprintf('[Joup][Queue][%s] Upgrading database.', __METHOD__));
            Debug::info(sprintf(
                            '[Joup][Queue][%s] Installed Schema version = %s',
                            __METHOD__,
                            $installedSchemaVersion === null ? 'not installed' : (string) $installedSchemaVersion
                    ));
            Debug::info(sprintf('[Joup][Queue][%s] Required Schema version  = %s', __METHOD__, $currentSchemaVersion));

            if (!defined('JOUP_QUEUE_FORCE_SCHEMA_UPDATE')) {
                define('JOUP_QUEUE_FORCE_SCHEMA_UPDATE', false);
            }
            Debug::info(sprintf('[Joup][Queue][%s] JOUP_QUEUE_FORCE_SCHEMA_UPDATE = %s', __METHOD__, JOUP_QUEUE_FORCE_SCHEMA_UPDATE ? 'true' : 'false'));

            $forceCurrentSchema = JOUP_QUEUE_FORCE_SCHEMA_UPDATE || $forceUpdate;

            // Matching versions need no installation unless an update is forced.
            if (!$forceCurrentSchema && $installedSchemaVersion !== null) {
                if (version_compare($installedSchemaVersion, $currentSchemaVersion, '==')) {
                    Debug::info(sprintf('[Joup][Queue][%s] Schema up to date; no changes applied.', __METHOD__));
                    return;
                }
            }

            /*
             * If we are here, the schema is missing, the versions differ, or an update is forced.
             * Regardless of why we are here, we must update the schema.
             */
            global $wpdb;
            // Database advisory locks are connection state and must execute directly, never through a cache.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 30)', self::INSTALL_LOCK));
            if ($wpdb->last_error !== '' || (string) $locked !== '1') {
                throw new \RuntimeException('Could not acquire ' . self::INSTALL_LOCK . ': '
                                . ($wpdb->last_error ?: 'timed out or unavailable'));
            }
            try {
                // Another request may have installed while we waited. Clear both direct
                // option entries and aggregate caches before re-reading the version.
                wp_cache_delete(self::CURRENT_SCHEMA_VERSION_OPT, 'options');
                wp_cache_delete('notoptions', 'options');
                wp_cache_delete('alloptions', 'options');
                $installedSchemaVersion = get_option(self::CURRENT_SCHEMA_VERSION_OPT, null);

                if ($forceCurrentSchema || $installedSchemaVersion === null || version_compare((string) $installedSchemaVersion, $currentSchemaVersion, '!=')) {
                    self::applyCurrentSchema();
                }
            } finally {
                // Database advisory locks are connection state and must execute directly, never through a cache.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::INSTALL_LOCK));
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
