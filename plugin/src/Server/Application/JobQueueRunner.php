<?php

/**
 * Joup Queue
 *
 * Execute assigned jobs through the same ownership checks in CLI and inline contexts.
 *
 * File: JobQueueRunner.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Service\RunnerActivity;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;

/**
 * Execute assigned jobs through the same ownership checks in CLI and inline contexts.
 */
final class JobQueueRunner {

    /**
     * @var RunnerActivity|null Reporter retained between inline jobs to throttle heartbeat writes.
     */
    private ?RunnerActivity $inlineActivity = null;

    /**
     * Bind the Manager-assigned cutoff, Queue worker and persistence services without registering or starting execution.
     *
     * @param JobQueueRunnerSettings $settings Required assigned identity, queue, and execution settings.
     * @param JobRepository $repository Job persistence.
     * @param JobWorker $jobWorker Worker selected by the server.
     * @param ProcessRegistrationRepository $records Activity reporting storage; the runner never manages registrations.
     * @return void
     */
    public function __construct(
            private readonly JobQueueRunnerSettings $settings,
            private readonly JobRepository $repository,
            private readonly JobWorker $jobWorker,
            private readonly ProcessRegistrationRepository $records
    ) {
        Debug::info('Runner initialized: id=' . $settings->runnerId . ', queue=' . $settings->queueName . ', claiming_deadline=' . gmdate('Y-m-d H:i:s', (int) $settings->claimDeadline) . ' UTC', __METHOD__);
    }

    /**
     * Process the assigned Queue until the Manager-owned cutoff, finishing any Job claimed before that time.
     *
     * @return int Number of jobs whose terminal status was saved.
     * @throws \Throwable If reading progress or persisting job status fails.
     */
    public function run(): int {
        Debug::trace('Entering', __METHOD__);
        try {
            $settings = $this->settings;
            $queue = (new JobQueueFactory())->createQueue($settings->queueName);
            $activity = RunnerActivity::start($this->records, $settings->runnerId, $settings->heartbeatIntervalSeconds);
            try {
                $activity->heartbeat(RunnerStatus::WAITING_FOR_JOB);
                $deadline = $settings->claimDeadline;
                $processed = 0;
                while (microtime(true) < $deadline) {
                    $activity->heartbeat(RunnerStatus::WAITING_FOR_JOB);
                    $completed = $this->executeNextJob($activity, $queue);
                    if ($completed !== null) {
                        $processed += $completed;
                        continue;
                    }
                    // Sleep only after an empty claim; queued work is processed without delay.
                    $pauseUntil = \min($deadline, microtime(true) + $settings->pollIntervalMs / 1000);
                    while (($remaining = $pauseUntil - microtime(true)) > 0) {
                        $activity->heartbeat();
                        \usleep((int) \min(1_000_000, \ceil($remaining * 1_000_000)));
                    }
                }
                $activity->heartbeat(RunnerStatus::SHUTTING_DOWN);
                try {
                    $this->records->reportRunnerResult($settings->runnerId, RunnerResult::completed());
                } catch (\Throwable $reportError) {
                    Debug::exception($reportError, __METHOD__);
                }
                return $processed;
            } finally {
                RunnerActivity::stop();
            }
        } catch (\Throwable $error) {
            try {
                $this->records->reportRunnerResult($this->settings->runnerId, RunnerResult::failed($error));
            } catch (\Throwable $reportError) {
                // Preserve the original failure if persistence itself is unavailable.
                Debug::exception($reportError, __METHOD__);
            }
            throw $error;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Process at most one complete job without sleeping, for an event-driven manager.
     * @return int|null One completed job, zero for a lost claim, or null when no work was claimed.
     */
    public function runOnce(): ?int {
        if (microtime(true) >= $this->settings->claimDeadline) {
            return null;
        }
        $activity = $this->inlineActivity === null ? $this->inlineActivity = RunnerActivity::start($this->records, $this->settings->runnerId, $this->settings->heartbeatIntervalSeconds) : $this->inlineActivity->activate();
        try {
            $activity->heartbeat(RunnerStatus::WAITING_FOR_JOB);
            return $this->executeNextJob($activity, (new JobQueueFactory())->createQueue($this->settings->queueName));
        } finally {
            RunnerActivity::stop();
        }
    }

    /**
     * Shared single-job execution with claim ownership checks before loading and finishing.
     * @param RunnerActivity $activity Current runner activity.
     * @param JobQueue $queue Application-facing queue.
     * @return int|null Saved completions, or null when no eligible work exists.
     */
    private function executeNextJob(RunnerActivity $activity, JobQueue $queue): ?int {
        $settings = $this->settings;
        $jobWorker = $this->jobWorker;
        $runningJob = $this->repository->pullJob($queue->name(), $settings->runnerId, $settings->jobTimeout);
        if ($runningJob === null) {
            return null;
        }

        Debug::info('Job started: id=' . $runningJob->id() . ', queue=' . $settings->queueName . ', runner=' . $settings->runnerId, __METHOD__);
        $activity->heartbeat(RunnerStatus::PROCESSING_JOB);
        // Load input explicitly only after owning the claim. One read assembles both application objects.
        $loaded = $this->repository->getJob($runningJob->token());
        if ($loaded === null) {
            throw new \RuntimeException('The claimed job could not be loaded.');
        }
        if ($loaded['job']->runnerId() !== $settings->runnerId || $loaded['job']->status() !== JobStatus::IN_PROGRESS) {
            return 0;
        }
        try {
            $jobResult = $jobWorker->executeJob($loaded['job'], $loaded['payload'], $queue);
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
            $jobResult = JobResult::failed(\trim($error->getMessage()) !== '' ? $error->getMessage() : $error::class);
        }
        // Use reported progress from this attempt, never another runner's replacement execution.
        $currentJob = $this->repository->peekJob($runningJob->token());
        if ($currentJob === null || $currentJob->runnerId() !== $settings->runnerId || $currentJob->status() !== JobStatus::IN_PROGRESS) {
            return 0;
        }
        // Application objects describe completion; storage only maps the finished snapshot.
        $this->repository->finishJob($currentJob->withResult($jobResult));

        return 1;
    }
}
