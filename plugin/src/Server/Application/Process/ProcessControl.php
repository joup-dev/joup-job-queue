<?php

/**
 * Joup Queue
 *
 * OS-specific process inspection/termination boundary; registration storage remains independent.
 *
 * File: ProcessControl.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Process;

/**
 * OS-specific process inspection/termination boundary; registration storage remains independent.
 */
interface ProcessControl {

    /**
     * @param int $pid Local process ID.
     * @return array{process_pid:int,host_id:string,process_start_id:?string} Opaque OS start value; null disables termination.
     */
    public function getIdentity(int $pid): array;

    /**
     * Verify local host and original process identity before each termination attempt.
     * Unreadable identity is unknown, not proof of exit. Process titles are not used.
     *
     * @param array{process_pid:int,host_id:string,process_start_id:?string} $identity Recorded identity.
     * @return bool True when the original process is gone, including a reused PID left untouched.
     */
    public function terminate(array $identity): bool;
}
