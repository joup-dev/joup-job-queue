<?php

/**
 * Joup Queue
 *
 * Status AJAX authorization and shared-action checks.
 *
 * File: status-ajax.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;
use JOUP\Queue\Server\Application\Query\JobQueueStatusQuery;
use JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Ajax\Wp\WpJobQueueStatusAjax;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueStatusAction;

/**
 * Assert status transport behavior.
 */
function checkStatusAjax(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
function add_action(string $hook, callable $callback): void { $GLOBALS['hooks'][] = $hook; }
function current_user_can(string $capability): bool { return $GLOBALS['allowed'] && $capability === 'manage_options'; }
function check_ajax_referer(string $action, string $name, bool $die): int|false { return $GLOBALS['nonce'] ? 1 : false; }
function nocache_headers(): void { $GLOBALS['no_cache'] = true; }
define('JOUP_QUEUE_PLATFORM', 'wp');
function get_option(string $name, mixed $default = false): mixed { return $default; }
function __(string $message, string $domain): string { return $message; }
function wp_send_json_success(array $data): void { $GLOBALS['response'] = [200, true, $data]; }
function wp_send_json_error(array $data, int $status): void { $GLOBALS['response'] = [$status, false, $data]; }
$query = new class implements JobQueueStatusQuery {
    public int $reads = 0;
    public function getStatus(): JobQueueStatusDto {
        $this->reads++;
        return new JobQueueStatusDto([], [], [], [], '2026-11-22 12:00:00');
    }
};
$ajax = new WpJobQueueStatusAjax(new JobQueueStatusAction($query));
$GLOBALS['hooks'] = []; $ajax->register();
checkStatusAjax($GLOBALS['hooks'] === ['wp_ajax_joup_queue_status'], 'Only the authenticated AJAX action is registered');
$GLOBALS['allowed'] = false; $GLOBALS['nonce'] = true; $ajax->handleRequest();
checkStatusAjax($GLOBALS['response'][0] === 403 && $query->reads === 0, 'Unauthorized callers cannot read queue status');
$GLOBALS['allowed'] = true; $GLOBALS['nonce'] = false; $ajax->handleRequest();
checkStatusAjax($GLOBALS['response'][0] === 403 && $query->reads === 0, 'Invalid nonce cannot read queue status');
$GLOBALS['nonce'] = true; $ajax->handleRequest();
checkStatusAjax($GLOBALS['response'][0] === 200 && $GLOBALS['response'][1] && $query->reads === 1
        && $GLOBALS['no_cache'] && str_contains($GLOBALS['response'][2]['html'], 'No jobs'), 'Authorized refresh delegates once to the shared action/view and disables caching');
