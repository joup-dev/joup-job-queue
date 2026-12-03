<?php

/**
 * Joup Queue
 *
 * Assigned runner input loaded from its manager-created registration.
 *
 * File: JobQueueRunnerSettings.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Settings;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Shared\Normalize;

/**
 * Assigned runner input loaded from its manager-created registration.
 */
final class JobQueueRunnerSettings {

    /**
     * @var string Canonical Queue name normalized without constructing a Queue.
     */
    public readonly string $queueName;

    /**
     * Receive the Manager-assigned identity, absolute claiming cutoff and Queue policy.
     * Runtime and Runtime Buffer belong to the Manager and are not duplicated here.
     *
     * @param string $runnerId Required identity assigned by the manager.
     * @param string $queueName Registered queue assigned by the manager.
     * @param float $claimDeadline Manager-assigned absolute claiming cutoff in Unix seconds.
     * @param int $pollIntervalMs Pause before the next queue check.
     * @param int $heartbeatIntervalSeconds Activity reporting interval.
     * @param int $jobTimeout Job and process inactivity timeout in seconds.
     * @return void
     * @throws \InvalidArgumentException When the queue name or execution policy is invalid.
     */
    public function __construct(
            public readonly string $runnerId,
            string $queueName,
            public readonly float $claimDeadline,
            public readonly int $pollIntervalMs,
            public readonly int $heartbeatIntervalSeconds,
            public readonly int $jobTimeout
    ) {
        Debug::trace('Entering', __METHOD__);
        try {
            foreach ([
        'poll_interval_ms' => $pollIntervalMs,
        'heartbeat_interval_seconds' => $heartbeatIntervalSeconds,
        'job_timeout' => $jobTimeout,
            ] as $key => $value) {
                $rule = JobQueueServerSettings::RULES[$key];
                if ($value < $rule['min'] || $value > $rule['max']) {
                    throw new \InvalidArgumentException(\ucfirst(\str_replace('_', ' ', $key))
                                    . ' must be between ' . $rule['min'] . ' and ' . $rule['max'] . '.');
                }
            }
            if ($heartbeatIntervalSeconds >= $jobTimeout) {
                throw new \InvalidArgumentException('The heartbeat interval must be shorter than the job timeout.');
            }
            if (!is_finite($claimDeadline) || $claimDeadline <= 0) {
                throw new \InvalidArgumentException('Claim deadline must be a positive finite timestamp.');
            }
            $this->queueName = Normalize::jobqueueIdentifier($queueName);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
