<?php

/**
 * Joup Queue
 *
 * Final runner outcome. Worker failures handled as JobResult do not stop the runner.
 *
 * File: RunnerResult.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Shared\Debug;

/**
 * Final runner outcome. Worker failures handled as JobResult do not stop the runner.
 */
final class RunnerResult {

    /**
     * @param string|null $exceptionClass Exception that stopped startup or execution; null for success.
     * @param string|null $errorMessage Failure message.
     * @param string|null $exceptionTrace Source location and exception stack trace.
     * @return void
     */
    public function __construct(private readonly ?string $exceptionClass = null, private readonly ?string $errorMessage = null, private readonly ?string $exceptionTrace = null) {
        Debug::trace('Entering', __METHOD__);
        try {
            if (($exceptionClass === null) !== ($errorMessage === null) || ($exceptionClass !== null && (\trim($exceptionClass) === '' || \trim($errorMessage) === ''))) {
                throw new \InvalidArgumentException('A failed runner result requires an exception class and message.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return self Normal runner completion.
     */
    public static function completed(): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return new self();
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param \Throwable $error Exception that stopped the runner.
     * @return self Failed runner outcome.
     */
    public static function failed(\Throwable $error): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return new self($error::class, \trim($error->getMessage()) !== '' ? $error->getMessage() : $error::class,
                    $error->getFile() . ':' . $error->getLine() . \PHP_EOL . $error->getTraceAsString());
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return bool Whether the runner completed without an exception.
     */
    public function isSuccessful(): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->exceptionClass === null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string|null Exception that stopped the runner.
     */
    public function exceptionClass(): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->exceptionClass;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string|null Runner failure message.
     */
    public function errorMessage(): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->errorMessage;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string|null Failure location and stack trace.
     */
    public function exceptionTrace(): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->exceptionTrace;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
