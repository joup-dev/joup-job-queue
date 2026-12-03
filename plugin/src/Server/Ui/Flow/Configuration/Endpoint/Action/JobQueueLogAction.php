<?php

/**
 * Joup Queue
 *
 * Load recent configured logging output for the Logging tab.
 *
 * File: JobQueueLogAction.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action;

use JOUP\Queue\Server\Infrastructure\Logging\LogReader;

/** Read-only log retrieval; authorization and path selection belong to the adapter. */
final class JobQueueLogAction {

    /** @param LogReader $reader Storage-independent bounded log reader. */
    public function __construct(private readonly LogReader $reader) {
        
    }

    /**
     * @param string|null $path Configured local log path, never a request parameter.
     * @return array{text:string,message:string,available:bool} Recent log output and availability information.
     */
    public function handleActionRequest(?string $path): array {
        $shared = $path === null || $path === '';
        $snapshot = $this->reader->read($path, $shared);
        if (!$shared && !$snapshot['available']) {
            $fallback = $this->reader->read(null, true);
            $warning = 'The configured log file is not accessible. ';
            $warning .= $fallback['available'] ? 'Showing the default PHP log file.' : 'The default PHP log file is also unavailable.';
            $fallback['message'] = $warning . ($fallback['message'] === '' ? '' : ' ' . $fallback['message']);
            return $fallback;
        }
        return $snapshot;
    }
}
