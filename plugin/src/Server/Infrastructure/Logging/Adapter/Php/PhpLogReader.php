<?php

/**
 * Joup Queue
 *
 * Read a bounded log tail without exposing arbitrary browser-selected paths.
 *
 * File: PhpLogReader.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Logging\Adapter\Php;

use function JOUP\Queue\Shared\Html\esc_html;

use JOUP\Queue\Server\Infrastructure\Logging\LogReader;

/** Read recent entries without loading an entire server log. */
final class PhpLogReader extends LogReader {

    /**
     * @param string|null $path Trusted configured filename; null or empty selects PHP’s active default log.
     * @param bool $filter Whether only Joup Queue lines should be displayed.
     * @return array{text:string,message:string,available:bool} Recent text or a readable availability message.
     */
    public function read(?string $path, bool $filter): array {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException(esc_html($message), 0, (int) $severity, esc_html($file), (int) $line);
        }, E_WARNING);
        try {
            return $this->readTail($path, $filter);
        } catch (\ErrorException $error) {
            return ['text' => '', 'available' => false, 'message' => 'The log file could not be read: ' . $error->getMessage()];
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Read under the caller's scoped filesystem-warning handler.
     * @param string|null $path Trusted local filename.
     * @param bool $filter Whether to keep only Joup Queue lines.
     * @return array{text:string,message:string,available:bool} Bounded snapshot and read availability.
     */
    private function readTail(?string $path, bool $filter): array {
        if ($path === null || $path === '') {
            $path = ini_get('error_log') ?: null;
        }
        if ($path === null || $path === '' || str_contains($path, '://')) {
            return ['text' => '', 'available' => false, 'message' => 'The PHP log is not available as a local file. Configure Log File to view entries here.'];
        }
        if (!is_file($path) || !is_readable($path)) {
            return ['text' => '', 'available' => false, 'message' => 'The log file does not exist yet or cannot be read.'];
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return ['text' => '', 'available' => false, 'message' => 'The log file could not be opened.'];
        }
        try {
            $size = fstat($handle)['size'] ?? 0;
            $offset = max(0, $size - 262144);
            if (fseek($handle, $offset) !== 0) {
                return ['text' => '', 'available' => false, 'message' => 'The log file could not be read.'];
            }
            if ($offset > 0) {
                fgets($handle); // Drop the partial first line of a bounded tail.
            }
            $text = stream_get_contents($handle, 262144);
            if ($text === false) {
                return ['text' => '', 'available' => false, 'message' => 'The log file could not be read.'];
            }
        } finally {
            fclose($handle);
        }
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        if ($filter) {
            $lines = array_values(array_filter($lines, static fn(string $line): bool => str_contains($line, '[Joup][Queue]')));
        }
        $text = trim(implode("\n", array_slice($lines, -500)));
        return ['text' => $text, 'available' => true, 'message' => $text === '' ? 'No Joup JobQueue log entries were found in the recent log.' : ''];
    }
}
