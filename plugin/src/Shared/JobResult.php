<?php

/**
 * Joup Queue
 *
 * Finished execution outcome: optional returned data and an optional error, never status or progress counts.
 *
 * File: JobResult.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared;

/**
 * Finished execution outcome: optional returned data and an optional error, never status or progress counts.
 */
final class JobResult {

    /**
     * @param array<array-key,mixed>|null $returnData Application return data, interpreted only by its consumer.
     * @param string|null $errorMessage Nonblank execution error, or null for success.
     * @return void
     */
    private function __construct(private readonly ?array $returnData, private readonly ?string $errorMessage) {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($errorMessage !== null && \trim($errorMessage) === '') {
                throw new \InvalidArgumentException('A failed job result requires an error message.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<array-key,mixed>|null $returnData Optional returned data.
     *
     * @return self Successful execution outcome.
     */
    public static function completed(?array $returnData = null): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return new self($returnData, null);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $errorMessage Execution error.
     * @param array<array-key,mixed>|null $returnData Optional returned data from the failed execution.
     * @return self Failed execution outcome.
     */
    public static function failed(string $errorMessage, ?array $returnData = null): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return new self($returnData, $errorMessage);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return bool Whether this outcome contains no error.
     */
    public function isSuccessful(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->errorMessage === null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<array-key,mixed>|null Application return data.
     */
    public function returnData(): ?array {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->returnData;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return ?string Execution error, or null for success.
     */
    public function errorMessage(): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->errorMessage;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
