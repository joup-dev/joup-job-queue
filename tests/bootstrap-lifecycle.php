<?php

/**
 * Joup Queue
 *
 * Observe lifecycle installation without touching a WordPress database.
 *
 * File: bootstrap-lifecycle.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

namespace {
    // Match production: startup diagnostics load before the Composer autoloader.
    require dirname(__DIR__) . '/plugin/src/Shared/Debug.php';
    require dirname(__DIR__) . '/plugin/vendor/autoload.php';
}

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install {
    /**
     * Observe lifecycle installation without touching a WordPress database.
     */
    final class JobQueueInstaller {
        public static array $calls = [];
        public static function install(bool $force = false): void { self::$calls[] = $force; }
    }
}

namespace {
    require __DIR__ . '/fixtures/wordpress.php';
    if (($argv[1] ?? '') === 'runner') {
        define('WP_CLI', true);
        class WP_CLI { public static function add_command($name, $handler): void {} }
    }
    function wp_get_scheduled_event($hook) { return false; }
    function wp_schedule_event($time, $schedule, $hook, $args = [], $wpError = false) { $GLOBALS['scheduled_hooks'][] = $hook; return true; }
    function wp_next_scheduled($hook) { return false; }
    function wp_clear_scheduled_hook($hook, $args = [], $wpError = false) { $GLOBALS['cleared_hooks'][] = $hook; return 1; }
    function is_wp_error($value) { return false; }

    use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;
    use JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter;

    function check(bool $ok, string $message): void {
        if (!$ok) { throw new RuntimeException($message); }
        echo 'PASS: ' . $message . PHP_EOL;
    }

    require_once dirname(__DIR__) . '/plugin/joup-job-queue.php';
    check(JobQueueInstaller::$calls === [false],
            'Plugin initialization checks schema for both ordinary and runner processes');
    check(isset($GLOBALS['client_hooks']['admin_menu'], $GLOBALS['client_hooks']['cron_schedules'],
            $GLOBALS['client_hooks']['init'], $GLOBALS['client_hooks'][JobQueueWpCronAdapter::HOOK]),
            'Server wiring registers settings and scheduling adapters');
    $GLOBALS['scheduled_hooks'] = [];
    $GLOBALS['cleared_hooks'] = [];
    ($GLOBALS['client_activation']['joup-job-queue.php'])();
    check(JobQueueInstaller::$calls === [false, true] && $GLOBALS['scheduled_hooks'] === [],
            'Activation forces the baseline without scheduling disabled-by-default WP-Cron');
    \JOUP\Queue\Server\Application\Settings\JobQueueServerSettings::configure(
            \JOUP\Queue\Server\Application\Settings\JobQueueServerSettings::fromArray([
                'wp_cron_enabled' => true,
            ])
    );
    JobQueueWpCronAdapter::schedule();
    check($GLOBALS['scheduled_hooks'] === [JobQueueWpCronAdapter::HOOK], 'Explicitly enabled WP-Cron schedules the recurring event');
    ($GLOBALS['client_deactivation']['joup-job-queue.php'])();
    check($GLOBALS['cleared_hooks'] === [JobQueueWpCronAdapter::HOOK], 'Deactivation removes the scheduled event without deleting queued data');

}
