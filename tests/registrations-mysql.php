<?php

/**
 * Joup Queue
 *
 * Manager/runner persistence integration checks on isolated tables.
 * Run: wp --skip-plugins --skip-themes eval 'require "/var/www/plugin-tests/joup-queue/tests/registrations-mysql.php";'
 *
 * File: registrations-mysql.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require_once WP_PLUGIN_DIR . '/joup-job-queue/vendor/autoload.php';
require_once __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Server\Application\RunnerResult;
use JOUP\Queue\Server\Application\RunnerStatus;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

/**
 * Assert a real database registration outcome.
 */
function checkRegistrationDatabase(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}

/**
 * Assert a rejected operation without confusing it with a test failure.
 */
function rejectRegistrationOperation(callable $operation, string $message): void {
    try { $operation(); } catch (RuntimeException|InvalidArgumentException $error) {
        checkRegistrationDatabase(true, $message);
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $message);
}

global $wpdb;
$original = $wpdb;
$shadow = new wpdb(DB_USER, DB_PASSWORD, $original->get_var('SELECT DATABASE()'), DB_HOST);
$prefix = 'jq_records_' . bin2hex(random_bytes(5)) . '_';
$shadow->set_prefix($prefix);
$shadow->show_errors(false);
if (!defined('JOUP_QUEUE_PLUGIN_VERSION')) {
    $data = get_file_data(WP_PLUGIN_DIR . '/joup-job-queue/joup-job-queue.php', ['Version' => 'Version']);
    define('JOUP_QUEUE_PLUGIN_VERSION', $data['Version']);
}
$version = static fn() => JOUP_QUEUE_PLUGIN_VERSION;
add_filter('pre_option_amsas_job_queue_schema_version', $version);
$tables = [];
try {
    $wpdb = $shadow;
    $tables = [WpJobQueueTables::job(), WpJobQueueTables::manager(), WpJobQueueTables::runner(), WpJobQueueTables::heartbeat()];
    JobQueueInstaller::install(true);
    $actual = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
    $expected = $tables; sort($actual); sort($expected);
    checkRegistrationDatabase($actual === $expected, 'Full installer creates exactly job, manager, runner and heartbeat tables');
    JobQueueInstaller::install(true);
    checkRegistrationDatabase($wpdb->last_error === '', 'Repeated full installation succeeds');
    foreach ($tables as $table) {
        $columns = $wpdb->get_col($wpdb->prepare('SHOW FULL COLUMNS FROM %i', $table));
        $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
        $hasHeartbeatColumn = in_array('heartbeat_at', $columns, true);
        $hasHeartbeatIndex = in_array('heartbeat_at', array_column($indexes, 'Column_name'), true);
        $isHeartbeatTable = $table === WpJobQueueTables::heartbeat();
        checkRegistrationDatabase($wpdb->last_error === '' && $hasHeartbeatColumn === $isHeartbeatTable
                && $hasHeartbeatIndex === $isHeartbeatTable,
                'Only shared heartbeat storage has heartbeat timestamps and indexes: ' . $table);
    }
    $records = new WpProcessRegistrationRepository();
    $identity = ['process_pid' => 10001, 'host_id' => str_repeat('a', 64), 'process_start_id' => 'parent-start'];
    $manager = $records->reserveManager(1, 10, $identity);
    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i', WpJobQueueTables::manager()), ARRAY_A);
    checkRegistrationDatabase($manager !== null && count($rows) === 1 && $rows[0]['id'] === $manager
        && !array_key_exists('queue_name', $rows[0]) && !array_key_exists('server_id', $rows[0]),
        'One invocation creates one Manager record with no Queue or server grouping');
    checkRegistrationDatabase($records->reserveManager(1, 10, $identity) === null, 'Admission counts Manager records directly');
    rejectRegistrationOperation(fn() => $records->reserveManager(2, 10,
        ['process_pid' => 0, 'host_id' => 'invalid', 'process_start_id' => null]), 'Invalid Manager identity rolls back admission');
    $lock = 'joup_queue_parents_' . substr(hash('sha256', $wpdb->get_var('SELECT DATABASE()') . '.' . WpJobQueueTables::manager()), 0, 44);
    checkRegistrationDatabase((string) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock)) === '1'
        && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', WpJobQueueTables::manager())) === 1,
        'Admission lock is released on rejection and failure without partial Manager rows');
    $inline = $records->reserveManager(1, 120, [], 'wp_cron', 'single_process');
    checkRegistrationDatabase($inline !== null && $records->reserveManager(1, 120, [], 'wp_cron', 'single_process') === null,
        'WP-Cron Manager admission is independent of System Cron');
    $inlineRunner = registerTestRunner($records, testQueueSetupForManager($inline, 'alpha', 1, 10, 5, 120, 0, claimDeadline: microtime(true) + (20) - (0)));
    $inlineRow = $wpdb->get_row($wpdb->prepare('SELECT process_pid, host_id FROM %i WHERE id = %s', WpJobQueueTables::runner(), $inlineRunner), ARRAY_A);
    checkRegistrationDatabase($inlineRow['process_pid'] === null && $inlineRow['host_id'] === null, 'Inline Runners never register a web-server PID');
    $records->finishRunner($inlineRunner); $records->finishManager($inline);
    $assignment = testQueueSetupForManager($manager, 'alpha', 1, 5000, 1, 10, 2, claimDeadline: microtime(true) + (60) - (7));
    $runner = registerTestRunner($records, $assignment);
    checkRegistrationDatabase(abs($records->getRunnerSettings($runner)->claimDeadline - $assignment->claimDeadline) < 0.001,
        'Runner registration preserves the exact Manager-assigned cutoff across reload');
    $sibling = registerTestRunner($records, testQueueSetupForManager($manager, 'beta', 1, 5000, 1, 10, 2, claimDeadline: microtime(true) + (60) - (0)));
    $individual = new \JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings(
        bin2hex(random_bytes(16)), 'individual_assignment', microtime(true) + 30, 1000, 1, 10);
    checkRegistrationDatabase($records->createRunner($manager, $individual) === $individual->runnerId,
        'Manager-assigned individual Runner identity is preserved by registration');
    $previousErrors = $wpdb->suppress_errors(true);
    try {
        rejectRegistrationOperation(fn() => $records->createRunner($manager, $individual), 'Duplicate Runner identity cannot overwrite an existing registration');
    } finally { $wpdb->suppress_errors($previousErrors); }
    $records->finishRunner($individual->runnerId);
    $child = ['process_pid' => 10002, 'host_id' => $identity['host_id'], 'process_start_id' => 'child-start'];
    $records->recordChildProcess($runner, $child); $records->recordChildProcess($runner, $child);
    $records->recordChildProcess($sibling, array_replace($child, ['process_pid' => 10003, 'process_start_id' => null]));
    $runnerRows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE status = 'active' ORDER BY queue_name", WpJobQueueTables::runner()), ARRAY_A);
    checkRegistrationDatabase(array_unique(array_column($runnerRows, 'manager_id')) === [$manager]
        && array_column($runnerRows, 'queue_name') === ['alpha', 'beta'] && abs($records->getRunnerSettings($runner)->claimDeadline - $assignment->claimDeadline) < 0.001
        && $records->getRunnerSettings($manager) === null && $runnerRows[1]['process_start_id'] === null,
        'One Manager owns Runners for multiple Queues with independent execution assignments');
    rejectRegistrationOperation(fn() => $records->recordChildProcess($runner, array_replace($child, ['process_pid' => 20000])), 'Recorded child identity cannot be replaced');
    $records->heartbeatManager($manager);
    $records->reportRunnerStatus($runner, new RunnerStatus(RunnerStatus::WAITING_FOR_JOB, new DateTimeImmutable()));
    $records->reportRunnerResult($runner, RunnerResult::completed());
    checkRegistrationDatabase($records->getRunnerStatus($runner)?->state() === RunnerStatus::WAITING_FOR_JOB
        && $records->getRunnerResult($runner)?->isSuccessful() && $records->getRunnerHeartbeatAge($runner) !== null,
        'Runner status, results and health retain their own identity');
    $records->heartbeatManager($runner);
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT component_key FROM %i WHERE component_key = %s', WpJobQueueTables::heartbeat(), 'manager:' . $runner)) === null, 'Wrong-component heartbeat is ignored without a fallback lookup');
    $records->removeRunner($manager); $records->removeManager($runner);
    checkRegistrationDatabase($records->getRunnerSettings($runner) !== null, 'Role-specific deletion cannot remove another component');
    $unrelated = $records->reserveManager(2, 10, $identity);
    $other = registerTestRunner($records, testQueueSetupForManager($unrelated, 'gamma', 1, 5000, 1, 10, 2, claimDeadline: microtime(true) + (60) - (0)));
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE runner_id = %s', WpJobQueueTables::heartbeat(), $runner));
    checkRegistrationDatabase($records->getOrphanedChildren($identity['host_id']) === [], 'Fresh sibling activity keeps the shared Manager healthy');
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE manager_id = %s', WpJobQueueTables::heartbeat(), $manager));
    checkRegistrationDatabase(array_column($records->getOrphanedChildren($identity['host_id']), 'id') === [$runner], 'Orphan lookup selects only verified stale native Runners');
    $records->removeManager($manager);
    checkRegistrationDatabase(array_column($records->getOrphanedChildren($identity['host_id']), 'id') === [$runner]
        && $records->getRunnerSettings($other) !== null, 'Missing Manager leaves recoverable Runners without affecting another invocation');
    $records->finishRunner($runner); $records->finishRunner($sibling);
    $records->reportRunnerResult($other, RunnerResult::failed(new RuntimeException('Expected native runner failure')));
    $records->finishRunner($other); $records->finishManager($unrelated);
    $terminal = $wpdb->get_row($wpdb->prepare('SELECT status, completed_at, error_message FROM %i WHERE id = %s', WpJobQueueTables::runner(), $other), ARRAY_A);
    checkRegistrationDatabase($terminal['status'] === 'failed' && $terminal['completed_at'] !== null
        && $terminal['error_message'] === 'Expected native runner failure' && $records->getRunnerSettings($other) === null,
        'Terminal diagnostics are retained and completed Runner IDs cannot be replayed');
    $records->reportRunnerStatus($other, new RunnerStatus(RunnerStatus::PROCESSING_JOB, new DateTimeImmutable()));
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::runner(), $other)) === 'failed', 'Best-effort reports cannot revive a finished Runner');
    $records->finishRunner($other);
    checkRegistrationDatabase($records->getOrphanedChildren($identity['host_id']) === [], 'Retained history never becomes an orphan process target');
    $active = $records->reserveManager(1, 10, $identity);
    checkRegistrationDatabase($active !== null, 'Terminal Manager history does not consume admission');
    foreach ([WpJobQueueTables::runner(), WpJobQueueTables::manager()] as $table) {
        $wpdb->query($wpdb->prepare("UPDATE %i SET completed_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE status <> 'active'", $table));
    }
    $staleInline = $records->reserveManager(1, 10, [], 'wp_cron', 'single_process');
    $staleRunner = registerTestRunner($records, testQueueSetupForManager($staleInline, 'inline', 1, 10, 1, 10, 0, claimDeadline: microtime(true) + (20) - (0)));
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE runner_id = %s', WpJobQueueTables::heartbeat(), $staleRunner));
    $records->cleanupHistory(24);
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::runner(), $staleRunner)) === 'active', 'Waiting inline Runner stays active with a healthy Manager');
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE manager_id = %s', WpJobQueueTables::heartbeat(), $staleInline));
    $records->cleanupHistory(24);
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::runner(), $staleRunner)) === 'failed'
        && $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::manager(), $staleInline)) === 'failed', 'Stale single-process invocation fails its Manager and active Runners');
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id = %s', WpJobQueueTables::runner(), $other)) === null
        && $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id = %s', WpJobQueueTables::manager(), $active)) !== null, 'Retention removes terminal history and preserves active Managers');
    $native = $records->reserveManager(1, 10, $identity, 'system_cron', 'multi_process');
    $nativeRunner = registerTestRunner($records, testQueueSetupForManager($native, 'native', 1, 10, 1, 10, 0, claimDeadline: microtime(true) + (20) - (0)));
    $records->recordChildProcess($nativeRunner, ['process_pid' => 10005, 'host_id' => $identity['host_id'], 'process_start_id' => 'cleanup-child']);
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE component_key = %s', WpJobQueueTables::heartbeat(), 'manager:' . $native));
    $records->cleanupHistory(24);
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::manager(), $native)) === 'active', 'Fresh Runner activity keeps its Manager healthy');
    $wpdb->query($wpdb->prepare('UPDATE %i SET heartbeat_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE manager_id = %s', WpJobQueueTables::heartbeat(), $native));
    $records->cleanupHistory(24);
    checkRegistrationDatabase($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::manager(), $native)) === 'failed'
        && $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::runner(), $nativeRunner)) === 'active', 'Native Manager timeout preserves independent Runner recovery');
    checkRegistrationDatabase($records->reserveManager(1, 10, $identity, 'system_cron', 'multi_process') !== null, 'Failed native Manager releases admission capacity');
    checkRegistrationDatabase(array_column($records->getOrphanedChildren($identity['host_id']), 'id') === [$nativeRunner], 'Stale native Runner remains available for identity-checked recovery');
    $hiddenManager = WpJobQueueTables::manager() . '_unavailable';
    $hiddenRunner = WpJobQueueTables::runner() . '_unavailable';
    $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i, %i TO %i',
        WpJobQueueTables::manager(), $hiddenManager, WpJobQueueTables::runner(), $hiddenRunner));
    $previousErrors = $wpdb->suppress_errors(true);
    try {
        $records->heartbeatManager($active);
        $records->heartbeatRunner($runner, new DateTimeImmutable());
        $records->reportRunnerStatus($runner, new RunnerStatus(RunnerStatus::WAITING_FOR_JOB, new DateTimeImmutable()));
        $records->reportRunnerResult($runner, RunnerResult::completed());
        $records->finishRunner($runner);
        $records->finishManager($active);
        checkRegistrationDatabase(true, 'All Manager/Runner reporting methods return after database errors');
        rejectRegistrationOperation(fn() => $records->getRunnerSettings($runner), 'Assignment reads still propagate database errors');
    } finally {
        $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i, %i TO %i',
            $hiddenManager, WpJobQueueTables::manager(), $hiddenRunner, WpJobQueueTables::runner()));
        $wpdb->suppress_errors($previousErrors);
    }
} finally {
    foreach ($tables as $table) { $shadow->query($shadow->prepare('DROP TABLE IF EXISTS %i', $table)); }
    $wpdb = $original;
    remove_filter('pre_option_amsas_job_queue_schema_version', $version);
    $shadow->close();
}
