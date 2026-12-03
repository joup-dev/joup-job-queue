<?php

/**
 * Joup Queue
 *
 * Verify native child output uses Debug's dedicated log and fallback before plugin bootstrap.
 *
 * File: launcher-logging.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require_once __DIR__ . '/fixtures/license.php';
\JOUP\Queue\Server\Application\JobQueueLicense::configure(ClientTestLicense::service());

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Infrastructure\Process\Wp\WpCliProcessLauncher;

/**
 * Assert an observable native-launch logging outcome.
 */
function checkLauncherLogging(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$root = sys_get_temp_dir() . '/jq-launch-log-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$script = $root . '/child.php';
$custom = $root . '/jobqueue.log';
$fallback = $root . '/php.log';
$previous = ini_get('error_log');
define('ABSPATH', $root . '/');
define('WP_CONTENT_DIR', $root . '/missing-content');
define('WP_DEBUG_LOG', $root . '/missing-wordpress-log/debug.log');
file_put_contents($script, '<?php fwrite(STDOUT, "child stdout\\n"); fwrite(STDERR, "child stderr\\n");');
try {
    ini_set('error_log', $fallback);
    checkLauncherLogging(Debug::setLogFile($custom), 'Dedicated destination configured without a WordPress debug directory');
    foreach (['dedicated', 'fallback'] as $mode) {
        if ($mode === 'fallback') {
            unlink($custom);
            mkdir($custom);
        }
        $destination = $mode === 'dedicated' ? $custom : $fallback;
        $launcher = new WpCliProcessLauncher(PHP_BINARY, $script, []);
        $pid = $launcher->launch(str_repeat('a', 32));
        $deadline = microtime(true) + 5;
        while ($launcher->isRunning($pid) && microtime(true) < $deadline) {
            usleep(10000);
        }
        checkLauncherLogging(!$launcher->isRunning($pid) && $launcher->close($pid) === 0,
                'Runner launches with ' . $mode . ' logging');
        $contents = is_file($destination) ? file_get_contents($destination) : '';
        checkLauncherLogging(substr_count($contents, 'child stdout') === 1 && substr_count($contents, 'child stderr') === 1,
                'Runner captures stdout/stderr before WordPress bootstrap using ' . $mode . ' logging');
    }
    checkLauncherLogging(Debug::getLogFileError() !== null, 'Debug retains the custom destination failure for the settings screen');
    Debug::setLogFile(null);
    ini_set('error_log', $root . '/unavailable/php.log');
    $stream = Debug::openLogStream();
    checkLauncherLogging(is_resource($stream), 'Unavailable PHP log falls back to standard error without blocking launch');
    fclose($stream);
} finally {
    Debug::setLogFile(null);
    ini_set('error_log', (string) $previous);
    foreach (glob($root . '/*') as $path) {
        if (is_dir($path)) {
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($root);
}
