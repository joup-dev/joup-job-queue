<?php
/**
 * Joup Queue
 *
 * Verify bounded log reads, shared-log filtering and escaped Debug rendering.
 *
 * File: log-viewer.php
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
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Log\JobQueueLogView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\JobQueueConfigurationRenderer;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Status\JobQueueStatusView;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;

/** Assert a visible log-reader or renderer behavior. */
function checkDebugViewer(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$file = tempnam(sys_get_temp_dir(), 'jq-viewer-');
if ($file === false) {
    throw new RuntimeException('Could not create the log fixture.');
}
try {
    $action = new JobQueueLogAction(LogReader::create());
    file_put_contents($file, "Other plugin message\n[Joup][Queue][ERROR] <script>alert(1)</script>\n");
    $shared = LogReader::create()->read($file, true);
    checkDebugViewer(!str_contains($shared['text'], 'Other plugin') && str_contains($shared['text'], '[Joup][Queue]'), 'Shared logs show only Joup JobQueue entries');
    $dedicated = $action->handleActionRequest($file);
    checkDebugViewer(str_contains($dedicated['text'], 'Other plugin'), 'Dedicated logs retain all entries');
    $html = (new JobQueueLogView())->handleRenderRequest($shared, ['ajax' => '/ajax?a=1&b=2']);
    checkDebugViewer(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;') && str_contains($html, '/ajax?a=1&amp;b=2') && !str_contains($html, 'data-log-refresh'), 'Log text and AJAX URLs are escaped, and the manual Refresh control is absent');
    file_put_contents($file, str_repeat('old entries ', 30000) . "\n" . implode("\n", array_map(static fn(int $id): string => '[Joup][Queue] entry ' . $id, range(1, 700))));
    $recent = LogReader::create()->read($file, true);
    checkDebugViewer(count(explode("\n", $recent['text'])) === 500 && !str_contains($recent['text'], 'old entries')
        && str_ends_with($recent['text'], 'entry 700'), 'Large logs produce at most 500 recent entries from a bounded tail');
    foreach ([$file . '.missing', 'php://memory', dirname($file)] as $unavailable) {
        $result = LogReader::create()->read($unavailable, true);
        checkDebugViewer($result['text'] === '' && $result['message'] !== '', 'Unavailable log sources return a readable message');
    }
    $links = array_fill_keys(array_keys(Request::TABS), '/configuration');
    $renderer = new JobQueueConfigurationRenderer(new JobQueueSettingsView(), new JobQueueStatusView());
    $page = $renderer->handleRenderRequest(Request::parseRequest(['tab' => 'logging']), [], null, $links, '', $shared);
    checkDebugViewer(strpos($page, 'id="jobqueue-log_file"') < strpos($page, 'joup-queue-log-viewer')
        && str_contains($page, '&lt;script&gt;')
        && !str_contains($page, 'jobqueue-settings-introduction'), 'Logging tab places logging settings before the escaped viewer');
    $settings = $renderer->handleRenderRequest(Request::parseRequest(['tab' => 'settings']), [], null, $links);
    checkDebugViewer(!str_contains($settings, 'id="jobqueue-log_file"') && !str_contains($settings, 'joup-queue-log-viewer'), 'General Settings no longer contains Debug controls or the viewer');
} finally {
    unlink($file);
}
