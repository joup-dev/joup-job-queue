<?php

/**
 * Joup Queue
 *
 * Keep the process-local registry of JobWorkers keyed by Queue name.
 *
 * File: JobWorkerCatalog.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Client\Application\JobWorker;

/**
 * Keep the process-local registry of JobWorkers keyed by Queue name.
 */
final class JobWorkerCatalog {

    private static ?self $instance = null;

    /**
     * @var array<string,JobWorker>
     */
    private array $jobWorkers = [];

    /**
     * Prevent direct construction; callers share the process-local instance.
     *
     * @return void
     */
    private function __construct() {
        
    }

    /**
     * Return the instance.
     *
     * @return self
     */
    public static function instance(): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return self::$instance ??= new self();
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Register.
     *
     * @param string $type JobQueue job type associated with the worker.
     * @param JobWorker $jobWorker Job queue worker.
     * @return void
     */
    public function register(string $type, JobWorker $jobWorker): void {
        Debug::trace('Entering', __METHOD__);
        try {

            $registeredJobWorker = $this->jobWorkers[$type] ?? null;
            if ($registeredJobWorker !== null) {
                if ($registeredJobWorker === $jobWorker) {
                    return;
                }

                throw new \LogicException(\sprintf(
                                        'Queue job type "%s" is already registered to %s and cannot also be registered to %s.',
                                        $type,
                                        $registeredJobWorker::class,
                                        $jobWorker::class
                                ));
            }

            $this->jobWorkers[$type] = $jobWorker;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<int,string> Names of queues with registered workers.
     */
    public function queueNames(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return \array_map('strval', \array_keys($this->jobWorkers));
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Find.
     *
     * @param string $type Type identifier.
     * @return JobWorker|null
     */
    public function find(string $type): ?JobWorker {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->jobWorkers[$type] ?? null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
