<?php

/**
 * Joup Queue
 *
 * Retain native handles so the parent supervises only its own child processes.
 *
 * File: ProcessLauncher.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Process;

/**
 * Retain native handles so the parent supervises only its own child processes.
 */
interface ProcessLauncher {

    /**
     * @param string $runnerId Manager-created registration containing queue and execution settings.
     * @return int Child PID; the manager retains its native handle and records process identity.
     */
    public function launch(string $runnerId): int;

    /**
     * @param int $pid Launched child.
     * @return bool Whether this child is still running.
     */
    public function isRunning(int $pid): bool;

    /**
     * @param int $pid Launched child.
     * @param bool $force Escalate after the grace period.
     * @return bool Whether termination was requested.
     */
    public function terminate(int $pid, bool $force = false): bool;

    /**
     * @param int $pid Launched child.
     * @return int|null Exit code after closing the handle; null when unavailable.
     */
    public function close(int $pid): ?int;
}
