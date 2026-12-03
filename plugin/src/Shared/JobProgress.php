<?php

/**
 * Joup Queue
 *
 * Immutable item counts for the current execution attempt.
 *
 * File: JobProgress.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared;

/**
 * Immutable item counts for the current execution attempt.
 */
final class JobProgress {

    /**
     * @param int $totalItems Required item count.
     * @param int $successfulItems Cumulative successful items.
     * @param int $failedItems Cumulative failed items.
     * @return void
     */
    public function __construct(
            private readonly int $totalItems,
            private readonly int $successfulItems = 0,
            private readonly int $failedItems = 0
    ) {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($totalItems < 1 || $successfulItems < 0 || $failedItems < 0 || $successfulItems + $failedItems > $totalItems) {
                throw new \InvalidArgumentException('Invalid job progress counts.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Required item count.
     */
    public function totalItems(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->totalItems;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Cumulative successful items.
     */
    public function successfulItems(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->successfulItems;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Cumulative failed items.
     */
    public function failedItems(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->failedItems;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
