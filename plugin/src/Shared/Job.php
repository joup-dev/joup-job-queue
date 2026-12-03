<?php

/**
 * Joup Queue
 *
 * Immutable application job metadata. Inputs are a separate JobPayload. Status, progress and the optional finished outcome have distinct responsibilities. Peek operations omit the outcome; getJob() loads it together with the input payload.
 *
 * File: Job.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared;

/**
 * Immutable application job metadata. Inputs are a separate JobPayload.
 * Status, progress and the optional finished outcome have distinct responsibilities.
 * Peek operations omit the outcome; getJob() loads it together with the input payload.
 */
final class Job {

    /**
     * @param int $id Internal job identifier.
     * @param string $token Public job token.
     * @param string $type Configured queue name.
     * @param JobStatus $status Current lifecycle state.
     * @param int $ownerUserId Owning application user.
     * @param string $ownerEmail Owner contact.
     * @param JobProgress $progress Item counts for this execution.
     * @param \DateTimeImmutable $createdAt Creation timestamp.
     * @param \DateTimeImmutable $expiresAt Retention/expiration deadline.
     * @param \DateTimeImmutable|null $heartbeatAt Last execution activity.
     * @param \DateTimeImmutable|null $startedAt Current attempt start time.
     * @param \DateTimeImmutable|null $completedAt Terminal transition time.
     * @param string|null $runnerId Assigned execution owner, or null while pending.
     * @param int $retryCount Timeout retries already scheduled.
     * @param int $retryLimit Maximum timeout retries after the initial attempt.
     * @param JobResult|null $result Finished outcome; omitted by metadata-only reads.
     * @param \DateTimeImmutable|null $scheduledAt Earliest execution time.
     * @return void
     */
    public function __construct(
            private readonly int $id,
            private readonly string $token,
            private readonly string $type,
            private readonly JobStatus $status,
            private readonly int $ownerUserId,
            private readonly string $ownerEmail,
            private readonly JobProgress $progress,
            private readonly \DateTimeImmutable $createdAt,
            private readonly \DateTimeImmutable $expiresAt,
            private readonly ?\DateTimeImmutable $heartbeatAt = null,
            private readonly ?\DateTimeImmutable $startedAt = null,
            private readonly ?\DateTimeImmutable $completedAt = null,
            private readonly ?string $runnerId = null,
            private readonly int $retryCount = 0,
            private readonly int $retryLimit = 3,
            private readonly ?JobResult $result = null,
            private readonly ?\DateTimeImmutable $scheduledAt = null
    ) {
        
    }

    /**
     * @return \DateTimeImmutable|null Earliest execution time; null means immediately.
     */
    public function scheduledAt(): ?\DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->scheduledAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Internal identifier.
     */
    public function id(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->id;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string Public token.
     */
    public function token(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->token;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string Queue name.
     */
    public function type(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->type;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return JobStatus Lifecycle state.
     */
    public function status(): JobStatus {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->status;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Owning user.
     */
    public function ownerUserId(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->ownerUserId;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return string Owner contact.
     */
    public function ownerEmail(): string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->ownerEmail;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return JobProgress Current execution counts.
     */
    public function progress(): JobProgress {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->progress;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return \DateTimeImmutable Creation time.
     */
    public function createdAt(): \DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->createdAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return \DateTimeImmutable Expiration/retention deadline.
     */
    public function expiresAt(): \DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->expiresAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return ?\DateTimeImmutable Last activity time.
     */
    public function heartbeatAt(): ?\DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->heartbeatAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return ?\DateTimeImmutable Attempt start time.
     */
    public function startedAt(): ?\DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->startedAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return ?\DateTimeImmutable Terminal transition time.
     */
    public function completedAt(): ?\DateTimeImmutable {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->completedAt;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return ?string Assigned runner, or null while pending.
     */
    public function runnerId(): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->runnerId;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Timeout retries already scheduled.
     */
    public function retryCount(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->retryCount;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return int Assigned retry budget.
     */
    public function retryLimit(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->retryLimit;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return ?JobResult Finished outcome, loaded by getJob().
     */
    public function result(): ?JobResult {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->result;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Finish this execution. Success completes all items; failure preserves reported progress.
     * @param JobResult $result Worker outcome.
     * @return self Finished application snapshot for persistence.
     */
    public function withResult(JobResult $result): self {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($this->status !== JobStatus::IN_PROGRESS || $this->runnerId === null) {
                throw new \LogicException('Only an assigned in-progress job can finish.');
            }
            $progress = $result->isSuccessful() ? new JobProgress($this->progress->totalItems(), $this->progress->totalItems(), 0) : $this->progress;
            return new self($this->id, $this->token, $this->type,
                    $result->isSuccessful() ? JobStatus::COMPLETED : JobStatus::FAILED,
                    $this->ownerUserId, $this->ownerEmail, $progress, $this->createdAt, $this->expiresAt,
                    null, $this->startedAt, new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                    $this->runnerId, $this->retryCount, $this->retryLimit, $result, $this->scheduledAt);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
