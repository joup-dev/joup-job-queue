<?php

/**
 * Joup Queue
 *
 * In-memory application snapshots and separate input objects; no WordPress or SQL.
 *
 * File: queue-repository.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

use JOUP\Queue\Shared\{Job, JobPayload, JobProgress, JobResult, JobStatus};
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;

require_once dirname(__DIR__, 2) . '/plugin/vendor/autoload.php';

/**
 * In-memory application snapshots and separate input objects; no WordPress or SQL.
 */
final class ClientTestJobRepository implements JobRepository {
    public array $jobs = [], $payloads = [], $owners = [], $jobTimeouts = [];
    public bool $failCreate = false;
    public int $pullAttempts = 0;
    public ?DateTimeImmutable $now = null;

    public function createJob(string $type, int $ownerUserId, string $ownerEmail, JobPayload $payload,
            JobProgress $progress, ?DateTimeImmutable $expiresAt = null, ?DateTimeImmutable $scheduledAt = null): Job {
        if ($this->failCreate) { throw new RuntimeException('Injected persistence failure.'); }
        if ($ownerUserId < 1 || !filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('Invalid job owner'); }
        $id = count($this->jobs) + 1; $now = $this->now ?? new DateTimeImmutable();
        $job = new Job($id, 'test-token-' . $id, $type, JobStatus::PENDING, $ownerUserId, $ownerEmail,
                $progress, $now, $expiresAt ?? ($scheduledAt !== null && $scheduledAt > $now ? $scheduledAt : $now)->add(new DateInterval('PT' . JobQueueServerSettings::current()->getInt('default_job_expiration_hours') . 'H')), retryLimit: JobQueueServerSettings::current()->getInt('retry_limit'), scheduledAt: $scheduledAt);
        $this->payloads[$job->token()] = $payload;
        return $this->jobs[$job->token()] = $job;
    }
    public function peekJob(string $jobToken): ?Job {
        $job = $this->jobs[trim($jobToken)] ?? null;
        return $job === null ? null : $this->copy($job, ['result' => null]);
    }
    public function peekQueue(string $type, array $statuses = []): array {
        $out = [];
        foreach ($this->jobs as $job) {
            if ($job->type() === $type && ($statuses === [] || in_array($job->status(), $statuses, true))) {
                $out[] = $this->copy($job, ['result' => null]);
            }
        }
        return $out;
    }
    public function getJob(string $jobToken): ?array {
        $job = $this->jobs[trim($jobToken)] ?? null;
        return $job === null ? null : ['job' => $job, 'payload' => $this->payloads[$job->token()]];
    }
    public function getJobPayload(string $jobToken, string $type): ?JobPayload {
        $job = $this->jobs[trim($jobToken)] ?? null;
        return $job !== null && $job->type() === $type ? $this->payloads[$job->token()] : null;
    }
    /**
     * Return an outcome only within the requested queue.
     */
    public function getJobResult(string $jobToken, string $type): ?JobResult {
        $job = $this->jobs[trim($jobToken)] ?? null;
        return $job !== null && $job->type() === $type ? $job->result() : null;
    }
    public function pullJob(string $type, string $runnerId, int $jobTimeout): ?Job {
        $this->pullAttempts++;
        foreach ($this->jobs as $job) {
            if ($job->type() === $type && $job->status() === JobStatus::PENDING
                    && ($job->scheduledAt() === null || $job->scheduledAt() <= ($this->now ?? new DateTimeImmutable()))) {
                $this->owners[$job->id()] = $runnerId; $this->jobTimeouts[$job->id()] = $jobTimeout;
                return $this->replace($job, ['status' => JobStatus::IN_PROGRESS, 'runnerId' => $runnerId,
                    'startedAt' => $this->now ?? new DateTimeImmutable(), 'heartbeatAt' => $this->now ?? new DateTimeImmutable(),
                    'completedAt' => null, 'result' => null, 'progress' => new JobProgress($job->progress()->totalItems())]);
            }
        }
        return null;
    }
    public function pulseJob(Job $job): void {
        $this->replace($this->running($job), ['heartbeatAt' => $this->now ?? new DateTimeImmutable()]);
    }
    public function updateJobProgress(Job $job, JobProgress $progress): void {
        $current = $this->running($job);
        if ($progress->totalItems() !== $current->progress()->totalItems()) { throw new InvalidArgumentException('Changed total'); }
        $this->replace($current, ['progress' => $progress, 'heartbeatAt' => $this->now ?? new DateTimeImmutable()]);
    }
    public function finishJob(Job $job): void {
        $current = $this->running($job);
        if ($job->result() === null || !in_array($job->status(), [JobStatus::COMPLETED, JobStatus::FAILED], true)) { throw new InvalidArgumentException('Unfinished snapshot'); }
        $this->replace($current, ['status' => $job->status(), 'progress' => $job->progress(), 'result' => $job->result(),
            'heartbeatAt' => null, 'completedAt' => $job->completedAt()]);
    }
    public function recoverStaleJobs(): int {
        $now = ($this->now ?? new DateTimeImmutable())->getTimestamp(); $count = 0;
        foreach ($this->jobs as $job) {
            $timeout = $this->jobTimeouts[$job->id()] ?? null;
            if ($job->status() === JobStatus::IN_PROGRESS && $job->heartbeatAt() !== null
                    && $timeout !== null && $now - $job->heartbeatAt()->getTimestamp() >= $timeout) {
                if ($job->retryCount() >= $job->retryLimit()) {
                    $this->replace($job, ['status' => JobStatus::FAILED, 'heartbeatAt' => null,
                        'completedAt' => $this->now ?? new DateTimeImmutable(),
                        'result' => JobResult::failed('Job heartbeat timed out; retry limit exhausted.')]);
                } else {
                    $this->replace($job, ['status' => JobStatus::PENDING, 'runnerId' => null, 'heartbeatAt' => null,
                        'startedAt' => null, 'completedAt' => null, 'progress' => new JobProgress($job->progress()->totalItems()),
                        'result' => null, 'retryCount' => $job->retryCount() + 1]);
                }
                ++$count;
            }
        }
        return $count;
    }
    public function expireJobs(): int { return 0; }
    private function running(Job $job): Job {
        $current = $this->jobs[$job->token()] ?? null;
        if ($current === null || $current->status() !== JobStatus::IN_PROGRESS || $job->runnerId() === null
                || $current->runnerId() !== $job->runnerId()) { throw new RuntimeException('Job is not owned by this runner'); }
        return $current;
    }
    private function copy(Job $job, array $changes): Job {
        $values = [];
        foreach ((new ReflectionClass(Job::class))->getConstructor()->getParameters() as $parameter) {
            $name = $parameter->getName(); $values[$name] = $job->$name();
        }
        return new Job(...array_replace($values, $changes));
    }
    private function replace(Job $job, array $changes): Job {
        return $this->jobs[$job->token()] = $this->copy($job, $changes);
    }
}
