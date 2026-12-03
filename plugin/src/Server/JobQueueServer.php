<?php

/**
 * Joup Queue
 *
 * Compatibility entry for existing CLI integrations; manager selection belongs to its factory.
 *
 * File: JobQueueServer.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server;

use JOUP\Queue\Server\Application\JobQueueManager;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\Repository\JobRepository;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;

/**
 * Compatibility entry for existing CLI integrations; manager selection belongs to its factory.
 */
final class JobQueueServer {

    /**
     * Accept the established CLI dependencies without creating native processes here.
     */
    public function __construct(private readonly ProcessRegistrationRepository $records,
            private readonly ProcessLauncher $launcher, private readonly ProcessControl $processes,
            private readonly JobRepository $jobs, private readonly JobWorkerCatalog $workers) {
        
    }

    /**
     * @return int|array{admitted:bool,started:int,errors:array<int,string>} Execution summary.
     */
    public function run(JobQueueServerSettings $settings): int|array {
        return JobQueueManager::create($settings->getString('trigger'), $this->records, $this->jobs,
                        $this->workers, $this->launcher, $this->processes, $settings)->run($settings);
    }
}
