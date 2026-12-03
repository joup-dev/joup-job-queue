<?php

/**
 * Joup Queue
 *
 * Verify queue behavior using isolated test fixtures.
 *
 * File: function-tracing.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// Tracing requires WordPress debugging under the shared Debug contract.
define('WP_DEBUG', true);
// php tests/function-tracing.php
require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Shared\JobResult;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Client\Api\JobQueueFactory;

function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$log = tempnam(sys_get_temp_dir(), 'jobqueue-tracing-');
if ($log === false) {
    throw new RuntimeException('Could not create an isolated trace log.');
}
$previousLog = ini_get('error_log');
ini_set('error_log', $log);
Debug::setPrefix('[JobQueueTest]');
Debug::setLogLevel(Debug::LEVEL_TRACE);
try {
    check((new JobQueueFactory())->createQueue(' Example ')->name() === 'example', 'Tracing preserves normal return values');
    try {
        (new JobQueueFactory())->createQueue('invalid queue');
        throw new LogicException('Invalid queue was accepted.');
    } catch (InvalidArgumentException $error) {
        check($error->getMessage() !== '', 'Tracing preserves thrown validation errors');
    }
    $result = JobResult::completed();
    check($result->isSuccessful() && $result->returnData() === null, 'Nested factory, constructor and getter traces preserve results');
    check(JobStatus::COMPLETED->isTerminal(), 'Enum methods remain usable with tracing');
    check(JobQueueServerSettings::defaults()['runtime_seconds'] > 0, 'Method-level tracing preserves settings defaults');

    $entries = file_get_contents($log);
    if ($entries === false) {
        throw new RuntimeException('Could not read trace log.');
    }
    $stack = [];
    $count = 0;
    foreach (explode("\n", trim($entries)) as $line) {
        if (!preg_match('/\[TRACE\]\[PID:(\d+)\]\[(.+)\] (Entering|Exiting)$/', $line, $match)) {
            throw new RuntimeException('Unexpected trace format: ' . $line);
        }
        if ((int) $match[1] !== getmypid()) {
            throw new RuntimeException('Trace identifies the wrong process.');
        }
        if ($match[3] === 'Entering') {
            $stack[] = $match[2];
            $count++;
        } elseif (array_pop($stack) !== $match[2]) {
            throw new RuntimeException('Exit trace does not match the active function.');
        }
    }
    check($count > 0 && $stack === [], 'Entry and exit traces remain paired across nesting, returns and exceptions');
    $defaultsContext = '[JOUP\\Queue\\Server\\Application\\Settings\\JobQueueServerSettings::defaults]';
    check(substr_count($entries, $defaultsContext . ' Entering') === 1
        && substr_count($entries, $defaultsContext . ' Exiting') === 1
        && !str_contains($entries, '{closure}'),
        'Defaults logs once at the method boundary without per-setting callback traces');
    $context = '[JOUP\\Queue\\Client\\Api\\JobQueueFactory::createQueue]';
    check(substr_count($entries, $context . ' Entering') === 2
            && substr_count($entries, $context . ' Exiting') === 2,
            'Factory validation failure emits its exit trace through finally');
} finally {
    Debug::setLogLevel(0);
    ini_set('error_log', (string) $previousLog);
    unlink($log);
}
