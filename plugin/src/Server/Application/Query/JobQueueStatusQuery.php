<?php

/**
 * Joup Queue
 *
 * Contract for live, read-only queue status retrieval.
 *
 * File: JobQueueStatusQuery.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Query;

use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;

/**
 * Retrieve status without claiming jobs, expiring records or loading payloads.
 */
interface JobQueueStatusQuery {

    /**
     * @return JobQueueStatusDto Current totals and bounded recent activity.
     */
    public function getStatus(): JobQueueStatusDto;
}
