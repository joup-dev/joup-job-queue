<?php

/**
 * Joup Queue
 *
 * File: joup-job-queue.php
 * Copyright John Upchurch
 *
 * Plugin Name: Joup JobQueue
 * Description: Database-backed background job queue for WordPress plugins.
 * Version: 27.0.1
 * Author: Joup
 * Author URI: https://joup.dev/
 * Requires at least: 6.2
 * Plugin Slug: joup-job-queue
 * Text Domain: joup-job-queue
 * Requires PHP: 8.1
 * License: MIT
 * License URI: https://opensource.org/license/mit
 */

declare(strict_types=1);

// Keep the version readable by tooling before requiring WordPress.
if (!\defined('JOUP_QUEUE_PLUGIN_VERSION')) {
    \define('JOUP_QUEUE_PLUGIN_VERSION', '27.0.1');
}

if (!\defined('ABSPATH')) {
    exit;
}

if (!\defined('JOUP_QUEUE_PLUGIN_FILE')) {
    \define('JOUP_QUEUE_PLUGIN_FILE', __FILE__);
}

if (!\defined('JOUP_QUEUE_PLUGIN_DIR')) {
    \define('JOUP_QUEUE_PLUGIN_DIR', __DIR__ . \DIRECTORY_SEPARATOR);
}

if (!\defined('JOUP_QUEUE_DEBUG_LOG_LEVEL')) {
    \define(
            'JOUP_QUEUE_DEBUG_LOG_LEVEL',
            (int) (\getenv('JOUP_QUEUE_DEBUG_LOG_LEVEL') ?: 0)
    );
}

if (!\defined('JOUP_QUEUE_FORCE_SCHEMA_UPDATE')) {
    \define(
            'JOUP_QUEUE_FORCE_SCHEMA_UPDATE',
            \filter_var(
                    \getenv('JOUP_QUEUE_FORCE_SCHEMA_UPDATE') ?: false,
                    \FILTER_VALIDATE_BOOLEAN
            )
    );
}

if (\version_compare(\PHP_VERSION, '8.1.0', '<')) {
    \add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>Joup JobQueue requires PHP 8.1 or newer.</p></div>';
    });

    return;
}

// Bootstrap diagnostics must remain available even when Composer cannot load.
require_once JOUP_QUEUE_PLUGIN_DIR . 'src/Shared/Debug.php';
\JOUP\Queue\Shared\Debug::setPrefix('[Joup][Queue]');

/**
 * Bootstrap dependencies, settings, and logging policy in a local scope.
 * The immediately invoked closure prevents temporary startup variables from leaking into WordPress globals.
 * Schema installation and adapter wiring run after bootstrap, as in the AMSAS plugin.
 */
(static function (): void {
    try {
        if (!\defined('JOUP_QUEUE_PLATFORM')) {
            \define('JOUP_QUEUE_PLATFORM', 'wp');
        }
        $autoload = JOUP_QUEUE_PLUGIN_DIR . 'vendor/autoload.php';
        if (!\is_file($autoload)) {
            throw new \RuntimeException('Joup JobQueue Composer autoloader is missing.');
        }
        require_once $autoload;

        // Load per-site settings before publishing APIs or constructing runtime consumers.
        $settings = (new \JOUP\Queue\Server\Application\Settings\JobQueueSettings())->get();
        \JOUP\Queue\Shared\Debug::setLogFile($settings->getString('log_file') ?: null);
        \JOUP\Queue\Server\Application\Settings\JobQueueServerSettings::configure($settings);
        // WordPress chooses the effective logging policy; the shared logger only receives a level.
        $logLevel = $settings->getInt('log_level');
        \JOUP\Queue\Shared\Debug::setLogLevel(
                \defined('WP_DEBUG') && WP_DEBUG ? $logLevel : \min($logLevel, \JOUP\Queue\Shared\Debug::LEVEL_ERROR)
        );
    } catch (\Throwable $error) {
        \JOUP\Queue\Shared\Debug::fatal('Bootstrap failed: ' . $error->getMessage()
                . ' | ' . $error->getFile() . ':' . $error->getLine()
                . \PHP_EOL . $error->getTraceAsString());
        throw $error;
    }

    if (\defined('WP_DEBUG') && \WP_DEBUG) {
        $pluginData = \get_file_data(
                JOUP_QUEUE_PLUGIN_FILE,
                ['Version' => 'Version'],
                'plugin'
        );
        $headerVersion = \trim($pluginData['Version']);

        if ($headerVersion !== JOUP_QUEUE_PLUGIN_VERSION) {
            throw new \RuntimeException(\sprintf(
                    'Joup JobQueue version mismatch: plugin header is %s, but JOUP_QUEUE_PLUGIN_VERSION is %s.',
                    \esc_html($headerVersion !== '' ? $headerVersion : '(missing)'),
                    \esc_html(JOUP_QUEUE_PLUGIN_VERSION)
            ));
        }
    }
})();

\register_activation_hook(
        JOUP_QUEUE_PLUGIN_FILE,
        static function (): void {
            \JOUP\Queue\Shared\Debug::trace('Entering', __METHOD__);
            try {
                \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller::install(true);
                \JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter::register();
                \JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter::schedule();
            } finally {
                \JOUP\Queue\Shared\Debug::trace('Exiting', __METHOD__);
            }
        }
);

\register_deactivation_hook(
        JOUP_QUEUE_PLUGIN_FILE,
        static function (): void {
            \JOUP\Queue\Shared\Debug::trace('Entering', __METHOD__);
            try {
                // Remove the recurring trigger; queued records remain available to system cron.
                \JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter::unschedule();
            } finally {
                \JOUP\Queue\Shared\Debug::trace('Exiting', __METHOD__);
            }
        }
);

/** Initialize schema and adapters for this process, whether server, runner, or web request. */
\JOUP\Queue\Shared\Debug::info('Joup JobQueue plugin starting...', __FUNCTION__);
\JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller::install(
        JOUP_QUEUE_FORCE_SCHEMA_UPDATE
);
\JOUP\Queue\Server\Bootstrap\Wiring::register();
\JOUP\Queue\Shared\Debug::info('Joup JobQueue plugin running...', __FUNCTION__);
