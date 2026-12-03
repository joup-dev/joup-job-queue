<?php

/**
 * Joup Queue
 *
 * Shared status retrieval used by initial rendering and AJAX refreshes.
 *
 * File: JobQueueStatusAction.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action;

use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;
use JOUP\Queue\Server\Application\Query\JobQueueStatusQuery;

/**
 * Retrieve one status snapshot through the application query boundary.
 */
final class JobQueueStatusAction {

    /**
     * @param JobQueueStatusQuery $query Platform-selected read-only query.
     */
    public function __construct(private readonly JobQueueStatusQuery $query) {
        
    }

    /**
     * @return JobQueueStatusDto Current monitoring data, without mutating the queue.
     */
    public function handleActionRequest(): JobQueueStatusDto {
        return $this->query->getStatus();
    }
}
