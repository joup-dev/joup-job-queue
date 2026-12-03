<?php

// Custom queue tables require direct SQL; workers must read live state for claims, retries and completion.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Joup Queue
 *
 * File: WpJobRepository.php
 *
 * Copyright John Upchurch
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository;

use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\Normalize;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Shared\JobPayload;
use JOUP\Queue\Shared\JobProgress;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;

/**
 * Persist Job metadata, payloads and results, with atomic claims and ownership checks.
 */
final class WpJobRepository implements JobRepository {

    private const DATABASE_DATE_FORMAT = '!Y-m-d H:i:s';

    /**
     * @var array<string,true> Queues whose last claim found no due pending row.
     */
    private array $idleQueues = [];

    /**
     * Create job.
     *
     * @param string $type Type identifier.
     * @param int $ownerUserId Owner user id.
     * @param string $ownerEmail Owner email.
     * @param JobPayload $payload Application input.
     * @param JobProgress $progress Initial item counts.
     * @param \DateTimeImmutable|null $expiresAt Expires at.
     * @param \DateTimeImmutable|null $scheduledAt Earliest execution time.
     * @return Job Created job metadata with its initial application state.
     */
    public function createJob(
            string $type,
            int $ownerUserId,
            string $ownerEmail,
            JobPayload $payload,
            JobProgress $progress,
            ?\DateTimeImmutable $expiresAt = null,
            ?\DateTimeImmutable $scheduledAt = null
    ): Job {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $ownerEmail = \trim($ownerEmail);
            if ($ownerUserId <= 0 || !\is_email($ownerEmail)) {
                throw new \InvalidArgumentException('Invalid job properties.');
            }

            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $scheduledAt = $scheduledAt?->setTimezone(new \DateTimeZone('UTC'));
            $expirationBase = $scheduledAt !== null && $scheduledAt > $now ? $scheduledAt : $now;
            $expiresAt ??= $expirationBase->add(new \DateInterval('PT' . JobQueueServerSettings::current()->getInt('default_job_expiration_hours') . 'H'));
            $expiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
            if ($scheduledAt !== null && $expiresAt->format('Y-m-d H:i:s') <= $scheduledAt->format('Y-m-d H:i:s')) {
                throw new \InvalidArgumentException('Queue job expiration must be later than its scheduled time.');
            }
            if ($expiresAt <= $now) {
                throw new \InvalidArgumentException('Queue job expiration must be in the future.');
            }

            try {
                $jsonData = \json_encode($payload->data(), JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                \JOUP\Queue\Shared\Debug::exception($error, __METHOD__);
                throw new \InvalidArgumentException('Job data must be JSON encodable.', 0, $error);
            }

            $jobToken = \bin2hex(\random_bytes(32));
            $row = [
                'job_token' => $jobToken,
                'type' => $type,
                'data' => $jsonData,
                'status' => JobStatus::PENDING->code(),
                'owner_user_id' => $ownerUserId,
                'owner_email' => $ownerEmail,
                'total_items' => $progress->totalItems(),
                'successful_items' => $progress->successfulItems(),
                'failed_items' => $progress->failedItems(),
                'created_at' => $now->format('Y-m-d H:i:s'),
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                'retry_count' => 0,
                'retry_limit' => JobQueueServerSettings::current()->getInt('retry_limit'),
                'scheduled_at' => $scheduledAt?->format('Y-m-d H:i:s'),
            ];
            // INSERT obtains the database's normal exclusive lock for the new row.
            $inserted = $wpdb->insert(WpJobQueueTables::job(), $row,
                    ['%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s']
            );

            if ($inserted !== 1) {
                throw new \RuntimeException('Failed to create job: ' . ($wpdb->last_error ?: 'unknown database error'));
            }

            Debug::info(\sprintf(
                            'Queue job status: id=%d token=%s type=%s status=%s',
                            (int) $wpdb->insert_id,
                            $jobToken,
                            $type,
                            JobStatus::PENDING->label()
                    ), __METHOD__);

            // Build the initial snapshot from the inserted values and generated ID.
            // mapJob applies the same date and value-object mapping as subsequent reads.
            return $this->mapJob(['id' => (int) $wpdb->insert_id] + $row);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $jobToken Job token.
     *
     * @return Job|null Metadata without input or final outcome.
     */
    public function peekJob(string $jobToken): ?Job {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $jobToken = Normalize::jobqueueIdentifier($jobToken);
            $row = $wpdb->get_row(
                    $wpdb->prepare(
                            'SELECT id, job_token, type, status, owner_user_id, owner_email,
                            total_items, successful_items, failed_items, (SELECT h.heartbeat_at FROM %i h WHERE h.job_id = j.id ORDER BY h.heartbeat_at DESC LIMIT 1) AS heartbeat_at, created_at, expires_at,
                            started_at, completed_at, runner_id, retry_count, retry_limit, scheduled_at,
                            expires_at <= UTC_TIMESTAMP() AS is_expired
                            FROM %i j WHERE job_token = %s',
                            WpJobQueueTables::heartbeat(), WpJobQueueTables::job(),
                            $jobToken
                    ),
                    ARRAY_A
            );
            $this->throwOnDatabaseError();
            if ($this->expireInspectedJob($row)) {
                $row = $wpdb->get_row(
                        $wpdb->prepare(
                                'SELECT id, job_token, type, status, owner_user_id, owner_email,
                                total_items, successful_items, failed_items, (SELECT h.heartbeat_at FROM %i h WHERE h.job_id = j.id ORDER BY h.heartbeat_at DESC LIMIT 1) AS heartbeat_at, created_at, expires_at,
                                started_at, completed_at, runner_id, retry_count, retry_limit, scheduled_at,
                                expires_at <= UTC_TIMESTAMP() AS is_expired
                                FROM %i j WHERE job_token = %s',
                                WpJobQueueTables::heartbeat(), WpJobQueueTables::job(),
                                $jobToken
                        ),
                        ARRAY_A
                );
                $this->throwOnDatabaseError();
            }
            return \is_array($row) ? $this->mapJob($row) : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $jobToken Job token.
     *
     * @return array{job:Job,payload:JobPayload}|null Full job/outcome and separate worker input, read together.
     */
    public function getJob(string $jobToken): ?array {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $jobToken = Normalize::jobqueueIdentifier($jobToken);
            $row = $wpdb->get_row(
                    $wpdb->prepare(
                            'SELECT j.*, (SELECT h.heartbeat_at FROM %i h WHERE h.job_id = j.id ORDER BY h.heartbeat_at DESC LIMIT 1) AS heartbeat_at, expires_at <= UTC_TIMESTAMP() AS is_expired
                            FROM %i j WHERE job_token = %s',
                            WpJobQueueTables::heartbeat(), WpJobQueueTables::job(),
                            $jobToken
                    ),
                    ARRAY_A
            );
            $this->throwOnDatabaseError();
            if ($this->expireInspectedJob($row)) {
                $row = $wpdb->get_row(
                        $wpdb->prepare(
                                'SELECT j.*, (SELECT h.heartbeat_at FROM %i h WHERE h.job_id = j.id ORDER BY h.heartbeat_at DESC LIMIT 1) AS heartbeat_at, expires_at <= UTC_TIMESTAMP() AS is_expired
                                FROM %i j WHERE job_token = %s',
                                WpJobQueueTables::heartbeat(), WpJobQueueTables::job(),
                                $jobToken
                        ),
                        ARRAY_A
                );
                $this->throwOnDatabaseError();
            }
            return \is_array($row) ? ['job' => $this->mapJob($row, true), 'payload' => $this->decodePayload($row['data'])] : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $jobToken Job token.
     * @param string $type Owning queue.
     * @return JobPayload|null Input without loading metadata or return data.
     */
    public function getJobPayload(string $jobToken, string $type): ?JobPayload {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $jobToken = Normalize::jobqueueIdentifier($jobToken);
            $row = $wpdb->get_row($wpdb->prepare('SELECT data FROM %i
                WHERE job_token = %s AND type = %s', WpJobQueueTables::job(), $jobToken, $type), ARRAY_A);
            $this->throwOnDatabaseError();
            return \is_array($row) ? $this->decodePayload($row['data']) : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Read only outcome fields, scoped to the requesting queue.
     *
     * @param string $jobToken Job token.
     * @param string $type Owning queue.
     * @return JobResult|null Finished outcome, or null for missing, unfinished or other-queue jobs.
     */
    public function getJobResult(string $jobToken, string $type): ?JobResult {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $jobToken = Normalize::jobqueueIdentifier($jobToken);
            $row = $wpdb->get_row(
                    $wpdb->prepare(
                            'SELECT status, result, error_message FROM %i
                             WHERE job_token = %s AND type = %s',
                            WpJobQueueTables::job(),
                            $jobToken,
                            $type
                    ),
                    ARRAY_A
            );
            $this->throwOnDatabaseError();
            return \is_array($row) ? $this->mapResult($row, JobStatus::from((int) $row['status'])) : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Expire an inspected pending job with a guarded update, without locking ordinary reads.
     *
     * @param array<string,mixed>|null $row Inspected job and database expiration flag.
     * @return bool Whether the caller must reread after an expiration attempt, including a concurrent state change.
     */
    private function expireInspectedJob(?array $row): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($row === null || (int) $row['status'] !== JobStatus::PENDING->code() || (int) $row['is_expired'] !== 1) {
                return false;
            }
            global $wpdb;
            $updated = $wpdb->query(
                    $wpdb->prepare(
                            'UPDATE %i
                             SET status = %d, completed_at = UTC_TIMESTAMP()
                             WHERE id = %d AND status = %d AND expires_at <= UTC_TIMESTAMP()',
                            WpJobQueueTables::job(),
                            JobStatus::EXPIRED->code(),
                            (int) $row['id'],
                            JobStatus::PENDING->code()
                    )
            );
            if ($updated === false) {
                throw new \RuntimeException('Could not expire inspected queue job: ' . ($wpdb->last_error ?: 'unknown database error'));
            }
            if ($updated === 1) {
                $this->logExpiredJob((int) $row['id'], (string) $row['type']);
            }
            return true;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Inspect queue.
     *
     * @param string $type Type identifier.
     * @param array<int,JobStatus> $statuses Optional status filters.
     * @return array<int,Job> Lightweight metadata without payloads.
     */
    public function peekQueue(string $type, array $statuses = []): array {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $this->expirePendingJobs();

            $tableJob = WpJobQueueTables::job();
            $sql = "SELECT id, job_token, type, status, owner_user_id, owner_email,
                total_items, successful_items, failed_items, (SELECT h.heartbeat_at FROM %i h WHERE h.job_id = j.id ORDER BY h.heartbeat_at DESC LIMIT 1) AS heartbeat_at, created_at, expires_at,
                started_at, completed_at, runner_id, retry_count, retry_limit, scheduled_at FROM `{$tableJob}` j WHERE type = %s";
            $args = [WpJobQueueTables::heartbeat(), $type];

            if ($statuses !== []) {
                $sql .= ' AND status IN (' . \implode(', ', \array_fill(0, \count($statuses), '%d')) . ')';
                foreach ($statuses as $status) {
                    $args[] = $status->code();
                }
            }

            $sql .= ' ORDER BY created_at, id';
            // SQL uses a trusted table and generated %d placeholders; all queue/status values are prepared below.
            $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
            $this->throwOnDatabaseError();
            return $this->mapJobs($rows);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Claim a job and record its runner in the same transaction.
     *
     * @param string $type Type identifier.
     * @param string $runnerId Parent-assigned execution identity.
     * @param int $jobTimeout Timeout in seconds supplied by the claiming runner, never by cleanup.
     * @return Job|null Claimed job, or no work this poll (empty queue or rolled-back deadlock).
     */
    public function pullJob(string $type, string $runnerId, int $jobTimeout): ?Job {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($jobTimeout < 1) {
                throw new \InvalidArgumentException('The job heartbeat timeout must be positive.');
            }
            $tableJob = WpJobQueueTables::job();
            $pending = JobStatus::PENDING->code();
            if (isset($this->idleQueues[$type])) {
                $available = $wpdb->get_var(
                        $wpdb->prepare(
                                'SELECT 1 FROM %i
                                 WHERE type = %s AND status = %d
                                   AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
                                 LIMIT 1',
                                $tableJob,
                                $type,
                                $pending
                        )
                );
                $this->throwOnDatabaseError();
                if ($available === null) {
                    return null;
                }
                unset($this->idleQueues[$type]);
            }
            while (true) {
                if ($wpdb->query('START TRANSACTION') === false) {
                    throw new \RuntimeException('Could not start job pull transaction: ' . ($wpdb->last_error ?: 'unknown database error'));
                }

                try {
                    /*
                     * Lock exactly one FIFO candidate. SKIP LOCKED lets concurrent
                     * runners move to the next available row instead of waiting for
                     * or receiving the same job. The lock is held through COMMIT.
                     */
                    $row = $wpdb->get_row(
                            $wpdb->prepare(
                                    'SELECT id, job_token, type, status, owner_user_id, owner_email,
                                        total_items, successful_items, failed_items, NULL AS heartbeat_at, created_at, expires_at,
                                        started_at, completed_at, runner_id, retry_count, retry_limit, scheduled_at,
                                        expires_at <= UTC_TIMESTAMP() AS is_expired
                                     FROM %i
                                     WHERE type = %s AND status = %d
                                       AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
                                     ORDER BY created_at, id
                                     LIMIT 1
                                     FOR UPDATE SKIP LOCKED',
                                    $tableJob,
                                    $type,
                                    $pending
                            ),
                            ARRAY_A
                    );
                    $this->throwOnDatabaseError();

                    if (!\is_array($row)) {
                        if ($wpdb->query('COMMIT') === false) {
                            throw new \RuntimeException('Could not commit empty job pull transaction: ' . ($wpdb->last_error ?: 'unknown database error'));
                        }
                        $this->idleQueues[$type] = true;
                        return null;
                    }

                    $jobId = (int) $row['id'];
                    if ((int) $row['is_expired'] === 1) {
                        $this->expireLockedPendingJob($jobId);
                        if ($wpdb->query('COMMIT') === false) {
                            throw new \RuntimeException('Could not commit expired job transaction: ' . ($wpdb->last_error ?: 'unknown database error'));
                        }
                        $this->logExpiredJob($jobId, $type);
                        continue;
                    }

                    $updated = $wpdb->query($wpdb->prepare(
                                    'UPDATE %i
                         SET status = %d, runner_id = %s, job_timeout = %d, started_at = UTC_TIMESTAMP(), successful_items = 0, failed_items = 0, result = NULL, error_message = NULL
                         WHERE id = %d AND status = %d AND expires_at > UTC_TIMESTAMP()
                           AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())', WpJobQueueTables::job(),
                                    JobStatus::IN_PROGRESS->code(),
                                    $runnerId,
                                    $jobTimeout,
                                    $jobId,
                                    JobStatus::PENDING->code()
                            ));

                    if ($updated === false) {
                        throw new \RuntimeException('Could not pull job: ' . ($wpdb->last_error ?: 'unknown database error'));
                    }
                    if ($updated !== 1) {
                        $this->expireLockedPendingJob($jobId);
                        if ($wpdb->query('COMMIT') === false) {
                            throw new \RuntimeException('Could not commit expired job transaction: ' . ($wpdb->last_error ?: 'unknown database error'));
                        }
                        $this->logExpiredJob($jobId, $type);
                        continue;
                    }

                    $row = $wpdb->get_row(
                            $wpdb->prepare(
                                    'SELECT id, job_token, type, status, owner_user_id, owner_email,
                                        total_items, successful_items, failed_items, NULL AS heartbeat_at, created_at, expires_at,
                                        started_at, completed_at, runner_id, retry_count, retry_limit, scheduled_at
                                     FROM %i WHERE id = %d',
                                    $tableJob,
                                    $jobId
                            ),
                            ARRAY_A
                    );
                    $this->throwOnDatabaseError();
                    if (!\is_array($row)) {
                        throw new \RuntimeException("Pulled job {$jobId} could not be reloaded.");
                    }

                    (new WpHeartbeatRepository())->startJob($this->mapJob($row));
                    if ($wpdb->query('COMMIT') === false) {
                        throw new \RuntimeException('Could not commit job pull transaction: ' . ($wpdb->last_error ?: 'unknown database error'));
                    }

                    $job = $this->mapJob($row);
                    Debug::info(\sprintf(
                                    'Queue job status changed: id=%d token=%s type=%s %s -> %s',
                                    $job->id(),
                                    $job->token(),
                                    $job->type(),
                                    JobStatus::PENDING->label(),
                                    JobStatus::IN_PROGRESS->label()
                            ), __METHOD__);

                    return $job;
                } catch (\Throwable $error) {
                    // Capture the native error before ROLLBACK clears it. Do not classify by message text.
                    $connection = $wpdb->dbh ?? null;
                    // wpdb exposes no numeric-error accessor; inspect its connection only to recognize MySQL deadlock 1213.
                    $errorCode = $error instanceof \mysqli_sql_exception ? (int) $error->getCode() : ($connection instanceof \mysqli ? \mysqli_errno($connection) : 0);
                    if ($wpdb->query('ROLLBACK') === false) {
                        throw new \RuntimeException('Could not roll back job claim: ' . ($wpdb->last_error ?: 'unknown database error'), 0, $error);
                    }
                    if ($errorCode === 1213) {
                        // No worker has run. Let the existing runner pause and poll again within its runtime.
                        Debug::info('Claim deadlock rolled back; normal polling will continue.', __METHOD__);
                        return null;
                    }
                    Debug::exception($error, __METHOD__);
                    throw $error;
                }
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param Job $job Assigned execution snapshot.
     *
     * @return void Refresh only this assigned Job attempt's activity.
     */
    public function pulseJob(Job $job): void {
        Debug::trace('Entering', __METHOD__);
        try {
            (new WpHeartbeatRepository())->job($job);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Number of timed-out jobs retried or marked failed after exhausting their stored retry limit.
     */
    public function recoverStaleJobs(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            // Fail exhausted attempts first. Preserve their final progress/result for inspection.
            $failed = $wpdb->query($wpdb->prepare(
                            'UPDATE %i
                     SET status = %d, completed_at = UTC_TIMESTAMP(), error_message = %s
                     WHERE status = %d AND retry_count >= retry_limit AND job_timeout > 0
                       AND COALESCE((SELECT heartbeat_at FROM %i h WHERE h.job_id = %i.id
                           ORDER BY heartbeat_at DESC LIMIT 1), started_at)
                           <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL job_timeout SECOND)', WpJobQueueTables::job(),
                            JobStatus::FAILED->code(), 'Job heartbeat timed out; retry limit exhausted.', JobStatus::IN_PROGRESS->code(),
                            WpJobQueueTables::heartbeat(), WpJobQueueTables::job()
                    ));
            if ($failed === false) {
                throw new \RuntimeException('Could not fail jobs with exhausted retries: ' . ($wpdb->last_error ?: 'unknown database error'));
            }
            $retried = $wpdb->query($wpdb->prepare(
                            'UPDATE %i
                     SET status = %d, runner_id = NULL, started_at = NULL, completed_at = NULL,
                         successful_items = 0, failed_items = 0, result = NULL, error_message = NULL, retry_count = retry_count + 1
                     WHERE status = %d AND retry_count < retry_limit AND job_timeout > 0
                       AND COALESCE((SELECT heartbeat_at FROM %i h WHERE h.job_id = %i.id
                           ORDER BY heartbeat_at DESC LIMIT 1), started_at)
                           <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL job_timeout SECOND)', WpJobQueueTables::job(),
                            JobStatus::PENDING->code(), JobStatus::IN_PROGRESS->code(), WpJobQueueTables::heartbeat(), WpJobQueueTables::job()
                    ));
            if ($retried === false) {
                throw new \RuntimeException('Could not retry overdue jobs: ' . ($wpdb->last_error ?: 'unknown database error'));
            }
            if ($failed + $retried > 0) {
                $wpdb->query($wpdb->prepare(
                                'DELETE h FROM %i h LEFT JOIN %i j ON j.id = h.job_id AND j.runner_id = h.runner_id AND j.status = %d
                     WHERE h.job_id IS NOT NULL AND j.id IS NULL',
                                WpJobQueueTables::heartbeat(), WpJobQueueTables::job(), JobStatus::IN_PROGRESS->code()));
                $this->throwOnDatabaseError();
            }
            if ($failed > 0) {
                Debug::error(\sprintf('Failed %d timed-out job(s) after exhausting their retry limit.', $failed), __METHOD__);
            }
            if ($retried > 0) {
                Debug::warn(\sprintf('Returned %d timed-out job(s) to the queue for retry.', $retried), __METHOD__);
            }
            return $retried + $failed;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Remove terminal job history past retention, then expire overdue waiting jobs.
     *
     * @return int
     */
    public function expireJobs(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;

            /*
             * Purge terminal history based on completion time, independently of the
             * original deadline for starting a waiting job. Consumer-specific data
             * is owned and cleaned by the consumer.
             */
            $deleted = $wpdb->query($wpdb->prepare(
                            'DELETE FROM %i
                 WHERE completed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d HOUR)
                   AND status IN (%d, %d, %d)', WpJobQueueTables::job(),
                            JobQueueServerSettings::current()->getInt('history_retention_hours'),
                            JobStatus::COMPLETED->code(),
                            JobStatus::FAILED->code(),
                            JobStatus::EXPIRED->code()
                    ));
            if ($deleted === false) {
                throw new \RuntimeException('Could not purge queue job history: ' . ($wpdb->last_error ?: 'unknown database error'));
            }

            $expired = $this->expirePendingJobs();
            if ($deleted > 0) {
                Debug::info("Purged {$deleted} terminal queue job(s) past history retention.", __METHOD__);
            }

            return $expired + $deleted;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Expire overdue waiting Jobs in one guarded bulk update.
     * @return int Jobs transitioned to Expired; running and terminal Jobs are unchanged.
     * @throws \RuntimeException When the database update fails.
     */
    private function expirePendingJobs(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $expired = $wpdb->query($wpdb->prepare(
                            'UPDATE %i
                     SET status = %d, completed_at = UTC_TIMESTAMP()
                     WHERE status = %d AND expires_at <= UTC_TIMESTAMP()',
                            WpJobQueueTables::job(),
                            JobStatus::EXPIRED->code(),
                            JobStatus::PENDING->code()
                    ));
            if ($expired === false) {
                throw new \RuntimeException('Could not expire pending queue jobs: ' . ($wpdb->last_error ?: 'unknown database error'));
            }
            if ($expired > 0) {
                Debug::warn(\sprintf('Expired %d waiting queue job(s).', $expired), __METHOD__);
            }
            return $expired;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Expire locked pending job.
     *
     * @param int $jobId JobQueue job identifier.
     * @param string $runnerId Owner of this execution attempt.
     * @return void
     */
    private function expireLockedPendingJob(int $jobId): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;

            $updated = $wpdb->query($wpdb->prepare(
                            'UPDATE %i
                 SET status = %d, completed_at = UTC_TIMESTAMP()
                 WHERE id = %d AND status = %d AND expires_at <= UTC_TIMESTAMP()', WpJobQueueTables::job(),
                            JobStatus::EXPIRED->code(),
                            $jobId,
                            JobStatus::PENDING->code()
                    ));
            if ($updated === false) {
                throw new \RuntimeException('Could not expire locked queue job: ' . ($wpdb->last_error ?: 'unknown database error'));
            }
            if ($updated !== 1) {
                throw new \RuntimeException("Queue job {$jobId} could not be pulled or expired.");
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Log expired job.
     *
     * @param int $jobId JobQueue job identifier.
     * @param string $runnerId Owner of this execution attempt.
     * @param string $type Type identifier.
     * @return void
     */
    private function logExpiredJob(int $jobId, string $type): void {
        Debug::trace('Entering', __METHOD__);
        try {
            Debug::warn(\sprintf(
                            'Queue job status changed: id=%d type=%s %s -> %s',
                            $jobId,
                            $type,
                            JobStatus::PENDING->label(),
                            JobStatus::EXPIRED->label()
                    ), __METHOD__);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param Job $job Assigned execution snapshot.
     *
     * @param JobProgress $progress Application item counts.
     *
     * @return void
     */
    public function updateJobProgress(Job $job, JobProgress $progress): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($job->runnerId() === null || $job->progress()->totalItems() !== $progress->totalItems()) {
                throw new \InvalidArgumentException('Progress requires the assigned runner and the original total item count.');
            }
            $updated = $wpdb->query($wpdb->prepare('UPDATE %i
                SET successful_items = %d, failed_items = %d
                WHERE id = %d AND status = %d AND runner_id = %s', WpJobQueueTables::job(),
                            $progress->successfulItems(), $progress->failedItems(), $job->id(), JobStatus::IN_PROGRESS->code(), $job->runnerId()));
            $this->assertInProgressUpdate($updated, $job->id(), $job->runnerId(), 'update job progress');
            (new WpHeartbeatRepository())->job($job);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Map a finished application snapshot to a guarded terminal update.
     * @param Job $job Finished job, including JobStatus, JobProgress and JobResult.
     * @return void Persist only for the assigned execution owner; failures propagate.
     */
    public function finishJob(Job $job): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $result = $job->result();
            if ($result === null || $job->runnerId() === null || $job->completedAt() === null || !\in_array($job->status(), [JobStatus::COMPLETED, JobStatus::FAILED], true) || ($job->status() === JobStatus::COMPLETED) !== $result->isSuccessful()) {
                throw new \InvalidArgumentException('A finished job must include a consistent outcome and its execution owner.');
            }
            $resultJson = $this->encodeOptionalResult($result->returnData());
            $errorMessage = $result->errorMessage();
            $updated = $wpdb->update(
                    WpJobQueueTables::job(),
                    [
                        'status' => $job->status()->code(),
                        'successful_items' => $job->progress()->successfulItems(),
                        'failed_items' => $job->progress()->failedItems(),
                        'error_message' => $errorMessage === null ? null : \mb_substr($errorMessage, 0, 65535),
                        'result' => $resultJson,
                        'completed_at' => $job->completedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    ],
                    ['id' => $job->id(), 'status' => JobStatus::IN_PROGRESS->code(), 'runner_id' => $job->runnerId()],
                    ['%d', '%d', '%d', '%s', '%s', '%s'],
                    ['%d', '%d', '%s']
            );
            if ($updated === false) {
                throw new \RuntimeException('Could not persist finished job: ' . ($wpdb->last_error ?: 'unknown database error'));
            }
            if ($updated === 0) {
                throw new \RuntimeException('Queue job status or assigned runner has changed.');
            }
            (new WpHeartbeatRepository())->removeJob($job);
            $message = \sprintf('Job %d is %s: queue=%s, runner=%s, duration_seconds=%d, successful_items=%d, failed_items=%d, total_items=%d.',
                    $job->id(), $job->status()->label(), $job->type(), $job->runnerId(),
                    max(0, $job->completedAt()->getTimestamp() - ($job->startedAt()?->getTimestamp() ?? $job->completedAt()->getTimestamp())),
                    $job->progress()->successfulItems(), $job->progress()->failedItems(), $job->progress()->totalItems());
            if ($errorMessage === null) {
                Debug::info($message, __METHOD__);
            } else {
                Debug::error($message . ' ' . $errorMessage, __METHOD__);
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Reject failed progress writes or attempts that no longer own the in-progress Job.
     *
     * @param int|false $updated Affected-row count, or false when the write failed.
     * @param int $jobId JobQueue job identifier.
     * @param string $runnerId Owner of this execution attempt.
     * @param string $operation Description of the attempted write, used in failure messages.
     * @return void
     */
    private function assertInProgressUpdate(int|false $updated, int $jobId, string $runnerId, string $operation): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($updated === false) {
                throw new \RuntimeException("Could not {$operation}: " . ($wpdb->last_error ?: 'unknown database error'));
            }
            if ($updated === 0 && !$this->hasStatus($jobId, JobStatus::IN_PROGRESS, $runnerId)) {
                throw new \RuntimeException('Queue job is no longer in progress for this runner.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Check that the stored Job still has the expected status and assigned Runner.
     *
     * @param int $jobId JobQueue job identifier.
     * @param string $runnerId Owner of this execution attempt.
     * @param JobStatus $status Required stored lifecycle state.
     * @return bool
     */
    private function hasStatus(int $jobId, JobStatus $status, string $runnerId): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            $found = $wpdb->get_var($wpdb->prepare(
                            'SELECT 1 FROM %i WHERE id = %d AND status = %d AND runner_id = %s', WpJobQueueTables::job(),
                            $jobId, $status->code(), $runnerId
                    ));
            $this->throwOnDatabaseError();
            return $found !== null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Map metadata rows to immutable Job snapshots without loading payloads.
     *
     * @param mixed $rows Database result rows, or null when no rows were returned.
     *
     * @return array<int,Job>
     */
    private function mapJobs(mixed $rows): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return \array_map(
                    function (array $row): Job {
                        Debug::trace('Entering', __METHOD__);
                        try {
                            return $this->mapJob($row);
                        } finally {
                            Debug::trace('Exiting', __METHOD__);
                        }
                    },
                    \is_array($rows) ? $rows : []
            );
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<string,mixed> $row Selected storage fields.
     * @param bool $loadResult Whether the full read requested the finished outcome.
     * @return Job Application metadata and optional outcome; never contains input data.
     */
    private function mapJob(array $row, bool $loadResult = false): Job {
        Debug::trace('Entering', __METHOD__);
        try {
            $status = JobStatus::tryFrom((int) ($row['status'] ?? -1));
            if ($status === null) {
                throw new \RuntimeException('Queue job has an invalid status.');
            }
            $result = $loadResult ? $this->mapResult($row, $status) : null;
            return new Job((int) ($row['id'] ?? 0), (string) ($row['job_token'] ?? ''),
                    (string) ($row['type'] ?? ''), $status,
                    (int) ($row['owner_user_id'] ?? 0), (string) ($row['owner_email'] ?? ''),
                    new JobProgress((int) ($row['total_items'] ?? 0), (int) ($row['successful_items'] ?? 0), (int) ($row['failed_items'] ?? 0)),
                    $this->requiredDateTime($row['created_at'] ?? null, 'created_at'),
                    $this->requiredDateTime($row['expires_at'] ?? null, 'expires_at'),
                    $this->optionalDateTime($row['heartbeat_at'] ?? null, 'heartbeat_at'),
                    $this->optionalDateTime($row['started_at'] ?? null, 'started_at'),
                    $this->optionalDateTime($row['completed_at'] ?? null, 'completed_at'),
                    $this->optionalString($row['runner_id'] ?? null),
                    (int) ($row['retry_count'] ?? 0), (int) ($row['retry_limit'] ?? 3), $result,
                    $this->optionalDateTime($row['scheduled_at'] ?? null, 'scheduled_at'));
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Map the same persisted outcome for complete and result-only reads.
     *
     * @param array<string,mixed> $row Selected outcome fields.
     * @param JobStatus $status Persisted job state.
     * @return JobResult|null Outcome for completed/failed jobs; null for other states.
     */
    private function mapResult(array $row, JobStatus $status): ?JobResult {
        Debug::trace('Entering', __METHOD__);
        try {
            if (!\in_array($status, [JobStatus::COMPLETED, JobStatus::FAILED], true)) {
                return null;
            }
            $returnData = $this->decodeOptionalResult($row['result'] ?? null);
            $errorMessage = \trim((string) ($row['error_message'] ?? ''));
            return $status === JobStatus::COMPLETED ? JobResult::completed($returnData) : JobResult::failed($errorMessage !== '' ? $errorMessage : 'Job failed.', $returnData);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param mixed $value Stored input JSON.
     *
     * @return JobPayload Application input object.
     */
    private function decodePayload(mixed $value): JobPayload {
        Debug::trace('Entering', __METHOD__);
        try {
            try {
                $data = \json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw new \RuntimeException('Queue job contains invalid JSON input.', 0, $error);
            }
            if (!\is_array($data)) {
                throw new \RuntimeException('Queue job input must decode to an array.');
            }
            return new JobPayload($data);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Parse a required UTC database timestamp and reject missing or malformed values.
     *
     * @param mixed $value Value.
     * @param string $column Column.
     * @return \DateTimeImmutable
     */
    private function requiredDateTime(mixed $value, string $column): \DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            $dateTime = $this->optionalDateTime($value, $column);
            if ($dateTime === null) {
                throw new \RuntimeException("Queue job has no {$column} timestamp.");
            }
            return $dateTime;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Parse an optional UTC database timestamp without accepting invalid calendar values.
     *
     * @param mixed $value Value.
     * @param string $column Column.
     * @return \DateTimeImmutable|null
     */
    private function optionalDateTime(mixed $value, string $column): ?\DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($value === null || $value === '') {
                return null;
            }

            $dateTime = \DateTimeImmutable::createFromFormat(
                    self::DATABASE_DATE_FORMAT,
                    (string) $value,
                    new \DateTimeZone('UTC')
            );
            $errors = \DateTimeImmutable::getLastErrors();
            if ($dateTime === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                throw new \RuntimeException("Queue job has an invalid {$column} timestamp.");
            }

            return $dateTime;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Preserve null database values and convert non-null values to strings.
     *
     * @param mixed $value Value.
     * @return string|null
     */
    private function optionalString(mixed $value): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $value === null ? null : (string) $value;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Encode final result data as JSON, preserving null when no result data exists.
     *
     * @param array<array-key,mixed>|null $result Result.
     * @return string|null
     */
    private function encodeOptionalResult(?array $result): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($result === null) {
                return null;
            }

            try {
                return \json_encode($result, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                \JOUP\Queue\Shared\Debug::exception($error, __METHOD__);
                throw new \InvalidArgumentException('Job result must be JSON encodable.', 0, $error);
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param mixed $value Value.
     * @return array<array-key,mixed>|null Decoded result array; null when no result data exists.
     */
    private function decodeOptionalResult(mixed $value): ?array {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($value === null || $value === '') {
                return null;
            }

            try {
                $result = \json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                \JOUP\Queue\Shared\Debug::exception($error, __METHOD__);
                throw new \RuntimeException('Queue job contains invalid JSON result data.', 0, $error);
            }
            if (!\is_array($result)) {
                throw new \RuntimeException('Queue job result must decode to an array.');
            }

            return $result;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Propagate the most recent WordPress database error instead of treating it as an empty result.
     *
     * @return void
     */
    private function throwOnDatabaseError(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            global $wpdb;
            if ($wpdb->last_error !== '') {
                throw new \RuntimeException($wpdb->last_error);
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
