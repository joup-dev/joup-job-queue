<?php

/**
 * Joup Queue
 *
 * Status rendering and tab routing regression checks.
 *
 * File: status-view.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\JobQueueConfigurationRenderer;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Status\JobQueueStatusView;

/**
 * Assert a monitoring view contract.
 */
function checkStatusView(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$unsafe = '"><script>alert(1)</script>&';
$snapshot = new JobQueueStatusDto(['pending' => 4, 'scheduled' => 2, 'running' => 1, 'completed' => 8, 'failed' => 1, 'expired' => 0], [
    ['id' => 42, 'type' => $unsafe, 'runner_id' => $unsafe, 'status' => 30, 'total_items' => 10, 'successful_items' => 3, 'failed_items' => 2,
        'created_at' => '2026-11-22 12:00:00', 'started_at' => '2026-11-22 12:00:01', 'completed_at' => '2026-11-22 12:01:00',
        'is_scheduled' => 0, 'error_message' => $unsafe],
    ['id' => 41, 'type' => 'scheduled', 'status' => 0, 'total_items' => 1, 'successful_items' => 0, 'failed_items' => 0,
        'created_at' => '2026-11-22 12:00:00', 'scheduled_at' => '2026-11-23 12:00:00', 'is_scheduled' => 1],
], [
    ['id' => $unsafe, 'process_pid' => 123, 'created_at' => '2026-11-22 12:00:00', 'is_stale' => 1, 'heartbeat_at' => '2026-11-22 11:00:00'],
], [
    ['id' => 'runner', 'manager_id' => $unsafe, 'queue_name' => $unsafe, 'process_pid' => 124, 'runner_state' => 'processing_job',
        'is_stale' => 0, 'heartbeat_at' => '2026-11-22 12:00:00', 'error_message' => $unsafe],
], '2026-11-22 12:01:00');
$inlineSnapshot = new JobQueueStatusDto([], [], [
    ['status' => 'finished', 'completed_at' => '2026-11-22 12:01:00', 'execution_context' => 'wp_cron', 'execution_mode' => 'single_process', 'created_at' => '2026-11-22 12:00:00', 'id' => 'inline-manager', 'process_pid' => null, 'is_stale' => 0, 'heartbeat_at' => '2026-11-22 12:00:00'],
], [
    ['execution_context' => 'wp_cron', 'execution_mode' => 'single_process', 'id' => 'inline-runner', 'manager_id' => 'inline-manager', 'queue_name' => 'one', 'process_pid' => null,
        'is_wp_cron' => 1, 'runner_state' => 'processing_job', 'is_stale' => 0, 'heartbeat_at' => '2026-11-22 12:00:00'],
    ['id' => 'starting-cli', 'manager_id' => 'cli-manager', 'queue_name' => 'one', 'process_pid' => null,
        'is_wp_cron' => 0, 'runner_state' => 'pending_startup', 'is_stale' => 0, 'heartbeat_at' => '2026-11-22 12:00:00'],
], '2026-11-22 12:00:00');
$inlineHtml = (new JobQueueStatusView())->handleRenderRequest($inlineSnapshot);
$inlineDocument = new DOMDocument(); $inlineDocument->loadHTML($inlineHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
$inlineXpath = new DOMXPath($inlineDocument);
checkStatusView($inlineXpath->query('(//table)[2]/tbody/tr[1]/td[4]')->item(0)->textContent === 'WP-Cron'
        && $inlineXpath->query('(//table)[3]/tbody/tr[1]/td[6]')->item(0)->textContent === 'WP-Cron'
        && $inlineXpath->query('(//table)[3]/tbody/tr[2]/td[6]')->item(0)->textContent === '',
        'Inline manager and runner PIDs show WP-Cron; an unstarted CLI runner stays blank');
checkStatusView($inlineXpath->query('(//table)[2]/tbody/tr[1]/td[5]')->item(0)->textContent === 'Finished'
        && $inlineXpath->query('(//table)[2]/tbody/tr[1]/td[7]')->item(0)->textContent === '2026-11-22 12:01:00',
        'Retained manager status and end time are visible');
$view = new JobQueueStatusView();
$html = $view->handleRenderRequest($snapshot);
$document = new DOMDocument(); $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING); $xpath = new DOMXPath($document);
checkStatusView($xpath->query('//script')->length === 0 && $xpath->query('//details/pre')->item(0)->textContent === $unsafe,
        'Queue names, identities and error details are escaped without losing diagnostic text');
checkStatusView($xpath->query('//table[contains(@class, "joup-queue-jobs")]//tbody/tr[1]/td[3]/abbr')->item(0)->getAttribute('title') === $unsafe
        && $xpath->query('//table[contains(@class, "joup-queue-jobs")]//tbody/tr[2]/td[3]')->item(0)->textContent === '',
        'Retained runner IDs are escaped, with empty cells for jobs that have not been claimed');
checkStatusView($xpath->query('(//table)[2]/tbody/tr[1]/td[4]')->item(0)->textContent === '123'
        && $xpath->query('(//table)[3]/tbody/tr[1]/td[6]')->item(0)->textContent === '124',
        'System-cron manager and runner PIDs remain numeric');
checkStatusView($xpath->query('//progress')->item(0)->getAttribute('value') === '5'
        && $xpath->query('//progress')->item(0)->getAttribute('max') === '10', 'Progress includes both successful and failed work items');
checkStatusView(str_contains($html, 'state-scheduled') && str_contains($html, '2026-11-23 12:00:00')
        && str_contains($html, 'Stale') && str_contains($html, 'Processing job'), 'Scheduling, runner state and stale registration health are visible');
$empty = $view->handleRenderRequest(new JobQueueStatusDto([], [], [], [], '2026-11-22 12:00:00'));
checkStatusView(str_contains($empty, 'No jobs') && str_contains($empty, 'No managers') && str_contains($empty, 'No runners'), 'Empty queues and registrations render without warnings');
$links = ['license' => '/settings?tab=license', 'logging' => '/settings?tab=logging', 'wp_cron' => '/settings?tab=wp_cron', 'system_cron' => '/settings?tab=system_cron', 'status' => '/settings?tab=status', 'settings' => '/settings?tab=settings', 'ajax' => '/ajax', 'nonce' => $unsafe];
$renderer = new JobQueueConfigurationRenderer(new JobQueueSettingsView(), $view);
$status = $renderer->handleRenderRequest(Request::parseRequest([]), [], $snapshot, $links);
$settings = $renderer->handleRenderRequest(Request::parseRequest(['tab' => 'settings']), [], null, $links);
checkStatusView(str_contains($status, 'id="joup-queue-status"') && !str_contains($status, '<form')
        && !str_contains($settings, 'id="joup-queue-status"') && str_contains($settings, '<form'), 'Status and Settings are separate views; monitoring never contains or submits a settings form');
checkStatusView(Request::parseRequest(['tab' => ['settings']])->tab === Request::STATUS, 'Malformed tab input safely selects the default Status view');

foreach (['wp_cron', 'system_cron'] as $tab) {
    checkStatusView(Request::parseRequest(['tab' => $tab])->tab === $tab, 'Request recognizes cron configuration tab: ' . $tab);
}
checkStatusView(strpos($status, '>WP-Cron</a>') < strpos($status, '>System Cron</a>'), 'WP-Cron precedes System Cron in navigation');
