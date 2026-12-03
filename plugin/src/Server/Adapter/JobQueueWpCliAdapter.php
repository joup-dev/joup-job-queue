<?php

/**
 * Joup Queue
 *
 * Registers the JobQueue plugin adapters with WordPress and WP-CLI.
 *
 * File: JobQueueWpCliAdapter.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Adapter;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Server\JobQueueServer;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository;
use JOUP\Queue\Server\Infrastructure\Process\Php\PhpProcessControl;
use JOUP\Queue\Server\Infrastructure\Process\Wp\WpCliProcessLauncher;

/**
 * Registers the JobQueue plugin adapters with WordPress and WP-CLI.
 */
final class JobQueueWpCliAdapter {

    /**
     * Register.
     *
     * @return void
     */
    public static function register(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            if (\defined('WP_CLI') && \WP_CLI) {
                \WP_CLI::add_command(
                        'joup queue run',
                        new self()
                );
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Process jobs for a duration, finishing any job claimed before the deadline.
     *
     * ## OPTIONS
     *
     * [--runtime=<seconds>]
     * : Assigned Runtime before Runtime Buffer is subtracted. Defaults to the saved Runtime.
     *
     * [--queue=<name>]
     * : Process only this registered Queue. Defaults to all registered Queues.
     *
     * [--processes=<number>]
     * : Runners per queue. Defaults to one, or the saved setting.
     *
     * [--parents=<number>]
     * : Maximum Concurrent Managers for the selected trigger. Defaults to the saved limit.
     *
     * [--mode=<mode>]
     * : manager (default) supervises queues; runner processes its assigned registration.
     *
     * [--runner-id=<id>]
     * : Required in runner mode. Assigned by the manager; queue/settings are loaded from its record.
     *
     * [--trigger=<trigger>]
     * : system_cron (default) or wp_cron. Selects the saved policy for the manager.
     *
     * ## EXAMPLES
     *
     * wp joup queue run --runtime=60
     * wp joup queue run --processes=3
     * wp joup queue run --queue=jobqueue_keepalive --runtime=60
     *
     * @param array<int,string> $args Positional arguments (none accepted).
     * @param array<string,mixed> $assocArgs CLI settings.
     * @return void
     */
    public function __invoke(array $args, array $assocArgs): void {
        Debug::trace('Entering', __METHOD__);
        try {
            $settings = $this->getSettings($args, $assocArgs);
            $context = $settings->getString('trigger');
            $records = new WpProcessRegistrationRepository();
            $processes = new PhpProcessControl();
            $server = new JobQueueServer($records, new WpCliProcessLauncher(), $processes,
                    new WpJobRepository(), JobWorkerCatalog::instance());
            $result = $server->run($settings);
            if (\is_int($result)) {
                \WP_CLI::success("Processed {$result} queue job(s).");
                return;
            }
            foreach ($result['errors'] as $error) {
                // Children report execution errors in their logs; the parent reports startup errors.
                \WP_CLI::warning($error);
            }
            \WP_CLI::success($result['admitted'] ? ($context === 'system_cron' && $settings->getBool('system_cron_multi_process') ? "Finished supervising {$result['started']} queue runner process(es)." : "Processed {$result['started']} queue job(s) in single-process mode.") : (!$settings->getBool($context . '_enabled') ? ($context === 'wp_cron' ? 'WP-Cron' : 'System Cron') . ' is disabled in Settings > Joup JobQueue.' : 'No parent started: no queues are registered or the parent limit is reached.'));
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Load saved settings, overlay explicitly supplied CLI options, and normalize one server input.
     *
     * @param array<int,string> $args Positional arguments (none accepted).
     * @param array<string,mixed> $assocArgs CLI settings.
     * @return JobQueueServerSettings Complete validated invocation; nothing is persisted by CLI.
     */
    private function getSettings(array $args, array $assocArgs): JobQueueServerSettings {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($args !== []) {
                throw new \InvalidArgumentException('This command takes named options only.');
            }
            $settings = new JobQueueSettings();
            $saved = $settings->get();
            if ($settings->getLoadError() !== null) {
                throw new \InvalidArgumentException('Invalid Joup JobQueue configuration: ' . $settings->getLoadError());
            }
            $values = $saved->toArray();
            $options = ['runtime' => 'runtime_seconds', 'queue' => 'queue_name',
                'processes' => 'processes', 'parents' => 'max_parents', 'mode' => 'mode', 'runner-id' => 'runner_id', 'trigger' => 'trigger'];
            foreach ($assocArgs as $key => $value) {
                if (isset($options[$key])) {
                    $values[$options[$key]] = $value;
                    if ($key === 'runtime') {
                        if (($assocArgs['trigger'] ?? 'system_cron') === 'wp_cron') {
                            $values['wp_cron_runtime_seconds'] = $value;
                        } else {
                            $values['system_cron_multi_process_runtime_seconds'] = $value;
                        }
                    }
                } else {
                    throw new \InvalidArgumentException('Unknown option: --' . $key);
                }
            }
            $settings = JobQueueServerSettings::fromArray($values);
            if ($settings->getString('mode') === 'runner') {
                foreach (['queue', 'runtime', 'processes', 'parents'] as $managerOption) {
                    if (\array_key_exists($managerOption, $assocArgs)) {
                        throw new \InvalidArgumentException('Runner mode accepts only --mode and --runner-id; its queue/settings come from registration.');
                    }
                }
            }
            return $settings;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
