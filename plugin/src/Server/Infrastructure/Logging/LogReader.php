<?php

/**
 * Joup Queue
 *
 * Define bounded log reading and select its platform or test adapter.
 *
 * File: LogReader.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Logging;

use JOUP\Queue\Server\Infrastructure\Logging\Adapter\Php\PhpLogReader;

/** Read recent log snapshots independently of their storage implementation. */
abstract class LogReader {

    /**
     * Select a test override or the local-file adapter supported by PHP and WordPress.
     *
     * @return self Initialized reader, without opening a file.
     * @throws \RuntimeException When the platform or override is invalid.
     */
    public static function create(): self {
        if (defined('UP_LOG_READER_IMPLEMENTATION')) {
            $implementation = constant('UP_LOG_READER_IMPLEMENTATION');
            if (!is_string($implementation) || !is_subclass_of($implementation, self::class)) {
                throw new \RuntimeException('UP_LOG_READER_IMPLEMENTATION must name a LogReader implementation.');
            }
            return new $implementation();
        }
        return match (defined('JOUP_QUEUE_PLATFORM') ? constant('JOUP_QUEUE_PLATFORM') : null) {
            'wp', 'php' => new PhpLogReader(),
            default => throw new \RuntimeException('Missing or unsupported JOUP_QUEUE_PLATFORM for LogReader.'),
        };
    }

    /**
     * Read a bounded recent snapshot without modifying storage.
     *
     * @param string|null $path Trusted configured filename; null or empty selects the adapter’s default destination. Never unchecked request input.
     * @param bool $filter Whether to keep only Joup Queue entries from shared storage.
     * @return array{text:string,message:string,available:bool} Recent text and read availability; failures produce a message.
     */
    abstract public function read(?string $path, bool $filter): array;
}
