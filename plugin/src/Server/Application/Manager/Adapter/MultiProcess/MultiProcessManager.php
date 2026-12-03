<?php

/**
 * Joup Queue
 *
 * Own one Manager registration and poll its per-Queue Runner supervisors.
 *
 * File: MultiProcessManager.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Manager\Adapter\MultiProcess;

use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\JobQueueManager;
use JOUP\Queue\Server\Application\JobQueueProcessSupervisor;
use JOUP\Queue\Server\Application\JobQueueRunner;
use JOUP\Queue\Server\Application\RunnerResult;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Shared\Debug;

/**
 * Own one Manager registration and poll its per-Queue Runner supervisors.
 */
final class MultiProcessManager extends JobQueueManager {

    /**
     * @param ProcessRegistrationRepository $records Manager/runner registration storage.
     * @param ProcessLauncher $launcher Native runner handles shared by manager objects.
     * @param ProcessControl $processes Native identity checks and stale-process termination.
     * @param JobRepository $jobs Job persistence and timeout recovery.
     * @param JobWorkerCatalog $workers Registered application workers.
     * @param string $context WP-Cron or System Cron trigger selected by the factory.
     * @return void
     */
    public function __construct(
            private readonly ProcessRegistrationRepository $records,
            private readonly ProcessLauncher $launcher,
            private readonly ProcessControl $processes,
            private readonly JobRepository $jobs,
            private readonly JobWorkerCatalog $workers,
            private readonly string $context = JobQueueManager::SYSTEM_CRON
    ) {
        
    }

    /**
     * @param JobQueueServerSettings $settings Normalized CLI/Cron invocation.
     * @return int|array{admitted:bool,started:int,errors:array<int,string>} Runner count or server startup summary.
     */
    public function run(JobQueueServerSettings $settings): int|array {
        if ($this->context !== self::SYSTEM_CRON) {
            throw new \InvalidArgumentException('Multi-Process execution is available only through System Cron.');
        }
        JobQueueLicense::requireMultiProcess();
        $executionStart = microtime(true);
        Debug::trace('Entering', __METHOD__);
        try {
            $settings = $settings->forContext($this->context);
            JobQueueServerSettings::configure($settings);
            if ($settings->getString('mode') === 'runner') {
                $assigned = $this->records->getRunnerSettings($settings->getString('runner_id'));
                if ($assigned === null) {
                    throw new \RuntimeException('The runner registration is missing or is not a child registration.');
                }
                $worker = $this->workers->find($assigned->queueName);
                if ($worker === null) {
                    $error = new \RuntimeException('No worker is registered for the assigned queue: ' . $assigned->queueName);
                    try {
                        $this->records->reportRunnerResult($assigned->runnerId, RunnerResult::failed($error));
                    } catch (\Throwable $reportError) {
                        Debug::exception($reportError, __METHOD__);
                    }
                    throw $error;
                }
                return (new JobQueueRunner($assigned, $this->jobs, $worker, $this->records))->run();
            }
            if (!$settings->getBool($this->context . '_enabled')) {
                $trigger = $this->context === self::WP_CRON ? 'WP-Cron' : 'System Cron';
                Debug::info($trigger . ' Manager not started: ' . $trigger . ' is disabled.', __METHOD__);
                return ['admitted' => false, 'started' => 0, 'errors' => []];
            }
            Debug::info('Manager invocation: trigger=' . $this->context . ', mode=multi_process', __METHOD__);
            $deadline = $executionStart + $settings->getInt('runtime_seconds') - $settings->getInt('runtime_buffer_seconds');
            $this->records->cleanupHistory($settings->getInt('history_retention_hours'));
            // CLI children use their own runtime; the initiating web request's limit is not a runner limit.
            $queues = $settings->getProcessCounts($this->workers->queueNames());
            // Only runner children may be terminated. Server/manager objects are never process targets.
            $identity = $this->processes->getIdentity(\getmypid());
            $this->cleanOrphanedRunners($identity['host_id']);
            $this->jobs->recoverStaleJobs();
            $this->jobs->expireJobs();
            $result = ['admitted' => false, 'started' => 0, 'errors' => []];
            if ($queues === [] || microtime(true) >= $deadline) {
                return $result;
            }
            $managerId = $this->records->reserveManager($settings->getInt('max_parents'),
                    $settings->getInt('job_timeout'), $identity, $this->context, 'multi_process');
            if ($managerId === null) {
                return $result;
            }
            $result['admitted'] = true;
            Debug::info('Manager started: id=' . $managerId . ', queues=' . count($queues) . ', claiming_deadline=' . gmdate('Y-m-d H:i:s', (int) $deadline) . ' UTC', __METHOD__);
            $supervisors = [];
            $startupError = null;
            $nextHeartbeat = time() + $settings->getInt('heartbeat_interval_seconds');
            try {
                foreach (array_keys($queues) as $name) {
                    $supervisors[$name] = new JobQueueProcessSupervisor($managerId, (string) $name, $deadline,
                            $settings, $this->records, $this->launcher, $this->processes, $this->jobs);
                }
                foreach ($supervisors as $supervisor) {
                    $supervisor->start();
                }
            } catch (\Throwable $error) {
                $startupError = $error->getMessage();
                foreach ($supervisors as $supervisor) {
                    $supervisor->stopReplacements();
                }
                throw $error;
            } finally {
                // One Manager owns all queues. Even partial startup must supervise every launched handle.
                while (true) {
                    if ($supervisors !== [] && time() >= $nextHeartbeat) {
                        try {
                            $this->records->heartbeatManager($managerId);
                        } catch (\Throwable $error) {
                            Debug::exception($error, __METHOD__);
                        }
                        $nextHeartbeat = time() + $settings->getInt('heartbeat_interval_seconds');
                    }
                    foreach ($supervisors as $name => $supervisor) {
                        try {
                            if ($supervisor->poll()) {
                                $result['started'] += $supervisor->getStartedCount();
                                $result['errors'] = array_merge($result['errors'], $supervisor->getErrors());
                                unset($supervisors[$name]);
                            }
                        } catch (\Throwable $error) {
                            // Failed persistence must not abandon native handles or block other Queues.
                            Debug::exception($error, __METHOD__);
                        }
                    }
                    if ($supervisors === []) {
                        try {
                            $this->records->finishManager($managerId,
                                    $startupError ?? ($result['errors'] === [] ? null : implode("\n", $result['errors'])));
                        } catch (\Throwable $error) {
                            Debug::exception($error, __METHOD__);
                        }
                        Debug::info('Manager execution ended: id=' . $managerId . ', runners_launched=' . $result['started'] . ', errors=' . count($result['errors']), __METHOD__);
                        // Final status is best-effort. Startup cleanup handles any registration left active.
                        break;
                    }
                    usleep(1_000_000);
                }
            }
            return $result;
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
            throw $error;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $hostId Current host identity.
     * @return void Stop only verified stale local runner children; never terminate the server process.
     */
    private function cleanOrphanedRunners(string $hostId): void {
        Debug::trace('Entering', __METHOD__);
        try {
            foreach ($this->records->getOrphanedChildren($hostId) as $runner) {
                try {
                    if ($this->processes->terminate($runner)) {
                        $this->records->finishRunner($runner['id'], 'Orphaned native runner terminated after its heartbeat timeout.');
                    }
                } catch (\Throwable $error) {
                    Debug::exception($error, __METHOD__);
                }
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
