<?php
/**
 * Joup Queue
 *
 * Verify active PHP log selection and visible custom-log fallback.
 *
 * File: log-fallback.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
define('JOUP_QUEUE_PLATFORM', 'php');

use JOUP\Queue\Server\Infrastructure\Logging\LogReader;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLogAction;

/** Assert a configured/default log-selection result. */
function checkLogFallback(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}

define('WP_DEBUG', false);
define('WP_DEBUG_LOG', true);
define('WP_CONTENT_DIR', '/unused-wordpress-log-location');
$file = tempnam(sys_get_temp_dir(), 'jq-fallback-');
if ($file === false) { throw new RuntimeException('Could not create log fixture.'); }
$previous = ini_set('error_log', $file);
try {
    file_put_contents($file, "Another plugin\n[Joup][Queue] Default log entry\n");
    $action = new JobQueueLogAction(LogReader::create());
    checkLogFallback(str_contains(LogReader::create()->read('', true)['text'], 'Default log entry')
        && str_contains(LogReader::create()->read(null, true)['text'], 'Default log entry'), 'Blank Log File uses the active PHP destination regardless of WP_DEBUG_LOG');
    $default = $action->handleActionRequest('');
    checkLogFallback(str_contains($default['text'], 'Default log entry') && !str_contains($default['text'], 'Another plugin'), 'Default log entries are filtered for Joup JobQueue');
    $fallback = $action->handleActionRequest($file . '.missing');
    checkLogFallback($fallback['available'] && str_contains($fallback['text'], 'Default log entry')
        && str_contains($fallback['message'], 'Showing the default PHP log'), 'Inaccessible custom log shows a warning and falls back to the default log');
    $custom = $action->handleActionRequest($file);
    checkLogFallback($custom['available'] && $custom['message'] === '' && str_contains($custom['text'], 'Another plugin'), 'Accessible custom log is displayed without a fallback warning');
    ini_set('error_log', 'syslog');
    $missing = $action->handleActionRequest($file . '.missing');
    checkLogFallback(!$missing['available'] && str_contains($missing['message'], 'also unavailable'), 'Unavailable default log receives a clear message instead of a guessed filename');
} finally {
    ini_set('error_log', (string) $previous);
    unlink($file);
}
