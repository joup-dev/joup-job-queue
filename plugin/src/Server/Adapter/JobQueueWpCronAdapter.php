<?php

/**
 * Joup Queue
 *
 * WordPress scheduling trigger; job execution and ownership use the same application services as CLI.
 *
 * File: JobQueueWpCronAdapter.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Adapter;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\JobQueueManager;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Application\Service\RunnerActivity;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository;

/**
 * WordPress scheduling trigger; job execution and ownership use the same application services as CLI.
 */
final class JobQueueWpCronAdapter {

    // Keep stored cron identifiers stable so existing scheduled events reach the renamed plugin.
    public const HOOK = 'amsas_jobqueue_run';
    private const SCHEDULE = 'amsas_jobqueue_minute';

    private static bool $registered = false;

    /**
     * @return void Register once; scheduling also repairs missing events after plugin upgrades.
     */
    public static function register(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            if (self::$registered) {
                return;
            }
            self::$registered = true;
            \add_filter('cron_schedules', [self::class, 'schedules']);
            \add_action('init', [self::class, 'schedule']);
            \add_action(self::HOOK, [self::class, 'run']);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<string,array<string,mixed>> $schedules Existing WordPress schedules.
     * @return array<string,array<string,mixed>>
     */
    public static function schedules(array $schedules): array {
        Debug::trace('Entering', __METHOD__);
        try {
            $schedules[self::SCHEDULE] = ['interval' => JobQueueServerSettings::current()->getInt('wp_cron_interval'), 'display' => 'Joup JobQueue configured interval'];
            return $schedules;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return bool Whether the configured recurring event is reconciled successfully.
     */
    public static function schedule(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            if (!self::enabled()) {
                return \wp_next_scheduled(self::HOOK) === false || self::unschedule();
            }
            $interval = JobQueueServerSettings::current()->getInt('wp_cron_interval');
            $event = \wp_get_scheduled_event(self::HOOK);
            if ($event !== false && ($event->interval !== $interval || $event->schedule !== self::SCHEDULE)) {
                if (!self::unschedule()) {
                    return false;
                }
            }
            if (\wp_next_scheduled(self::HOOK) === false) {
                $result = \wp_schedule_event(\time() + $interval, self::SCHEDULE, self::HOOK, [], true);
                if (\is_wp_error($result) || $result === false) {
                    Debug::fatal('Could not schedule WP-Cron: ' . (\is_wp_error($result) ? $result->get_error_message() : 'unknown scheduling error'));
                    return false;
                }
            }
            return true;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return bool Whether this plugin's recurring event was removed successfully.
     */
    public static function unschedule(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            $result = \wp_clear_scheduled_hook(self::HOOK, [], true);
            if (\is_wp_error($result) || $result === false) {
                Debug::fatal('Could not clear WP-Cron: ' . (\is_wp_error($result) ? $result->get_error_message() : 'unknown scheduling error'));
                return false;
            }
            return true;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Run inline in the WordPress cron request.
     * WP-Cron intentionally supports only Single-Process execution; use System Cron for Pro Multi-Process.
     * @return void Exceptions are logged so other scheduled events can still execute.
     */
    public static function run(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            if (RunnerActivity::current() !== null) {
                return;
            }
            try {
                $settings = (new JobQueueSettings())->get();
                if (!$settings->getBool('wp_cron_enabled')) {
                    return;
                }
                $result = JobQueueManager::create(JobQueueManager::WP_CRON,
                                new WpProcessRegistrationRepository(), new WpJobRepository(), JobWorkerCatalog::instance(),
                                settings: $settings)->run($settings);
                foreach ($result['errors'] as $error) {
                    Debug::fatal('WP-Cron runner startup failed: ' . $error);
                }
            } catch (\Throwable $error) {
                Debug::fatal('WP-Cron failed: ' . $error->getMessage());
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return bool This switch does not inspect DISABLE_WP_CRON, which external HTTP triggers may intentionally use.
     */
    private static function enabled(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            return JobQueueServerSettings::current()->getBool('wp_cron_enabled');
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
