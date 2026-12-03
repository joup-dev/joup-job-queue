<?php
/**
 * Joup Queue
 *
 * Heartbeat hierarchy integration tests.
 *
 * File: heartbeat-mysql.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require_once WP_PLUGIN_DIR . '/joup-job-queue/vendor/autoload.php';
require_once __DIR__ . '/fixtures/process-registrations.php';
require_once __DIR__ . '/fixtures/heartbeat-clock.php';
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Shared\{JobProgress, JobStatus, JobResult};
use JOUP\Queue\Server\Application\{RunnerStatus};
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\{WpHeartbeatRepository, WpJobRepository, WpProcessRegistrationRepository};
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

/**
 * Assert actual database behavior on isolated component tables.
 */
function checkHeartbeat(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
global $wpdb;
$original = $wpdb;
$shadow = new wpdb(DB_USER, DB_PASSWORD, $original->get_var('SELECT DATABASE()'), DB_HOST);
$shadow->set_prefix('jq_heartbeat_' . bin2hex(random_bytes(5)) . '_');
if (!defined('JOUP_QUEUE_PLUGIN_VERSION')) {
    $metadata = get_file_data(WP_PLUGIN_DIR . '/joup-job-queue/joup-job-queue.php', ['Version' => 'Version']);
    define('JOUP_QUEUE_PLUGIN_VERSION', $metadata['Version']);
}
$version = static fn() => JOUP_QUEUE_PLUGIN_VERSION;
add_filter('pre_option_amsas_job_queue_schema_version', $version);
$tables = [];
try {
    $wpdb = $shadow;
    $tables = [WpJobQueueTables::job(), WpJobQueueTables::runner(), WpJobQueueTables::manager(), WpJobQueueTables::heartbeat()];
    JobQueueInstaller::install(true);
    $records = new WpProcessRegistrationRepository();
    $jobs = new WpJobRepository();
    $queue = new JobQueue('hierarchy', $jobs);
    $manager = $records->reserveManager(1, 10, [], 'system_cron', 'single_process');
    $assignment = testQueueSetupForManager($manager, 'hierarchy', 1, 1000, 1, 10, 0, claimDeadline: microtime(true) + (60) - (0));
    $heartbeatTable = WpJobQueueTables::heartbeat();
    $hiddenHeartbeat = $heartbeatTable . '_unavailable';
    $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $heartbeatTable, $hiddenHeartbeat));
    $previousErrors = $wpdb->suppress_errors(true);
    try {
        try {
            registerTestRunner($records, $assignment);
            throw new LogicException('Missing heartbeat storage was ignored');
        } catch (RuntimeException $error) {
            checkHeartbeat(str_contains($error->getMessage(), 'Heartbeat database error')
                && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', WpJobQueueTables::runner())) === 0,
                'Failed initial heartbeat rolls back the Runner registration');
        }
    } finally {
        $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $hiddenHeartbeat, $heartbeatTable));
        $wpdb->suppress_errors($previousErrors);
    }
    $runner = registerTestRunner($records, $assignment);
    $queued = $queue->createJob(1, 'test@example.test', totalItems: 2);
    $job = $jobs->pullJob('hierarchy', $runner, 10);
    checkHeartbeat($job?->id() === $queued->id(), 'Job claim creates its own hierarchy heartbeat');
    $tableHeartbeat = WpJobQueueTables::heartbeat();
    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY component_key', $tableHeartbeat), OBJECT_K);
    checkHeartbeat(count($rows) === 3 && $rows['manager:' . $manager]->runner_id === null
        && $rows['manager:' . $manager]->job_id === null && $rows['runner:' . $runner]->job_id === null
        && $rows['job:' . $job->id()]->manager_id === $manager && $rows['job:' . $job->id()]->runner_id === $runner,
        'Manager, Runner and Job each own one row with the correct nullable hierarchy');
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND)', $tableHeartbeat));
    $records->heartbeatManager($manager);
    $records->reportRunnerStatus($runner, new RunnerStatus(RunnerStatus::PROCESSING_JOB, new DateTimeImmutable('now', new DateTimeZone('UTC'))));
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE component_key = %s', $tableHeartbeat, 'runner:' . $runner));
    $queriesBefore = $wpdb->num_queries;
    $records->heartbeatRunner($runner, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    checkHeartbeat($wpdb->num_queries === $queriesBefore + 1 && str_contains($wpdb->last_query, 'INSERT INTO'),
        'Routine Runner heartbeat uses one shared-table upsert without component state operations');
    $sameTime = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $records->heartbeatRunner($runner, $sameTime);
    $queriesBefore = $wpdb->num_queries;
    $records->heartbeatRunner($runner, $sameTime);
    checkHeartbeat($wpdb->num_queries === $queriesBefore + 1,
        'Same-second unchanged heartbeat performs no fallback lookup');
    $GLOBALS['job_heartbeat_clock'] = \time() + JobQueueServerSettings::current()->getInt('heartbeat_interval_seconds');
    $ownBefore = $wpdb->get_col($wpdb->prepare('SELECT heartbeat_at FROM %i WHERE job_id IS NULL ORDER BY component_key', $tableHeartbeat));
    $jobs->pulseJob($job);
    $jobs->updateJobProgress($job, new JobProgress(2, 1));
    foreach ([WpJobQueueTables::manager(), WpJobQueueTables::runner(), WpJobQueueTables::job()] as $componentTable) {
        checkHeartbeat((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE heartbeat_at IS NOT NULL', $componentTable)) === 0,
            'Heartbeat reports leave legacy component timestamps empty: ' . $componentTable);
    }
    checkHeartbeat($jobs->peekJob($job->token())->heartbeatAt() !== null
        && $jobs->getJob($job->token())['job']->heartbeatAt() !== null
        && $jobs->peekQueue('hierarchy')[0]->heartbeatAt() !== null,
        'Job metadata reads the shared heartbeat table');
    $ownAfter = $wpdb->get_col($wpdb->prepare('SELECT heartbeat_at FROM %i WHERE job_id IS NULL ORDER BY component_key', $tableHeartbeat));
    checkHeartbeat($ownBefore === $ownAfter && $records->getRunnerHeartbeatAge($runner) < 10,
        'Job activity keeps its Runner healthy without writing either parent heartbeat');
    $records->cleanupHistory(24);
    checkHeartbeat($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::manager(), $manager)) === 'active'
        && $records->reserveManager(1, 10, [], 'system_cron', 'single_process') === null,
        'Fresh Job activity keeps the Manager active and its admission slot occupied');
    checkHeartbeat((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tableHeartbeat)) === 3,
        'Repeated reports update component rows rather than append history');
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE job_id = %d', $tableHeartbeat, $job->id()));
    checkHeartbeat($jobs->recoverStaleJobs() === 1, 'Job recovery uses the shared Job heartbeat');
    $replacement = registerTestRunner($records, $assignment);
    $retry = $jobs->pullJob('hierarchy', $replacement, 10);
    checkHeartbeat($retry?->id() === $job->id() && $retry->retryCount() === 1,
        'A retry adopts its new Runner hierarchy using the same Job component key');
    $GLOBALS['job_heartbeat_clock'] += JobQueueServerSettings::current()->getInt('heartbeat_interval_seconds');
    $jobs->pulseJob($job);
    checkHeartbeat($wpdb->get_var($wpdb->prepare('SELECT runner_id FROM %i WHERE job_id = %d', $tableHeartbeat, $job->id())) === $replacement,
        'A stale heartbeat is ignored without overwriting the replacement attempt');
    $records->heartbeatManager($manager);
    $jobs->finishJob($retry->withResult(JobResult::completed()));
    checkHeartbeat($wpdb->get_var($wpdb->prepare('SELECT component_key FROM %i WHERE job_id = %d', $tableHeartbeat, $job->id())) === null,
        'Job completion removes its heartbeat so it cannot extend parent health');
    $records->finishRunner($runner); $records->finishRunner($replacement); $records->finishManager($manager);
    $queriesBefore = $wpdb->num_queries;
    $records->heartbeatRunner($runner, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    checkHeartbeat($wpdb->num_queries === $queriesBefore + 1,
        'An inactive Runner heartbeat returns without a fallback lookup');
    checkHeartbeat((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tableHeartbeat)) === 0,
        'Finishing all components removes their heartbeat rows');
    $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $tableHeartbeat), ARRAY_A);
    $indexNames = array_unique(array_column($indexes, 'Key_name'));
    checkHeartbeat(count($indexNames) === 6, 'Stable component primary key and all five hierarchy/time indexes exist');
} finally {
    foreach ($tables as $table) { $shadow->query($shadow->prepare('DROP TABLE IF EXISTS %i', $table)); }
    $wpdb = $original;
    remove_filter('pre_option_amsas_job_queue_schema_version', $version);
    $shadow->close();
}
