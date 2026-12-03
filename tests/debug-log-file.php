<?php

/**
 * Joup Queue
 *
 * Verify dedicated logging, directory creation and fallback without Composer.
 *
 * File: debug-log-file.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

use JOUP\Queue\Shared\Debug;

define('WP_DEBUG', true);
require dirname(__DIR__) . '/plugin/src/Shared/Debug.php';

/** Assert an observable logging outcome. */
function checkLogFile(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$root = sys_get_temp_dir() . '/jq-log-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$destination = $root . '/logs/joup-queue.log';
$fallback = $root . '/php.log';
$previous = ini_get('error_log');
try {
    ini_set('error_log', $fallback);
    Debug::setPrefix('[Joup][Queue]');
    Debug::setLogLevel(Debug::LEVEL_INFO);
    checkLogFile(Debug::setLogFile($destination) && is_dir(dirname($destination)), 'Configuration creates missing log directories');
    checkLogFile(Debug::canWriteLogFile($destination), 'Missing log file in a writable folder passes the access check');
    checkLogFile(!Debug::canWriteLogFile(dirname($destination)), 'A directory cannot be used as the log file');
    checkLogFile(!file_exists($destination), 'Access checks do not create destination files');
    Debug::info("first line\nsecond line", 'test');
    Debug::info('appended message', 'test');
    $contents = file_get_contents($destination);
    checkLogFile(substr_count($contents, ' UTC] [Joup][Queue][INFO]') === 3
            && str_contains($contents, 'first line') && str_contains($contents, 'appended message'),
            'Messages append with UTC timestamps and plugin prefixes on each line');
    Debug::setLogLevel(0);
    Debug::fatal('fatal in dedicated file', 'test');
    checkLogFile(str_contains(file_get_contents($destination), 'fatal in dedicated file'), 'Fatal reports reach the dedicated file even with logging disabled');
    checkLogFile(!Debug::setLogFile('relative.log'), 'Relative paths are rejected');
    checkLogFile(str_contains(file_get_contents($fallback), 'absolute file path'), 'Configuration failure reports through normal PHP logging');
    Debug::setLogFile($destination);
    unlink($destination);
    mkdir($destination);
    // Deliberately make the configured file unwritable by replacing it with a directory.
    $previousDisplay = ini_set('display_errors', '1');
    ob_start();
    try {
        Debug::fatal('message after destination failed', 'test');
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
        ini_set('display_errors', (string) $previousDisplay);
    }
    checkLogFile($output === '', 'Failed log appends do not print warnings that break HTTP headers');
    checkLogFile(str_contains(file_get_contents($fallback), 'message after destination failed'), 'A failed append falls back without losing the message');
    Debug::setLogFile(null);
    Debug::fatal('restored PHP destination', 'test');
    checkLogFile(str_contains(file_get_contents($fallback), 'restored PHP destination'), 'Null restores normal PHP logging');
} finally {
    Debug::setLogFile(null);
    Debug::setLogLevel(0);
    ini_set('error_log', (string) $previous);
    if (is_dir($destination)) {
        rmdir($destination);
    } elseif (is_file($destination)) {
        unlink($destination);
    }
    if (is_dir($root . '/logs')) {
        rmdir($root . '/logs');
    }
    if (is_file($fallback)) {
        unlink($fallback);
    }
    rmdir($root);
}
