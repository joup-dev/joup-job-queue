<?php

/**
 * Joup Queue
 *
 * Verify retry-limit validation, stored Job policy and timeout recovery using isolated fixtures.
 *
 * File: job-retry-limit.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';

use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Shared\JobStatus;

/**
 * Assert retry validation or execution behavior.
 */
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
foreach (range(0, 10) as $limit) {
    foreach ([$limit, (string) $limit] as $value) {
        check(Settings::fromArray(['retry_limit' => $value])->getInt('retry_limit') === $limit,
                'Retry limit ' . var_export($value, true) . ' is accepted as a whole number');
    }
}
$jobs = new ClientTestJobRepository();
$jobs->now = new DateTimeImmutable();
foreach ([0, 1, 3, 10] as $limit) {
    Settings::configure(Settings::fromArray(['retry_limit' => $limit]));
    $job = $jobs->createJob('retry_' . $limit, 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(2));
    check($job->retryCount() === 0 && $job->retryLimit() === $limit, 'New job stores retry limit ' . $limit . ' with zero retries');
    // Raising or lowering the global limit cannot change an already-created Job.
    Settings::configure(Settings::fromArray(['retry_limit' => $limit === 10 ? 0 : 10]));
    for ($attempt = 0; $attempt <= $limit; $attempt++) {
        $owner = str_pad(dechex($attempt + 1), 32, '0', STR_PAD_LEFT);
        $running = $jobs->pullJob($job->type(), $owner, 10);
        check($running !== null && $running->retryCount() === $attempt && $running->retryLimit() === $limit,
                'Claim preserves retry count and original limit for attempt ' . ($attempt + 1));
        $jobs->updateJobProgress($running, new \JOUP\Queue\Shared\JobProgress(2, 1, 0));
        check($jobs->recoverStaleJobs() === 0, 'Fresh activity does not consume a retry');
        $jobs->now = $jobs->now->modify('+11 seconds');
        check($jobs->recoverStaleJobs() === 1, 'Timed-out attempt is handled once');
        $state = $jobs->peekJob($job->token());
        if ($attempt < $limit) {
            check($state->status() === JobStatus::PENDING && $state->retryCount() === $attempt + 1
                    && $state->progress()->successfulItems() === 0 && $state->completedAt() === null,
                    'Timeout schedules the next permitted retry and resets attempt state');
        } else {
            check($state->status() === JobStatus::FAILED && $state->retryCount() === $limit
                    && $state->progress()->successfulItems() === 1 && $state->completedAt() !== null
                    && str_contains($jobs->getJob($state->token())['job']->result()->errorMessage(), 'retry limit exhausted'),
                    'Exhausted limit fails the job and preserves its final attempt progress');
        }
        check($jobs->recoverStaleJobs() === 0, 'Repeated cleanup does not add another retry');
    }
    check($jobs->pullJob($job->type(), str_repeat('f', 32), 10) === null, 'Failed job cannot be claimed again');
    $summary = $jobs->peekQueue($job->type())[0];
    check($summary->retryCount() === $limit && $summary->retryLimit() === $limit, 'Lightweight queue metadata exposes retries and the stored limit');
}
Settings::configure(Settings::fromArray(['retry_limit' => 3]));
$ordinary = $jobs->createJob('ordinary_failure', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
$ordinary = $jobs->pullJob('ordinary_failure', str_repeat('e', 32), 10);
$jobs->finishJob($ordinary->withResult(\JOUP\Queue\Shared\JobResult::failed('Worker rejected input')));
$jobs->now = $jobs->now->modify('+11 seconds');
check($jobs->recoverStaleJobs() === 0 && $jobs->peekJob($ordinary->token())->status() === JobStatus::FAILED
        && $jobs->peekJob($ordinary->token())->retryCount() === 0, 'Worker-reported failures remain terminal without automatic timeout retries');
$previousSettings = Settings::current();
foreach ([-1, 11, 99, 101, '-1', '11', 1.5, '1.5', 'invalid', '', null, true, []] as $invalid) {
    $rejected = false;
    try {
        Settings::configure(Settings::fromArray(['retry_limit' => $invalid]));
    } catch (InvalidArgumentException $error) {
        $rejected = true;
        check(str_contains($error->getMessage(), 'Retry limit must be a whole number between 0 and 10.'),
                'Invalid retry limit ' . var_export($invalid, true) . ' reports the allowed range');
    }
    check($rejected, 'Invalid retry limit is rejected rather than clamped or accepted');
    check(Settings::current() === $previousSettings,
            'Rejected settings leave the active configuration unchanged');
    check($jobs->peekJob($ordinary->token())->retryLimit() === 3,
            'Rejected settings leave the existing Job retry limit unchanged');
}
