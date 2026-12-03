<?php

/**
 * Joup Queue
 *
 * Live status query checks using isolated tables and the actual installer.
 * Run: wp --skip-plugins --skip-themes eval 'require "/var/www/plugin-tests/joup-queue/tests/status-mysql.php";'
 *
 * File: status-mysql.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require_once WP_PLUGIN_DIR . '/joup-job-queue/vendor/autoload.php';
require_once __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Server\Application\RunnerResult;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Query\WpJobQueueStatusQuery;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

/**
 * Assert live monitoring semantics against the database.
 */
function checkLiveStatus(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}

global $wpdb;
$statusDatabase = $wpdb;
$shadow = new wpdb(DB_USER, DB_PASSWORD, $statusDatabase->get_var('SELECT DATABASE()'), DB_HOST);
$shadow->set_prefix('jq_status_' . bin2hex(random_bytes(5)) . '_');
if (!defined('JOUP_QUEUE_PLUGIN_VERSION')) {
    $metadata = get_file_data(WP_PLUGIN_DIR . '/joup-job-queue/joup-job-queue.php', ['Version' => 'Version']);
    define('JOUP_QUEUE_PLUGIN_VERSION', $metadata['Version']);
}
$versionFilter = static fn() => JOUP_QUEUE_PLUGIN_VERSION;
add_filter('pre_option_amsas_job_queue_schema_version', $versionFilter);
$tables = [];
try {
    $wpdb = $shadow;
    $tables = [WpJobQueueTables::job(), WpJobQueueTables::manager(), WpJobQueueTables::runner(), WpJobQueueTables::heartbeat()];
    JobQueueInstaller::install(true);
    $query = new WpJobQueueStatusQuery();
    $empty = $query->getStatus();
    checkLiveStatus(array_sum($empty->counts) === 0 && $empty->jobs === [] && $empty->runners === [], 'Empty status returns zero counts and empty lists');
    $queue = new JobQueue('status_test', new WpJobRepository());
    for ($i = 0; $i < 55; $i++) { $queue->createJob(1, 'status@example.invalid', ['private' => str_repeat('x', 1000)]); }
    $scheduled = $queue->createJob(1, 'status@example.invalid', scheduledAt: new DateTimeImmutable('+1 day', new DateTimeZone('UTC')));
    foreach (['running' => 10, 'completed' => 20, 'failed' => 30, 'expired' => 40] as $name => $status) {
        $job = $queue->createJob(1, 'status@example.invalid');
        $wpdb->update(WpJobQueueTables::job(), ['status' => $status, 'error_message' => $name === 'failed' ? str_repeat('e', 3000) : null], ['id' => $job->id()]);
    }
    $overdue = $queue->createJob(1, 'status@example.invalid');
    $wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = %d', WpJobQueueTables::job(), $overdue->id()));
    $records = new WpProcessRegistrationRepository();
    $managers = $records->reserveManager(1, 20);
    $runner = registerTestRunner($records, testQueueSetupForManager($managers, 'status_test', 1, 10, 1, 20, 0, claimDeadline: microtime(true) + (60) - (0)));
    $records->reportRunnerResult($runner, RunnerResult::completed());
    $wpdb->update(WpJobQueueTables::job(), ['runner_id' => $runner], ['status' => 20]);
    $snapshot = $query->getStatus();
    $completed = array_values(array_filter($snapshot->jobs, static fn(array $row) => (int) $row['status'] === 20))[0];
    checkLiveStatus($completed['runner_id'] === $runner, 'Recent completed jobs expose their retained runner ID');
    checkLiveStatus($snapshot->counts === ['pending' => 56, 'scheduled' => 1, 'running' => 1, 'completed' => 1, 'failed' => 1, 'expired' => 1], 'Counts cover all stored jobs and distinguish future schedules from pending work');
    checkLiveStatus(count($snapshot->jobs) === 50 && (int) $snapshot->jobs[0]['id'] === $overdue->id(), 'Recent job list is bounded and ordered newest first');
    $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
    checkLiveStatus(!str_contains($encoded, 'private') && !array_key_exists('data', $snapshot->jobs[0])
            && !array_key_exists('result', $snapshot->jobs[0]) && !array_key_exists('runner_result', $snapshot->runners[0]), 'Snapshots exclude job inputs, results and complete runner exception payloads');
    $failure = array_values(array_filter($snapshot->jobs, static fn(array $row) => (int) $row['status'] === 30))[0];
    checkLiveStatus(strlen($failure['error_message']) === 2000 && $snapshot->runners[0]['error_message'] === null, 'Diagnostic text is bounded and successful runner results do not display a null error');
    checkLiveStatus((int) $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %d', WpJobQueueTables::job(), $overdue->id())) === 0,
            'Monitoring an overdue pending job never expires or otherwise changes it');
    $records->reportRunnerResult($runner, RunnerResult::failed(new RuntimeException('Expected runner failure')));
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE runner_id IS NOT NULL', WpJobQueueTables::heartbeat()));
    $snapshot = $query->getStatus();
    checkLiveStatus((int) $snapshot->runners[0]['is_stale'] === 1 && $snapshot->runners[0]['error_message'] === 'Expected runner failure', 'Stale registration health and runner errors are included without loading exception traces');
    $records->removeRunner($runner);
    $records->removeManager($managers);
    $afterCleanup = $query->getStatus();
    $completed = array_values(array_filter($afterCleanup->jobs, static fn(array $row) => (int) $row['status'] === 20))[0];
    checkLiveStatus($completed['runner_id'] === $runner, 'Runner identity remains visible after registration cleanup');
    $inline = $records->reserveManager(1, 120, [], 'wp_cron', 'single_process');
    $inlineRunner = registerTestRunner($records, testQueueSetupForManager($inline, 'status_test', 1, 10, 5, 120, 0, claimDeadline: microtime(true) + (20) - (0)));
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE) WHERE runner_id = %s', WpJobQueueTables::heartbeat(), $inlineRunner));
    $inlineSnapshot = $query->getStatus();
    checkLiveStatus((int) $inlineSnapshot->runners[0]['is_stale'] === 0,
        'Waiting inline Runners are not independently flagged as stale');
    checkLiveStatus((int) $inlineSnapshot->runners[0]['is_wp_cron'] === 1
        && $inlineSnapshot->runners[0]['process_pid'] === null && $inlineSnapshot->managers[0]['process_pid'] === null,
        'Inline execution is identified through its manager without inventing native PIDs');
    $records->finishRunner($inlineRunner); $records->finishManager($inline);
    $active = $records->reserveManager(1, 20);
    $wpdb->query($wpdb->prepare('UPDATE %i SET created_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = %s', WpJobQueueTables::manager(), $inline));
    $retained = $query->getStatus();
    checkLiveStatus($retained->managers[0]['id'] === $active
        && $retained->managers[1]['status'] === 'finished' && $retained->managers[1]['completed_at'] !== null
        && $retained->runners[0]['status'] === 'finished',
        'Snapshots put active managers first and retain recent terminal manager/runner diagnostics');
    foreach ([WpJobQueueTables::manager(), WpJobQueueTables::runner()] as $table) {
        $wpdb->query($wpdb->prepare("UPDATE %i SET completed_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE status <> 'active'", $table));
    }
    $retained = $query->getStatus();
    checkLiveStatus(count($retained->managers) === 1 && $retained->runners === [],
        'Status lists hide history beyond the configured retention without hiding active registrations');

    $timezoneFilter = static fn() => 'America/New_York';
    add_filter('pre_option_timezone_string', $timezoneFilter);
    try {
        $local = $query->getStatus();
        $stored = $wpdb->get_var($wpdb->prepare('SELECT created_at FROM %i WHERE id = %d', WpJobQueueTables::job(), $local->jobs[0]['id']));
        $expected = (new DateTimeImmutable($stored, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d H:i:s');
        checkLiveStatus($local->jobs[0]['created_at'] === $expected, 'UTC timestamps display in the configured site timezone');
    } finally {
        remove_filter('pre_option_timezone_string', $timezoneFilter);
    }
} finally {
    foreach ($tables as $table) { $shadow->query($shadow->prepare('DROP TABLE IF EXISTS %i', $table)); }
    $wpdb = $statusDatabase;
    remove_filter('pre_option_amsas_job_queue_schema_version', $versionFilter);
    $shadow->close();
}
