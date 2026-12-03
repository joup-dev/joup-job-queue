<?php

/**
 * Joup Queue
 *
 * Worker input loaded explicitly, independently of job metadata.
 *
 * File: JobPayload.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared;

/**
 * Worker input loaded explicitly, independently of job metadata.
 */
final class JobPayload {

    /**
     * @param array<array-key,mixed> $data Application input data.
     * @return void
     */
    public function __construct(private readonly array $data = []) {
        
    }

    /**
     * @return array<array-key,mixed> Application input data.
     */
    public function data(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->data;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
