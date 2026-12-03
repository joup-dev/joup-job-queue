<?php

/**
 * Joup Queue
 *
 * Verify consumer fixtures own installation, execution controls, comparison and disposal.
 *
 * File: consumer-fixture-mysql.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

require_once __DIR__ . '/Support/JobQueueDatabaseFixture.php';
require_once __DIR__ . '/Support/JobQueueSchemaComparison.php';

use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;
use JOUP\Queue\Shared\JobProgress;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Tests\Support\JobQueueDatabaseFixture;
use JOUP\Queue\Tests\Support\JobQueueSchemaComparison;

/** Assert an observable fixture ownership or consumer API outcome. */
function checkConsumerFixture(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

global $wpdb;
$installed = $wpdb;
$shadow = new wpdb(DB_USER, DB_PASSWORD, $installed->get_var('SELECT DATABASE()'), DB_HOST);
$prefix = 'jq_consumer_' . bin2hex(random_bytes(6)) . '_';
$shadow->set_prefix($prefix);
$fixture = null;
try {
    $wpdb = $shadow;
    $fixture = new JobQueueDatabaseFixture();
    $queue = (new JobQueueFactory())->createQueue('consumer_fixture');
    $pending = $queue->createJob(1, 'fixture@example.invalid', ['test' => true], 2);
    try {
        new JobQueueDatabaseFixture();
        throw new LogicException('Existing fixture storage was accepted');
    } catch (RuntimeException $error) {
        checkConsumerFixture($queue->peekJob($pending->token()) !== null, 'Refused duplicate setup leaves existing Jobs untouched');
    }
    $running = $fixture->claim($queue);
    checkConsumerFixture($running?->id() === $pending->id() && $running->status() === JobStatus::IN_PROGRESS,
            'Fixture registers execution identities and claims a public API Job');
    $queue->updateJobProgress($running, new JobProgress(2, 1, 1));
    $fixture->finish($queue, $running, JobResult::failed('Fixture failure'));
    $finished = $queue->peekJob($pending->token());
    checkConsumerFixture($finished->progress()->successfulItems() === 1 && $finished->progress()->failedItems() === 1
            && $queue->getJobResult($pending->token())->errorMessage() === 'Fixture failure',
            'Consumer API exposes progress and outcomes saved through real ownership rules');
    checkConsumerFixture(JobQueueSchemaComparison::compare($shadow) === [], 'JobQueue compares its own schema without consumer table knowledge');
    checkConsumerFixture($wpdb === $shadow && $wpdb->prefix === $prefix, 'Schema comparison restores the calling database context');
    $tableJob = WpJobQueueTables::job();
    $shadow->query($shadow->prepare('ALTER TABLE %i ADD COLUMN fixture_unexpected INT DEFAULT NULL', $tableJob));
    try {
        $differences = JobQueueSchemaComparison::compare($shadow);
        checkConsumerFixture(count($differences) === 1 && str_contains($differences[0], 'fixture_unexpected'),
                'Owned schema comparison detects installed differences rather than comparing baseline to itself');
    } finally {
        $shadow->query($shadow->prepare('ALTER TABLE %i DROP COLUMN fixture_unexpected', $tableJob));
    }

    $fixture->removeFinishedJob($finished);
    checkConsumerFixture($queue->peekJob($pending->token()) === null, 'Fixture removes terminal history without exposing queue storage');
    $shadow->set_prefix('unrelated_');
    try {
        $fixture->close();
        throw new RuntimeException('Cleanup accepted a different prefix');
    } catch (LogicException $error) {
        checkConsumerFixture(true, 'Cleanup rejects changed database context');
    } finally {
        $shadow->set_prefix($prefix);
    }
    $fixture->close();
    $fixture->close();
    checkConsumerFixture($shadow->get_col($shadow->prepare('SHOW TABLES LIKE %s', $shadow->esc_like($prefix) . '%')) === [],
            'Repeated cleanup leaves no queue fixture tables');
} finally {
    try {
        $fixture?->close();
    } finally {
        $wpdb = $installed;
        $shadow->close();
    }
}
