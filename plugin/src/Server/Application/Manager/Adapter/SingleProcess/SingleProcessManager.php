<?php

/**
 * Joup Queue
 *
 * Execute whole jobs sequentially: WP-Cron returns when idle, CLI polls within its time budget.
 *
 * File: SingleProcessManager.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Manager\Adapter\SingleProcess;

use function JOUP\Queue\Shared\Html\esc_html;

use JOUP\Queue\Server\Application\JobQueueManager;
use JOUP\Queue\Server\Application\JobQueueRunner;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueRunnerSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Shared\Debug;

/**
 * Execute whole jobs sequentially: WP-Cron returns when idle, CLI polls within its time budget.
 */
final class SingleProcessManager extends JobQueueManager {

    /**
     * Inject shared execution services; no native process dependencies are used.
     * @param ProcessRegistrationRepository $records Manager/Runner assignments and diagnostics.
     * @param JobRepository $jobs Job claims, completion and timeout recovery.
     * @param JobWorkerCatalog $workers Queue handlers registered in this process.
     * @param string $context WP-Cron or System Cron trigger selected by the factory.
     */
    public function __construct(private readonly ProcessRegistrationRepository $records,
            private readonly JobRepository $jobs, private readonly JobWorkerCatalog $workers,
            private readonly string $context) {
        
    }

    /**
     * Clean up prior executions, obtain admission, and reuse Runners in round-robin order.
     * Each round attempts one whole Job per Queue. WP-Cron exits on an empty round;
     * System Cron waits and polls again until Runtime minus Runtime Buffer.
     * Saved registrations are finished in finally, including partial startup failure.
     * @param JobQueueServerSettings $settings Invocation policy mapped to the trigger.
     * @return array{admitted:bool,started:int,errors:array<int,string>} Summary; started counts saved terminal Job outcomes.
     * @throws \Throwable When startup, claiming, execution activity or persistence fails.
     */
    public function run(JobQueueServerSettings $settings): int|array {
        $executionStart = microtime(true);
        $settings = $settings->forContext($this->context);
        if ($this->context === self::SYSTEM_CRON) {
            JobQueueServerSettings::configure($settings);
        }
        $result = ['admitted' => false, 'started' => 0, 'errors' => []];
        if (!$settings->getBool($this->context . '_enabled')) {
            $trigger = $this->context === self::WP_CRON ? 'WP-Cron' : 'System Cron';
            Debug::info($trigger . ' Manager not started: ' . $trigger . ' is disabled.', __METHOD__);
            return $result;
        }
        Debug::info('Manager invocation: trigger=' . $this->context . ', mode=single_process', __METHOD__);
        $queues = $this->workers->queueNames();
        $selected = $settings->getString('queue_name');
        if ($selected !== '') {
            if (!in_array($selected, $queues, true)) {
                throw new \InvalidArgumentException('No worker is registered for queue: ' . esc_html($selected));
            }
            $queues = [$selected];
        }
        $this->records->cleanupHistory($settings->getInt('history_retention_hours'));
        $this->jobs->recoverStaleJobs();
        $this->jobs->expireJobs();
        if ($queues === []) {
            return $result;
        }
        $web = $this->context === self::WP_CRON;
        $runtime = $settings->getInt('runtime_seconds');
        $buffer = $settings->getInt('runtime_buffer_seconds');
        $deadline = $executionStart + $runtime - $buffer;
        if (microtime(true) >= $deadline) {
            return $result;
        }
        $timeout = $settings->getInt('job_timeout');
        $heartbeat = $settings->getInt('heartbeat_interval_seconds');
        $managerId = $this->records->reserveManager($settings->getInt('max_parents'), $timeout, [], $this->context, 'single_process');
        if ($managerId === null) {
            return $result;
        }
        $result['admitted'] = true;
        Debug::info('Manager started: id=' . $managerId . ', queues=' . count($queues) . ', claiming_deadline=' . gmdate('Y-m-d H:i:s', (int) $deadline) . ' UTC', __METHOD__);
        $runners = [];
        $failure = null;
        $executingRunnerId = null;
        $nextHeartbeat = time() + $heartbeat;
        try {
            // Save every assignment before beginning round-robin execution.
            foreach ($queues as $name) {
                $assignment = new JobQueueRunnerSettings(bin2hex(random_bytes(16)), $name, $deadline,
                        $settings->getInt('poll_interval_ms'), $heartbeat, $timeout);
                $runnerId = $this->records->createRunner($managerId, $assignment);
                $runners[$name] = ['id' => $runnerId, 'runner' => null];
                $runners[$name]['runner'] = new JobQueueRunner($assignment, $this->jobs,
                        $this->workers->find($name), $this->records);
            }
            do {
                $claimed = false;
                foreach ($runners as $runner) {
                    if (microtime(true) >= $deadline) {
                        break 2;
                    }
                    $executingRunnerId = $runner['id'];
                    $completed = $runner['runner']->runOnce();
                    $this->heartbeat($managerId, $heartbeat, $nextHeartbeat);
                    $executingRunnerId = null;
                    if ($completed !== null) {
                        $claimed = true;
                    }
                    $result['started'] += $completed ?? 0;
                }
                if (!$claimed) {
                    if ($web) {
                        break;
                    }
                    $this->pause($settings, $deadline, $managerId, $nextHeartbeat);
                }
            } while (microtime(true) < $deadline);
            return $result;
        } catch (\Throwable $error) {
            $failure = $error->getMessage();
            throw $error;
        } finally {
            Debug::info('Manager execution ended: id=' . $managerId . ', jobs=' . $result['started'] . ', error=' . ($failure ?? 'none'), __METHOD__);
            foreach ($runners as $runner) {
                try {
                    $this->records->finishRunner($runner['id'], $runner['id'] === $executingRunnerId ? $failure : null);
                } catch (\Throwable $error) {
                    Debug::fatal('Runner history save failed: ' . $error->getMessage());
                }
            }
            try {
                $this->records->finishManager($managerId, $failure);
            } catch (\Throwable $error) {
                Debug::fatal('Manager history save failed: ' . $error->getMessage());
            }
        }
    }

    /**
     * Wait only after an empty System Cron round, bounded by the claiming deadline.
     * Only this Manager reports its own idle activity; descendant health is read from heartbeat storage.
     * @param JobQueueServerSettings $settings Polling and heartbeat intervals.
     * @param float $deadline Shared claiming cutoff in Unix seconds.
     * @param string $managerId Active inline Manager identity.
     * @param int $nextHeartbeat Next Manager report time, advanced after reporting.
     */
    private function pause(JobQueueServerSettings $settings, float $deadline, string $managerId, int &$nextHeartbeat): void {
        $until = min($deadline, microtime(true) + $settings->getInt('poll_interval_ms') / 1000);
        while (($remaining = $until - microtime(true)) > 0) {
            $this->heartbeat($managerId, $settings->getInt('heartbeat_interval_seconds'), $nextHeartbeat);
            usleep((int) min(1000000, ceil($remaining * 1000000)));
        }
    }

    /**
     * @param string $managerId Own identity.
     * @param int $interval Reporting interval.
     * @param int $next Next own report time.
     */
    private function heartbeat(string $managerId, int $interval, int &$next): void {
        $now = time();
        if ($now < $next) {
            return;
        }
        try {
            $this->records->heartbeatManager($managerId);
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        }
        $next = $now + $interval;
    }
}
