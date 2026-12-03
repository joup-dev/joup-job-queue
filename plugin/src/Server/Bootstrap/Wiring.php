<?php

/**
 * Joup Queue
 *
 * Wiring for the JobQueue server bounded context.
 *
 * File: Wiring.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Bootstrap;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Adapter\JobQueueWpCliAdapter;
use JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfiguration;

/**
 * Wiring for the JobQueue server bounded context.
 */
final class Wiring {

    /**
     * Register the server's WordPress CLI, scheduling, and admin settings adapters.
     * @return void
     */
    public static function register(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            JobQueueWpCliAdapter::register();
            JobQueueWpCronAdapter::register();
            JobQueueConfiguration::create(new JobQueueSettings());
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
