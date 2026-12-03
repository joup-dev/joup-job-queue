<?php
/**
 * Joup Queue
 *
 * Verify log AJAX authorization, nonce checks and server-selected file paths.
 *
 * File: log-ajax.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Infrastructure\Logging\LogReader;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLogAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Ajax\Wp\WpJobQueueLogAjax;

define('JOUP_QUEUE_PLATFORM', 'wp');
/** Assert an authorized log transport result. */
function checkLogAjax(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
function add_action(string $hook, callable $callback): void { $GLOBALS['hooks'][] = $hook; }
function current_user_can(string $capability): bool { return $GLOBALS['allowed'] && $capability === 'manage_options'; }
function check_ajax_referer(string $action, string $key, bool $die): int|false {
    checkLogAjax($action === 'joup_queue_log' && $key === '_ajax_nonce', 'Log refresh uses its own nonce action');
    return $GLOBALS['nonce'] ? 1 : false;
}
function nocache_headers(): void { $GLOBALS['no_cache'] = true; }
function wp_send_json_success(array $data): void { $GLOBALS['response'] = [200, $data]; }
function wp_send_json_error(array $data, int $status): void { $GLOBALS['response'] = [$status, $data]; }
function get_option(string $name, mixed $default = false): mixed {
    $GLOBALS['reads']++;
    return ['log_file' => $GLOBALS['log_file']];
}
$file = tempnam(sys_get_temp_dir(), 'jq-log-ajax-');
if ($file === false) { throw new RuntimeException('Could not create log fixture.'); }
try {
    file_put_contents($file, '[Joup][Queue] Saved log destination');
    $GLOBALS['log_file'] = $file; $GLOBALS['hooks'] = []; $GLOBALS['reads'] = 0;
    $adapter = new WpJobQueueLogAjax(new JobQueueLogAction(LogReader::create()));
    $adapter->register();
    checkLogAjax($GLOBALS['hooks'] === ['wp_ajax_joup_queue_log'], 'No anonymous log endpoint is registered');
    $GLOBALS['allowed'] = false; $GLOBALS['nonce'] = true; $adapter->handleRequest();
    checkLogAjax($GLOBALS['response'][0] === 403 && $GLOBALS['reads'] === 0, 'Unauthorized callers cannot read logging configuration');
    $GLOBALS['allowed'] = true; $GLOBALS['nonce'] = false; $adapter->handleRequest();
    checkLogAjax($GLOBALS['response'][0] === 403 && $GLOBALS['reads'] === 0, 'Invalid nonce prevents log reads');
    $GLOBALS['nonce'] = true; $_POST['path'] = '/arbitrary-browser-path'; $adapter->handleRequest();
    checkLogAjax($GLOBALS['response'][0] === 200 && str_contains($GLOBALS['response'][1]['text'], 'Saved log destination')
        && !empty($GLOBALS['no_cache']), 'Authorized polling uses the saved log path and disables caching');
} finally {
    unlink($file);
}
