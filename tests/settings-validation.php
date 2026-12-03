<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: settings-validation.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Application\Settings\{JobQueueServerSettings, JobQueueRunnerSettings};
use JOUP\Queue\Server\Adapter\JobQueueWpCliAdapter;

function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
function rejects(callable $create, string $message): void {
    try { $create(); } catch (InvalidArgumentException $error) { check($error->getMessage() !== '', $message); return; }
    throw new RuntimeException('Expected InvalidArgumentException: ' . $message);
}
check(!JobQueueServerSettings::fromArray([])->getBool('wp_cron_enabled'), 'WP-Cron is disabled by default');
check(JobQueueServerSettings::fromArray(['wp_cron_enabled' => true])->getBool('wp_cron_enabled'), 'WP-Cron can be explicitly enabled');
$runner = ['runnerId' => 'opaque assigned identity', 'queueName' => ' Example ',
    'claimDeadline' => microtime(true) + 55, 'pollIntervalMs' => 1000, 'heartbeatIntervalSeconds' => 30, 'jobTimeout' => 900];
$r = new JobQueueRunnerSettings(...$runner);
check($r->runnerId === $runner['runnerId'] && $r->queueName === 'example',
    'Individual assignments preserve opaque IDs and normalize Queue names');
foreach (['pollIntervalMs' => [0, 60001],
    'heartbeatIntervalSeconds' => [0, 3601], 'jobTimeout' => [0, 86401]] as $key => $badValues) {
    foreach ($badValues as $bad) {
        rejects(fn() => new JobQueueRunnerSettings(...array_replace($runner, [$key => $bad])), 'Runner rejects invalid ' . $key . '=' . $bad);
    }
}
foreach ([0, -1, INF, NAN] as $deadline) {
    rejects(fn() => new JobQueueRunnerSettings(...array_replace($runner, ['claimDeadline' => $deadline])), 'Runner rejects invalid absolute cutoff');
}
foreach (['processes' => [0, 65], 'termination_grace_seconds' => [-1, 61]] as $key => $badValues) {
    foreach ($badValues as $bad) {
        rejects(fn() => JobQueueServerSettings::fromArray([$key => $bad]), 'Manager configuration rejects invalid ' . $key);
    }
}
foreach ([10, 11] as $heartbeat) {
    rejects(fn() => new JobQueueRunnerSettings(...array_replace($runner, ['heartbeatIntervalSeconds' => $heartbeat, 'jobTimeout' => 10])), 'Runner rejects heartbeat at or beyond timeout');
}
foreach (['', 'bad name', 'café'] as $name) {
    rejects(fn() => new JobQueueRunnerSettings(...array_replace($runner, ['queueName' => $name])), 'Runner rejects invalid queue assignment');
}
foreach (['runtime_seconds', 'processes', 'queue_name', 'wp_cron_enabled'] as $key) {
    rejects(fn() => JobQueueServerSettings::fromArray([$key => null]), 'Server rejects explicit null instead of replacing it with a default: ' . $key);
}
rejects(fn() => JobQueueServerSettings::fromArray(['runtime_seconds' => 0]), 'Server rejects invalid values on creation');
rejects(fn() => JobQueueServerSettings::fromArray(['heartbeat_interval_seconds' => 30, 'job_timeout' => 30]), 'Server rejects invalid heartbeat relationship');
$minimum = new JobQueueRunnerSettings(...array_replace($runner, ['pollIntervalMs' => 10, 'heartbeatIntervalSeconds' => 1, 'jobTimeout' => 10]));
$maximum = JobQueueServerSettings::fromArray(['processes' => 64, 'termination_grace_seconds' => 60]);
check($minimum->pollIntervalMs === 10 && $maximum->getInt('processes') === 64, 'Supported boundary settings remain valid');

define('JOUP_QUEUE_PLATFORM', 'wp');

// Invalid persisted settings may remain visible in the admin UI, but cannot start CLI work.
function get_option($key, $default = null) { return $key === 'amsas_jobqueue_settings' ? ['queue_name' => 'example', 'processes' => 0] : $default; }
$log = tempnam(sys_get_temp_dir(), 'queue-settings-validation-'); $oldLog = ini_set('error_log', $log);
try {
    $method = new ReflectionMethod(JobQueueWpCliAdapter::class, 'getSettings');
    rejects(fn() => $method->invoke(new JobQueueWpCliAdapter(), [], []), 'CLI rejects invalid saved settings instead of running default queues');
} finally { ini_set('error_log', $oldLog); unlink($log); }

// Database loading must pass through the same runner constructor before work starts.
define('ARRAY_A', 'ARRAY_A');
$wpdb = new class {
    public string $prefix = 'fixture_', $last_error = '';
    public function prepare(string $query, mixed ...$args): string { return $query; }
    public function get_row(string $query, string $output): array {
        return ['id' => 'opaque-registration', 'queue_name' => 'example', 'claim_deadline' => 0,
            'poll_interval_ms' => 1000, 'heartbeat_interval_seconds' => 30, 'job_timeout' => 900];
    }
};
rejects(fn() => (new \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository())
        ->getRunnerSettings('opaque-registration'), 'Invalid persisted runner settings are rejected during object creation');

check(JobQueueServerSettings::fromArray([])->getString('log_file') === '', 'Log File defaults to WordPress logging');
check(JobQueueServerSettings::fromArray(['log_file' => '/home/example/logs/joup-queue.log'])->toPersistentArray()['log_file'] === '/home/example/logs/joup-queue.log', 'Absolute Log File is retained in persistent settings');
rejects(fn() => JobQueueServerSettings::fromArray(['log_file' => 'relative.log']), 'Log File rejects relative paths');

check(JobQueueServerSettings::fromArray(['history_retention_hours' => 2])->getInt('history_retention_hours') === 2,
    'Shared history retention accepts whole hours');
foreach ([0, 721, '1.5'] as $invalidRetention) {
    rejects(fn() => JobQueueServerSettings::fromArray(['history_retention_hours' => $invalidRetention]),
        'Shared history retention rejects invalid hours');
}
rejects(fn() => JobQueueServerSettings::fromArray(['job_history_retention_days' => 5]), 'Removed Job-only retention is no longer a configuration setting');

check(JobQueueServerSettings::fromArray([])->getInt('default_job_expiration_hours') === 1,
    'Job Expiry defaults to one hour');
foreach ([0, '0.5', 25] as $invalidExpiry) {
    rejects(fn() => JobQueueServerSettings::fromArray(['default_job_expiration_hours' => $invalidExpiry]),
        'Job Expiry rejects invalid whole hours');
}

check(JobQueueServerSettings::fromArray(['default_job_expiration_hours' => 24])->getInt('default_job_expiration_hours') === 24,
    'Job Expiry accepts the maximum of 24 hours');
foreach ([0, 10] as $retryLimit) {
    check(JobQueueServerSettings::fromArray(['retry_limit' => $retryLimit])->getInt('retry_limit') === $retryLimit,
        'Timeout Retry Limit accepts boundary ' . $retryLimit);
}
rejects(fn() => JobQueueServerSettings::fromArray(['retry_limit' => 11]), 'Timeout Retry Limit rejects values above 10');
