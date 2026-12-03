<?php
/**
 * Joup Queue
 *
 * Supply a controllable heartbeat clock for database health tests.
 *
 * File: heartbeat-clock.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository;

/** Return simulated gate time while leaving database UTC timestamps unchanged. */
function time(): int {
    return $GLOBALS['job_heartbeat_clock'] ?? \time();
}
