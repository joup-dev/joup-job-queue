<?php

/**
 * Joup Queue
 *
 * Run inside WordPress: wp eval-file /var/www/plugin-tests/joup-queue/tests/scheduled-jobs-mysql.php
 * Creates and removes an isolated job table.
 *
 * File: scheduled-jobs-mysql.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require_once __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;

function checkScheduled(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
global $wpdb;
$prefix = $wpdb->prefix;
$original = WpJobQueueTables::job();
$wpdb->set_prefix('scheduled_test_' . bin2hex(random_bytes(5)) . '_');
$table = WpJobQueueTables::job();
try {
    if ($wpdb->query("CREATE TABLE {$table} LIKE {$original}") === false) { throw new RuntimeException($wpdb->last_error); }
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    foreach (['manager', 'runner', 'heartbeat'] as $kind) {
        require_once WP_PLUGIN_DIR . '/joup-job-queue/src/Server/Infrastructure/Persistence/Wp/Install/CurrentSchema/tables/joup_queue_' . $kind . '.php';
        $install = 'JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables\joup_queue_' . $kind;
        $install();
    }
    $repository = new WpJobRepository();
    $queue = new JobQueue('scheduled_test', $repository);
    $future = new DateTimeImmutable('+2 days', new DateTimeZone('UTC'));
    $delayed = $queue->createJob(1, 'test@example.test', ['path' => '/private/example.zip'], scheduledAt: $future);
    $ready = $queue->createJob(1, 'test@example.test');
    $expirySeconds = Settings::current()->getInt('default_job_expiration_hours') * 3600;
    checkScheduled($ready->expiresAt()->getTimestamp() - $ready->createdAt()->getTimestamp() === $expirySeconds,
        'Immediate Jobs expire after the configured number of hours');
    checkScheduled($delayed->expiresAt()->getTimestamp() - $future->getTimestamp() === $expirySeconds,
        'Scheduled Jobs expire the configured hours after their scheduled start');
    $explicitExpiry = $future->modify('+10 hours');
    $explicit = $queue->createJob(1, 'test@example.test', expiresAt: $explicitExpiry, scheduledAt: $future);
    checkScheduled($explicit->expiresAt()->getTimestamp() === $explicitExpiry->getTimestamp(),
        'An explicit expiry still overrides the hourly default');
    checkScheduled($delayed->scheduledAt()?->format('Y-m-d H:i:s') === $future->format('Y-m-d H:i:s')
            && $delayed->expiresAt() > $future, 'Future schedule is retained and default expiration follows the schedule');
    checkScheduled($queue->peekJob($delayed->token())?->scheduledAt()?->format('Y-m-d H:i:s') === $future->format('Y-m-d H:i:s'), 'Peek includes the schedule without loading the payload');
    $records = new \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository();
    $manager = $records->reserveManager(1, 900, [], 'system_cron', 'single_process');
    $runner = registerTestRunner($records, testQueueSetupForManager($manager, 'scheduled_test', 1, 1000, 60, 900, 0, microtime(true) + 60));
    checkScheduled($repository->pullJob('scheduled_test', $runner, 900)?->id() === $ready->id(), 'A future job at the head does not block an immediately runnable job');
    checkScheduled($repository->pullJob('scheduled_test', $runner, 900) === null, 'Future job remains pending and cannot be claimed early');
    $wpdb->query($wpdb->prepare("UPDATE {$table} SET scheduled_at = UTC_TIMESTAMP() WHERE id = %d", $delayed->id()));
    checkScheduled($repository->pullJob('scheduled_test', $runner, 900)?->id() === $delayed->id(), 'Job becomes claimable at its scheduled time');
    $expired = $repository->createJob('expired_claim', 1, 'test@example.test', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
    $wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = %d', $table, $expired->id()));
    checkScheduled($repository->pullJob('expired_claim', $runner, 900) === null, 'Expired waiting Jobs cannot be claimed');
    $utc = new DateTimeImmutable('+3 days', new DateTimeZone('UTC'));
    $zoned = $utc->setTimezone(new DateTimeZone('America/New_York'));
    $job = $queue->createJob(1, 'test@example.test', scheduledAt: $zoned);
    checkScheduled($job->scheduledAt()?->format('Y-m-d H:i:s') === $utc->format('Y-m-d H:i:s'), 'Non-UTC schedules are stored and returned in UTC');
    $past = $queue->createJob(1, 'test@example.test', scheduledAt: new DateTimeImmutable('-1 minute'));
    checkScheduled($repository->pullJob('scheduled_test', $runner, 900)?->id() === $past->id(), 'A past schedule is immediately runnable');
    try {
        $queue->createJob(1, 'test@example.test', expiresAt: $future, scheduledAt: $future);
        throw new LogicException('Invalid schedule accepted');
    } catch (InvalidArgumentException $error) {
        checkScheduled(true, 'Expiration at or before the schedule is rejected');
    }
    $batch = [];
    for ($i = 0; $i < 3; $i++) {
        $waiting = $queue->createJob(1, 'test@example.test');
        $batch[] = $waiting->id();
        $wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = %d', $table, $waiting->id()));
    }
    $unexpired = $queue->createJob(1, 'test@example.test');
    $wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE id = %d', $table, $ready->id()));
    checkScheduled($repository->expireJobs() === 3, 'Bulk expiry reports every overdue waiting Job');
    foreach ($batch as $id) {
        $row = $wpdb->get_row($wpdb->prepare('SELECT status, completed_at FROM %i WHERE id = %d', $table, $id), ARRAY_A);
        checkScheduled((int) $row['status'] === JobStatus::EXPIRED->code() && $row['completed_at'] !== null,
            'Bulk expiry records terminal status and completion time');
    }
    checkScheduled($queue->peekJob($ready->token())->status() === JobStatus::IN_PROGRESS
        && $queue->peekJob($unexpired->token())->status() === JobStatus::PENDING
        && $queue->peekJob($job->token())->status() === JobStatus::PENDING,
        'Bulk expiry preserves running Jobs and unexpired waiting/scheduled Jobs');
    checkScheduled($repository->expireJobs() === 0, 'Repeated expiry does not transition terminal Jobs again');
    $previousSettings = Settings::current();
    Settings::configure(Settings::fromArray(['history_retention_hours' => 2]));
    try {
        foreach ([JobStatus::COMPLETED, JobStatus::FAILED, JobStatus::EXPIRED] as $status) {
            foreach ([true, false] as $keep) {
                $record = $queue->createJob(1, 'test@example.test');
                $wpdb->update($table, ['status' => $status->code(),
                    'completed_at' => gmdate('Y-m-d H:i:s', time() - ($keep ? 1 : 3) * 3600),
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + ($keep ? -10 : 10) * 86400)], ['id' => $record->id()]);
                $repository->expireJobs();
                $exists = (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id = %d', $table, $record->id()));
                checkScheduled($exists === $keep, 'History retention uses completion time independently of expiry: ' . $status->name);
            }
        }
        foreach ([true, false] as $keep) {
            $historySetup = testQueueSetup($records, 'retention');
            $historyRunner = registerTestRunner($records, $historySetup);
            $records->finishRunner($historyRunner);
            $records->finishManager($historySetup->managerId);
            foreach ([WpJobQueueTables::manager() => $historySetup->managerId, WpJobQueueTables::runner() => $historyRunner] as $historyTable => $id) {
                $wpdb->update($historyTable, ['completed_at' => gmdate('Y-m-d H:i:s', time() - ($keep ? 1 : 3) * 3600)], ['id' => $id]);
            }
            $records->cleanupHistory(Settings::current()->getInt('history_retention_hours'));
            foreach ([WpJobQueueTables::manager() => $historySetup->managerId, WpJobQueueTables::runner() => $historyRunner] as $historyTable => $id) {
                $exists = (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id = %s', $historyTable, $id));
                checkScheduled($exists === $keep, 'Manager/Runner history uses the same two-hour retention as Jobs: ' . $historyTable);
            }
        }
        checkScheduled($wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::manager(), $manager)) === 'active'
            && $wpdb->get_var($wpdb->prepare('SELECT status FROM %i WHERE id = %s', WpJobQueueTables::runner(), $runner)) === 'active',
            'Shared retention preserves active Managers and Runners');
    } finally {
        Settings::configure($previousSettings);
    }

} finally {
    foreach ([WpJobQueueTables::job(), WpJobQueueTables::runner(), WpJobQueueTables::manager(), WpJobQueueTables::heartbeat()] as $cleanupTable) {
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $cleanupTable));
    }
    $wpdb->set_prefix($prefix);
}
