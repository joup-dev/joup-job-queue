<?php

/**
 * Joup Queue
 *
 * Create and inspect jobs and register a worker for one configured logical queue.
 *
 * File: JobQueue.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Client\Api;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Shared\Normalize;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobPayload;
use JOUP\Queue\Shared\JobProgress;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\JobWorkerCatalog;

/**
 * Create and inspect jobs and register a worker for one configured logical queue.
 */
final class JobQueue {

    private readonly string $jobType;

    /**
     * Configure the logical queue's job type.
     *
     * Names are trimmed and normalized to lowercase ASCII. Only letters, digits,
     * underscores, and hyphens are allowed, with a maximum of 100 characters.
     *
     * @param string $name Job type identifier.
     * @param JobRepository $repository Shared storage supplied by JobQueueFactory.
     * @internal Obtain queues through (new JobQueueFactory())->createQueue().
     * @return void
     */
    public function __construct(string $name, private readonly JobRepository $repository) {
        Debug::trace('Entering', __METHOD__);
        try {
            $this->jobType = Normalize::jobqueueIdentifier($name);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string Configured job type identifier.
     */
    public function name(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->jobType;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Register job queue worker.
     *
     * @param JobWorker $jobWorker Job queue worker.
     * @return void
     */
    public function registerJobWorker(JobWorker $jobWorker): void {
        Debug::trace('Entering', __METHOD__);
        try {
            JobWorkerCatalog::instance()->register($this->jobType, $jobWorker);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Create job.
     *
     * @param int $ownerUserId Owner user id.
     * @param string $ownerEmail Owner email.
     * @param array<array-key,mixed> $data Input data.
     * @param int $totalItems Total items.
     * @param \DateTimeImmutable|null $expiresAt Expires at.
     * @param \DateTimeImmutable|null $scheduledAt Earliest execution time; null means immediately.
     * @return Job Created metadata; use getJobPayload() or getJob() to load its input.
     */
    public function createJob(
            int $ownerUserId,
            string $ownerEmail,
            array $data = [],
            int $totalItems = 1,
            ?\DateTimeImmutable $expiresAt = null,
            ?\DateTimeImmutable $scheduledAt = null
    ): Job {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->repository->createJob($this->jobType, $ownerUserId, $ownerEmail, new JobPayload($data), new JobProgress($totalItems), $expiresAt, $scheduledAt);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Inspect a job belonging to this logical queue.
     *
     * @param string $jobToken JobQueue job token.
     * @return Job|null Job snapshot, or null when the token does not belong to this queue.
     */
    public function peekJob(string $jobToken): ?Job {
        Debug::trace('Entering', __METHOD__);
        try {
            $job = $this->repository->peekJob($jobToken);
            return $job !== null && $job->type() === $this->jobType ? $job : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<int,JobStatus> $statuses Empty means all statuses.
     * @return array<int,Job> Lightweight metadata; getJob() loads the separate input and final outcome.
     */
    public function peekQueue(array $statuses = []): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->repository->peekQueue($this->jobType, $statuses);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $jobToken Job token.
     *
     * @return array{job:Job,payload:JobPayload}|null Full job/outcome and its input, or null for another queue.
     */
    public function getJob(string $jobToken): ?array {
        Debug::trace('Entering', __METHOD__);
        try {
            $loaded = $this->repository->getJob($jobToken);
            return $loaded !== null && $loaded['job']->type() === $this->jobType ? $loaded : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $jobToken Job token.
     *
     * @return JobPayload|null Input belonging to this queue, without loading return data.
     */
    public function getJobPayload(string $jobToken): ?JobPayload {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->repository->getJobPayload($jobToken, $this->jobType);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Read the finished outcome without loading the input payload.
     *
     * @param string $jobToken Job token.
     * @return JobResult|null Outcome, or null when missing, unfinished or owned by another queue.
     */
    public function getJobResult(string $jobToken): ?JobResult {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->repository->getJobResult($jobToken, $this->jobType);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Refresh an in-progress job's heartbeat. Current status is checked atomically in storage.
     *
     * @param Job $job Job belonging to this queue.
     * @return void
     */
    public function heartbeatJob(Job $job): void {
        Debug::trace('Entering', __METHOD__);
        try {
            $this->assertJobQueue($job);
            $this->repository->pulseJob($job);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param Job $job Assigned job snapshot.
     *
     * @param JobProgress $progress Cumulative counts for this execution.
     *
     * @return void
     */
    public function updateJobProgress(Job $job, JobProgress $progress): void {
        Debug::trace('Entering', __METHOD__);
        try {
            $this->assertJobQueue($job);
            if ($progress->totalItems() !== $job->progress()->totalItems()) {
                throw new \InvalidArgumentException('Job progress must retain its total item count.');
            }
            $this->repository->updateJobProgress($job, $progress);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param Job $job Job whose queue identity must match.
     * @return void
     */
    private function assertJobQueue(Job $job): void {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($job->runnerId() === null) {
                throw new \InvalidArgumentException('The job snapshot has no assigned runner.');
            }
            if ($job->type() !== $this->jobType) {
                throw new \InvalidArgumentException('The job does not belong to this queue.');
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
