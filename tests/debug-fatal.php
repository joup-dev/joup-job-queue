<?php

/**
 * Joup Queue
 *
 * Verify unconditional fatal reporting and bootstrap diagnostics without Composer.
 * Run with: php tests/debug-fatal.php
 *
 * File: debug-fatal.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

use JOUP\Queue\Shared\Debug;

require dirname(__DIR__) . '/plugin/src/Shared/Debug.php';

$log = tempnam(sys_get_temp_dir(), 'jobqueue-fatal-');
$fixture = sys_get_temp_dir() . '/jobqueue-bootstrap-' . bin2hex(random_bytes(8));
$previousLog = ini_get('error_log');
if ($log === false) { throw new RuntimeException('Could not create test log.'); }
try {
    ini_set('error_log', $log);
    Debug::setPrefix('[Joup][Queue]');
    Debug::setLogLevel(0);
    Debug::error('ordinary error stays filtered');
    Debug::fatal('fatal before Composer', 'fatal-test');
    $entries = file_get_contents($log);
    if (!str_contains($entries, '[FATAL]') || !str_contains($entries, 'fatal before Composer')
            || str_contains($entries, 'ordinary error stays filtered')) {
        throw new RuntimeException('Fatal reporting must bypass disabled ordinary logging.');
    }
    echo "PASS: Directly loaded Debug reports fatal errors without enabling ordinary logging\n";

    mkdir($fixture . '/src/Shared', 0700, true);
    file_put_contents($fixture . '/src/Shared/Debug.php', '<?php require_once '
            . var_export(dirname(__DIR__) . '/plugin/src/Shared/Debug.php', true) . ';');
    define('ABSPATH', $fixture . '/');
    define('JOUP_QUEUE_PLUGIN_DIR', $fixture . '/');
    try {
        require dirname(__DIR__) . '/plugin/joup-job-queue.php';
        throw new LogicException('Missing Composer autoloader did not propagate.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Joup JobQueue Composer autoloader is missing.') { throw $error; }
    }
    $entries = file_get_contents($log);
    if (!str_contains($entries, 'Bootstrap failed: Joup JobQueue Composer autoloader is missing.')) {
        throw new RuntimeException('Bootstrap failure was not logged without Composer.');
    }
    echo "PASS: Missing Composer autoloader is logged as fatal and still propagates\n";
} finally {
    Debug::setLogLevel(0);
    ini_set('error_log', (string) $previousLog);
    if (is_file($fixture . '/src/Shared/Debug.php')) { unlink($fixture . '/src/Shared/Debug.php'); }
    foreach (['/src/Shared', '/src', ''] as $suffix) {
        if (is_dir($fixture . $suffix)) { rmdir($fixture . $suffix); }
    }
    unlink($log);
}
