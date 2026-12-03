<?php

/**
 * Joup Queue
 *
 * Apply the four-table baseline for missing, changed or explicitly forced installations.
 *
 * File: install.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema;

use JOUP\Queue\Shared\Debug;

/**
 * Apply the four-table baseline for missing, changed or explicitly forced installations.
 *
 * @return void
 */
function install(): void {
    Debug::trace('Entering', __METHOD__);
    try {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        require_once __DIR__ . '/tables/joup_queue_job.php';

        require_once __DIR__ . '/tables/joup_queue_manager.php';
        require_once __DIR__ . '/tables/joup_queue_runner.php';

        require_once __DIR__ . '/tables/joup_queue_heartbeat.php';

        Tables\joup_queue_job();
        Tables\joup_queue_manager();
        Tables\joup_queue_runner();
        Tables\joup_queue_heartbeat();
    } finally {
        Debug::trace('Exiting', __METHOD__);
    }
}
