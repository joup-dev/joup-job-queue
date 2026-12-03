<?php

/**
 * Joup Queue
 *
 * Application work invoked for jobs routed by a queue's worker registration. JobQueue identity belongs to the registration, not to the worker.
 *
 * File: JobWorker.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Client\Application;

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobPayload;
use JOUP\Queue\Shared\JobResult;

/**
 * Application work invoked for jobs routed by a queue's worker registration.
 * JobQueue identity belongs to the registration, not to the worker.
 */
interface JobWorker {

    /**
     * Execute a claimed job.
     *
     * @param Job $job Job metadata and current execution state.
     * @param JobPayload $payload Explicitly loaded application input.
     * @param JobQueue $queue JobQueue that owns the job and accepts progress reports.
     * @return JobResult
     */
    public function executeJob(
            Job $job,
            JobPayload $payload,
            JobQueue $queue
    ): JobResult;
}
