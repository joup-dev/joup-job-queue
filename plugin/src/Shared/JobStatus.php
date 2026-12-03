<?php

/**
 * Joup Queue
 *
 * Lifecycle states for jobs managed by the job queue.
 *
 * File: JobStatus.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared;

/**
 * Lifecycle states for jobs managed by the job queue.
 */
enum JobStatus: int {

    case PENDING = 0;
    case IN_PROGRESS = 10;
    case COMPLETED = 20;
    case FAILED = 30;
    case EXPIRED = 40;

    /**
     * Return the code.
     *
     * @return int
     */
    public function code(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->value;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Return the label.
     *
     * @return string
     */
    public function label(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            return match ($this) {
                self::PENDING => 'Pending',
                self::IN_PROGRESS => 'In Progress',
                self::COMPLETED => 'Completed',
                self::FAILED => 'Failed',
                self::EXPIRED => 'Expired',
            };
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Determine whether terminal.
     *
     * @return bool
     */
    public function isTerminal(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            return \in_array($this, [
                self::COMPLETED,
                self::FAILED,
                self::EXPIRED,
                    ], true);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
