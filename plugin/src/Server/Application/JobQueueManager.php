<?php

/**
 * Joup Queue
 *
 * Select single-process or multi-process orchestration for the requested trigger.
 * WP-Cron defaults to Disabled; System Cron defaults to Single-Process.
 *
 * File: JobQueueManager.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Server\Application\Manager\Adapter\MultiProcess\MultiProcessManager;
use JOUP\Queue\Server\Application\Manager\Adapter\SingleProcess\SingleProcessManager;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;

/**
 * Select single-process or multi-process orchestration for the requested trigger.
 * WP-Cron defaults to Disabled; System Cron defaults to Single-Process.
 */
abstract class JobQueueManager {

    public const SYSTEM_CRON = 'system_cron';
    public const WP_CRON = 'wp_cron';

    /**
     * Select execution behavior at the entry boundary, independently of the host framework.
     * @param string $context system_cron or wp_cron.
     * @param ProcessRegistrationRepository $records Manager and runner registrations.
     * @param JobRepository $jobs Shared job claiming and completion.
     * @param JobWorkerCatalog $workers Registered queue workers.
     * @param ProcessLauncher|null $launcher Required only for multi-process execution.
     * @param ProcessControl|null $processes Required only for multi-process execution.
     * @param JobQueueServerSettings|null $settings Invocation policy, or current settings.
     * @return self Ready-to-run manager.
     */
    public static function create(string $context, ProcessRegistrationRepository $records, JobRepository $jobs,
            JobWorkerCatalog $workers, ?ProcessLauncher $launcher = null, ?ProcessControl $processes = null, ?JobQueueServerSettings $settings = null): self {
        if (!in_array($context, [self::SYSTEM_CRON, self::WP_CRON], true)) {
            throw new \InvalidArgumentException('Unknown queue manager context.');
        }
        $settings ??= JobQueueServerSettings::current();
        if ($context === self::WP_CRON) {
            if ($settings->getString('mode') === 'runner') {
                throw new \InvalidArgumentException('WP-Cron does not support native Runner processes. Use System Cron Multi-Process.');
            }
            return new SingleProcessManager($records, $jobs, $workers, $context);
        }
        if ($settings->getString('mode') !== 'runner' && !$settings->getBool('system_cron_multi_process')) {
            return new SingleProcessManager($records, $jobs, $workers, $context);
        }
        JobQueueLicense::requireMultiProcess();
        return new MultiProcessManager($records,
                $launcher ?? throw new \InvalidArgumentException('Multi-process execution requires a process launcher.'),
                $processes ?? throw new \InvalidArgumentException('Multi-process execution requires process control.'), $jobs, $workers, $context);
    }

    /**
     * @return int|array{admitted:bool,started:int,errors:array<int,string>} Execution summary.
     */
    abstract public function run(JobQueueServerSettings $settings): int|array;
}
