<?php

/**
 * Joup Queue
 *
 * Immutable runner state and last reported activity; independent of job status.
 *
 * File: RunnerStatus.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Shared\Debug;

/**
 * Immutable runner state and last reported activity; independent of job status.
 */
final class RunnerStatus {

    public const PENDING_STARTUP = 'pending_startup';
    public const WAITING_FOR_JOB = 'waiting_for_job';
    public const PROCESSING_JOB = 'processing_job';
    public const SHUTTING_DOWN = 'shutting_down';

    /**
     * @param string $state Runner lifecycle state.
     * @param \DateTimeImmutable $heartbeatAt Last reported activity.
     * @return void
     */
    public function __construct(private readonly string $state, private readonly \DateTimeImmutable $heartbeatAt) {
        Debug::trace('Entering', __METHOD__);
        try {
            if (!\in_array($state, [self::PENDING_STARTUP, self::WAITING_FOR_JOB, self::PROCESSING_JOB, self::SHUTTING_DOWN], true)) {
                throw new \InvalidArgumentException('Invalid runner status.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string Runner lifecycle state.
     */
    public function state(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->state;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return \DateTimeImmutable Last reported activity.
     */
    public function heartbeatAt(): \DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->heartbeatAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
