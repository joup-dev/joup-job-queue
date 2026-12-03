<?php

/**
 * Joup Queue
 *
 * Read-only queue monitoring snapshot, without job input or result payloads.
 *
 * File: JobQueueStatusDto.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Dto;

/**
 * Summary counts and bounded lists with timestamps in the configured site timezone.
 */
final class JobQueueStatusDto {

    /**
     * @param array<string,int> $counts Counts grouped by displayed job state.
     * @param list<array<string,mixed>> $jobs Recent job metadata and bounded error messages.
     * @param list<array<string,mixed>> $managers Recent manager identities and health.
     * @param list<array<string,mixed>> $runners Recent runner identities, state and health.
     * @param string $sampledAt Snapshot time in the configured site timezone.
     */
    public function __construct(
            public readonly array $counts,
            public readonly array $jobs,
            public readonly array $managers,
            public readonly array $runners,
            public readonly string $sampledAt
    ) {
        
    }
}
