<?php

/**
 * Joup Queue
 *
 * Report only the current Runner's own activity; Jobs report their own activity separately.
 *
 * File: RunnerActivity.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Service;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\RunnerStatus;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;

/**
 * Report only the current Runner's own activity; Jobs report their own activity separately.
 */
final class RunnerActivity {

    private static ?self $current = null;
    private int $nextHeartbeatAt = 0;
    private string $state = RunnerStatus::PENDING_STARTUP;

    /**
     * @var string|null Last state successfully persisted; unchanged reports write only activity.
     */
    private ?string $reportedState = null;

    /**
     * @param ProcessRegistrationRepository $records Activity storage.
     * @param string $runnerId Parent-assigned identity.
     * @param int $intervalSeconds Reporting interval.
     * @return void
     */
    private function __construct(private readonly ProcessRegistrationRepository $records, private readonly string $runnerId, private readonly int $intervalSeconds) {
        
    }

    /**
     * Set the process-local reporter. This neither creates nor adopts a registration.
     * @param ProcessRegistrationRepository $records Activity storage.
     * @param string $runnerId Parent-assigned identity, used without interpretation or validation.
     * @param int $intervalSeconds Reporting interval.
     * @return self Current reporter.
     */
    public static function start(ProcessRegistrationRepository $records, string $runnerId, int $intervalSeconds): self {
        Debug::trace('Entering', __METHOD__);
        try {
            if (self::$current !== null) {
                throw new \LogicException('A runner is already executing in this process.');
            }
            return (new self($records, $runnerId, $intervalSeconds))->activate();
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Resume an inline runner between jobs without resetting its heartbeat interval.
     */
    public function activate(): self {
        if (self::$current !== null) {
            throw new \LogicException('A runner is already executing in this process.');
        }
        return self::$current = $this;
    }

    /**
     * @return self|null Current activity reporter, never the manager.
     */
    public static function current(): ?self {
        Debug::trace('Entering', __METHOD__);
        try {
            return self::$current;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Return the active Runner's assigned interval without reading persistence.
     * Direct repository callers outside a Runner use the invocation's configured interval.
     *
     * @return int Heartbeat interval in seconds.
     */
    public static function heartbeatIntervalSeconds(): int {
        return self::$current?->intervalSeconds ?? JobQueueServerSettings::current()->getInt('heartbeat_interval_seconds');
    }

    /**
     * Track Runner state and report activity to shared heartbeat storage when the interval has elapsed.
     * The first report and the transition to shutdown are immediate.
     *
     * @param string|null $state New lifecycle state, or null to retain the current state.
     */
    public function heartbeat(?string $state = null): void {
        $shuttingDown = $state === RunnerStatus::SHUTTING_DOWN && $state !== $this->state;
        $this->state = $state ?? $this->state;
        $now = \time();
        if ($now < $this->nextHeartbeatAt && !$shuttingDown) {
            return;
        }

        Debug::trace('Entering', __METHOD__);
        try {
            $at = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if ($this->state !== $this->reportedState) {
                $this->records->reportRunnerStatus($this->runnerId, new RunnerStatus($this->state, $at));
                $this->reportedState = $this->state;
            } else {
                $this->records->heartbeatRunner($this->runnerId, $at);
            }
        } catch (\Throwable $error) {
            Debug::exception($error, __METHOD__);
        } finally {
            $this->nextHeartbeatAt = $now + $this->intervalSeconds;
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return void Clear process-local reporting only; the manager owns registration cleanup.
     */
    public static function stop(): void {
        Debug::trace('Entering', __METHOD__);
        try {
            self::$current = null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
