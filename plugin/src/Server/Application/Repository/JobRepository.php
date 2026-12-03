<?php

/**
 * Joup Queue
 *
 * Translate application job objects to storage records and back.
 *
 * File: JobRepository.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Repository;

use JOUP\Queue\Shared\{
    Job,
    JobPayload,
    JobProgress,
    JobResult,
    JobStatus
};

/**
 * Translate application job objects to storage records and back.
 */
interface JobRepository {

    /**
     * @param string $type Queue name.
     * @param int $ownerUserId Owning user.
     * @param string $ownerEmail Owner contact.
     * @param JobPayload $payload Application input.
     * @param JobProgress $progress Initial item counts.
     * @param \DateTimeImmutable|null $expiresAt Optional expiration.
     * @param \DateTimeImmutable|null $scheduledAt Earliest execution time.
     * @return Job Created metadata without loading input or return data.
     */
    public function createJob(string $type, int $ownerUserId, string $ownerEmail, JobPayload $payload,
            JobProgress $progress, ?\DateTimeImmutable $expiresAt = null, ?\DateTimeImmutable $scheduledAt = null): Job;

    /**
     * @param string $jobToken Job token.
     *
     * @return Job|null Lightweight metadata, without input or final outcome.
     */
    public function peekJob(string $jobToken): ?Job;

    /**
     * @param string $type Queue name.
     *
     * @param array<int,JobStatus> $statuses Filters.
     *
     * @return array<int,Job> Lightweight metadata only.
     */
    public function peekQueue(string $type, array $statuses = []): array;

    /**
     * @param string $jobToken Job token.
     *
     * @return array{job:Job,payload:JobPayload}|null Full job/outcome and its separate input payload, read together.
     */
    public function getJob(string $jobToken): ?array;

    /**
     * @param string $jobToken Job token.
     *
     * @param string $type Owning queue.
     *
     * @return JobPayload|null Input only.
     */
    public function getJobPayload(string $jobToken, string $type): ?JobPayload;

    /**
     * @param string $jobToken Job token.
     * @param string $type Owning queue.
     * @return JobResult|null Finished outcome only; null for missing, unfinished or other-queue jobs.
     */
    public function getJobResult(string $jobToken, string $type): ?JobResult;

    /**
     * @param string $type Queue name.
     * @param string $runnerId Assigned runner identity.
     * @param int $jobTimeout Runner-supplied heartbeat timeout in seconds.
     * @return Job|null Claimed metadata; null for an empty poll or a rolled-back deadlock.
     */
    public function pullJob(string $type, string $runnerId, int $jobTimeout): ?Job;

    /**
     * @param Job $job Assigned execution snapshot.
     *
     * @return void Refresh activity only for its current runner.
     */
    public function pulseJob(Job $job): void;

    /**
     * @param Job $job Assigned execution snapshot.
     *
     * @param JobProgress $progress Updated item counts.
     *
     * @return void
     */
    public function updateJobProgress(Job $job, JobProgress $progress): void;

    /**
     * @param Job $job Finished application snapshot including status, progress and result.
     *
     * @return void Persist only for its assigned runner.
     */
    public function finishJob(Job $job): void;

    /**
     * @return int Timed-out jobs retried or failed after exhausting their stored retry policy.
     */
    public function recoverStaleJobs(): int;

    /**
     * @return int Expired waiting jobs plus terminal job records removed after history retention.
     */
    public function expireJobs(): int;
}
