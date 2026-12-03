<?php

/**
 * Joup Queue
 *
 * Own disposable queue storage and execution controls for consumer integration tests.
 *
 * File: JobQueueDatabaseFixture.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Tests\Support;

require_once (defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR . '/joup-job-queue' : dirname(__DIR__, 2) . '/plugin') . '/vendor/autoload.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;

/**
 * Test-only boundary: consumers own their tables and public API assertions;
 * this fixture owns queue installation, native storage and lifecycle controls.
 */
final class JobQueueDatabaseFixture {

    private readonly \wpdb $database;
    private readonly string $prefix;
    /** @var list<string> Tables created exclusively by this fixture. */
    private array $tables = [];
    /** @var array<string,string> Registered Runner identities by Queue. */
    private array $runners = [];
    private ?string $managerId = null;

    /**
     * Install CurrentSchema for the current disposable WordPress prefix.
     * Refuse existing queue tables; failed setup removes only fixture-owned tables.
     */
    public function __construct() {
        global $wpdb;
        $this->database = $wpdb;
        $this->prefix = $wpdb->prefix;
        if (!preg_match('/_[a-f0-9]{8,}_$/D', $this->prefix)) {
            throw new \InvalidArgumentException('Queue fixtures require a random disposable table prefix.');
        }
        $tables = [WpJobQueueTables::job(), WpJobQueueTables::manager(), WpJobQueueTables::runner(), WpJobQueueTables::heartbeat()];
        foreach ($tables as $table) {
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            $this->checkDatabase();
            if ($exists !== null) {
                throw new \RuntimeException('Queue fixture storage already exists.');
            }
        }
        $this->tables = $tables;
        try {
            if (!defined('JOUP_QUEUE_PLUGIN_VERSION')) {
                $header = get_file_data((defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR . '/joup-job-queue' : dirname(__DIR__, 2) . '/plugin') . '/joup-job-queue.php', ['Version' => 'Version']);
                define('JOUP_QUEUE_PLUGIN_VERSION', $header['Version']);
            }
            // Exercise the full installer without persisting a version in the caller's options.
            $version = static fn(): string => JOUP_QUEUE_PLUGIN_VERSION;
            // The real installer invalidates option caches. Preserve the caller's
            // WordPress context; consumers need not clone WordPress options just
            // to install disposable queue tables.
            $optionCache = [];
            foreach (['alloptions', 'notoptions', 'amsas_job_queue_schema_version'] as $key) {
                $found = false;
                $value = wp_cache_get($key, 'options', false, $found);
                $optionCache[$key] = [$found, $value];
            }
            add_filter('pre_option_amsas_job_queue_schema_version', $version);
            try {
                JobQueueInstaller::install(true);
            } finally {
                remove_filter('pre_option_amsas_job_queue_schema_version', $version);
                foreach ($optionCache as $key => [$found, $value]) {
                    if ($found) {
                        wp_cache_set($key, $value, 'options');
                    } else {
                        wp_cache_delete($key, 'options');
                    }
                }
            }
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /**
     * Claim the next eligible Job using real registration and transactional claiming.
     * @param JobQueue $queue Consumer Queue.
     * @return Job|null Assigned Job, or null before its schedule/when idle.
     */
    public function claim(JobQueue $queue): ?Job {
        $this->assertContext();
        $records = new WpProcessRegistrationRepository();
        $this->managerId ??= $records->reserveManager(1, 900, [], 'system_cron', 'single_process');
        if ($this->managerId === null) {
            throw new \RuntimeException('Could not register the fixture Manager.');
        }
        if (!isset($this->runners[$queue->name()])) {
            $assignment = new JobQueueRunnerSettings(bin2hex(random_bytes(16)), $queue->name(), microtime(true) + 3600, 5000, 60, 900);
            $this->runners[$queue->name()] = $records->createRunner($this->managerId, $assignment);
        }
        return (new WpJobRepository())->pullJob($queue->name(), $this->runners[$queue->name()], 900);
    }

    /**
     * Finish a claimed Job through the production persistence/ownership rules.
     * @param JobQueue $queue Consumer Queue.
     * @param Job $job Claimed identity.
     * @param JobResult $result Outcome reported by the consumer's worker.
     */
    public function finish(JobQueue $queue, Job $job, JobResult $result): void {
        $this->assertContext();
        $current = $queue->peekJob($job->token());
        if ($current === null || $current->runnerId() !== $job->runnerId()) {
            throw new \RuntimeException('The fixture no longer owns this Job.');
        }
        (new WpJobRepository())->finishJob($current->withResult($result));
    }

    /**
     * Resolve the production worker registered through the public Queue API.
     * @param JobQueue $queue Consumer Queue.
     * @return JobWorker Registered consumer worker.
     */
    public function worker(JobQueue $queue): JobWorker {
        $this->assertContext();
        return JobWorkerCatalog::instance()->find($queue->name())
                ?? throw new \RuntimeException('No worker is registered for this Queue.');
    }

    /**
     * Arrange a Job's creation time for consumer sorting tests without exposing storage.
     * @param Job $job Existing fixture Job.
     * @param \DateTimeImmutable $at Creation time in any timezone.
     */
    public function createdAt(Job $job, \DateTimeImmutable $at): void {
        $this->assertContext();
        $this->database->update(WpJobQueueTables::job(),
                ['created_at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')], ['id' => $job->id()], ['%s'], ['%d']);
        $this->checkDatabase();
    }

    /**
     * Simulate removal of retained terminal history; never delete an active Job.
     * @param Job $job Finished fixture Job.
     */
    public function removeFinishedJob(Job $job): void {
        $this->assertContext();
        $this->database->query($this->database->prepare(
                'DELETE FROM %i WHERE id = %d AND status IN (%d, %d, %d)',
                WpJobQueueTables::job(), $job->id(), JobStatus::COMPLETED->code(), JobStatus::FAILED->code(), JobStatus::EXPIRED->code()));
        $this->checkDatabase();
        if ($this->database->rows_affected !== 1) {
            throw new \RuntimeException('Only an existing terminal Job may be removed by this fixture.');
        }
    }

    /**
     * Drop only the tables owned by this fixture before the caller restores its prefix.
     * Attempt every drop even if one fails; repeated successful cleanup is harmless.
     */
    public function close(): void {
        $this->assertContext();
        $errors = [];
        foreach (array_reverse($this->tables) as $table) {
            if ($this->database->query($this->database->prepare('DROP TABLE IF EXISTS %i', $table)) === false) {
                $errors[] = $this->database->last_error;
            }
        }
        if ($errors !== []) {
            throw new \RuntimeException('Queue fixture cleanup failed: ' . implode('; ', $errors));
        }
        $this->tables = [];
    }

    /** Reject operations after the caller changes the active connection or prefix. */
    private function assertContext(): void {
        global $wpdb;
        if ($wpdb !== $this->database || $wpdb->prefix !== $this->prefix) {
            throw new \LogicException('Queue fixture database context changed before cleanup.');
        }
    }

    /** Report setup/control database failures rather than silently weakening a test. */
    private function checkDatabase(): void {
        if ($this->database->last_error !== '') {
            throw new \RuntimeException('Queue fixture database error: ' . $this->database->last_error);
        }
    }
}
