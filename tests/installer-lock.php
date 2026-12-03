<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: installer-lock.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

define('JOUP_QUEUE_PLUGIN_VERSION', '99.0.0');

use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;

function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
$GLOBALS['versions'] = []; $GLOBALS['cache_deletions'] = [];
function get_option($key, $default = null) {
    $value = array_shift($GLOBALS['versions']);
    if ($value instanceof Throwable) { throw $value; }
    return $value ?? $default;
}
function wp_cache_delete($key, $group = '') { $GLOBALS['cache_deletions'][] = [$key, $group]; return true; }
$wpdb = new class {
    public string $last_error = '';
    public int|null $acquireResult = 1;
    public array $calls = [];
    public function prepare(string $query, mixed ...$args): array { return [$query, $args]; }
    public function get_var(array $query): int|null {
        $this->calls[] = $query;
        return str_contains($query[0], 'GET_LOCK') ? $this->acquireResult : 1;
    }
};
$GLOBALS['versions'] = [JOUP_QUEUE_PLUGIN_VERSION]; JobQueueInstaller::install();
check($wpdb->calls === [], 'Current schema skips locking and DDL when no forced update is requested');
$GLOBALS['versions'] = ['0.0.0', JOUP_QUEUE_PLUGIN_VERSION]; JobQueueInstaller::install();
check(count($wpdb->calls) === 2 && $wpdb->calls[0] === ['SELECT GET_LOCK(%s, 30)', ['JOUP_QUEUE_INSTALL']]
        && $wpdb->calls[1] === ['SELECT RELEASE_LOCK(%s)', ['JOUP_QUEUE_INSTALL']]
        && $GLOBALS['cache_deletions'] === [['amsas_job_queue_schema_version', 'options'], ['notoptions', 'options'], ['alloptions', 'options']],
        'Exact global lock serializes installers, refreshes the version check, and releases after another host installed');
$wpdb->calls = []; $GLOBALS['versions'] = ['0.0.0', new RuntimeException('Injected version-read failure')];
try { JobQueueInstaller::install(); throw new LogicException('Installation failure hidden'); }
catch (RuntimeException $error) {
    check($error->getMessage() === 'Injected version-read failure'
            && count($wpdb->calls) === 2 && str_contains($wpdb->calls[1][0], 'RELEASE_LOCK'),
            'Installation failure propagates while finally releases the acquired lock');
}
foreach ([0, null] as $failure) {
    $wpdb->calls = []; $wpdb->acquireResult = $failure; $GLOBALS['versions'] = ['0.0.0'];
    try { JobQueueInstaller::install(); throw new LogicException('Unlocked installation allowed'); }
    catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), 'JOUP_QUEUE_INSTALL') && count($wpdb->calls) === 1,
                'Timeout or unavailable lock fails before schema installation and does not release an unowned lock');
    }
}
