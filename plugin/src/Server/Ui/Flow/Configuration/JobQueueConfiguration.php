<?php

/**
 * Joup Queue
 *
 * Create and initialize the configuration UI for the configured host platform.
 *
 * File: JobQueueConfiguration.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration;

use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Query\WpJobQueueStatusQuery;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueStatusAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Settings\Wp\WpJobQueueSettingsAdapter;

/**
 * Select and register the settings UI adapter for the configured host platform.
 */
abstract class JobQueueConfiguration {

    public const PAGE_SLUG = 'amsas-jobqueue-settings';

    /**
     * Create and register the complete configuration UI for the host platform.
     *
     * @param JobQueueSettings $settings Persistent queue configuration.
     * @return self Platform-specific settings adapter.
     * @throws \RuntimeException When JOUP_QUEUE_PLATFORM is missing or unsupported.
     */
    public static function create(JobQueueSettings $settings): self {
        if (!\defined('JOUP_QUEUE_PLATFORM')) {
            throw new \RuntimeException('JOUP_QUEUE_PLATFORM must be defined before creating the settings adapter.');
        }
        $adapter = match (\constant('JOUP_QUEUE_PLATFORM')) {
            'wp' => new WpJobQueueSettingsAdapter($settings, new JobQueueStatusAction(new WpJobQueueStatusQuery())),
            default => throw new \RuntimeException('Unsupported JOUP_QUEUE_PLATFORM for Joup JobQueue settings.'),
        };
        $adapter->register();
        return $adapter;
    }

    /**
     * Register settings transport and page entry points with the host framework.
     */
    abstract protected function register(): void;
}
