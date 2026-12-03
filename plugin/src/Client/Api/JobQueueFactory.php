<?php

/**
 * Joup Queue
 *
 * Obtain named queues sharing storage and identity within the current PHP process.
 *
 * File: JobQueueFactory.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Client\Api;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Shared\Normalize;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;

/**
 * Obtain named queues sharing storage and identity within the current PHP process.
 */
final class JobQueueFactory {

    /**
     * @var array<string,JobQueue> Named queue instances shared by factory instances.
     */
    private static array $queues = [];
    private static ?JobRepository $repository = null;

    /**
     * Create a queue or return the existing instance for its normalized name.
     *
     * Names are trimmed and lowercased; only 1-100 ASCII letters, digits, underscores,
     * and hyphens are accepted. Aliases differing only in case share one instance.
     * No queue row is created until a job is submitted.
     *
     * @param string $name JobQueue name, stored as the job type.
     * @return JobQueue Configured queue shared within this process.
     */
    public function createQueue(string $name): JobQueue {
        Debug::trace('Entering', __METHOD__);
        try {
            $name = Normalize::jobqueueIdentifier($name);
            return self::$queues[$name] ??= new JobQueue($name, self::$repository ??= new WpJobRepository());
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
