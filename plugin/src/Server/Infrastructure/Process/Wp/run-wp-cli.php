<?php

/**
 * Joup Queue
 *
 * Provide the run-wp-cli component for Joup Queue.
 *
 * File: run-wp-cli.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

// Replace this bootstrap's argv with the original WP-CLI entry point and child arguments.
\array_shift($argv);
$argc = \count($argv);
$_SERVER['argv'] = $argv;
$_SERVER['argc'] = $argc;
if ($argc === 0 || !\is_file($argv[0])) {
    // STDERR is the CLI diagnostic stream; WordPress has not loaded and WP_Filesystem does not apply.
    \fwrite(STDERR, "The WP-CLI entry point is unavailable.\n");
    exit(1);
}
require $argv[0];
