<?php

/**
 * Joup Queue
 *
 * Simulate transaction outcomes, including errors that ROLLBACK clears.
 *
 * File: claim-deadlock.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Shared\JobStatus;

define('ARRAY_A', 'ARRAY_A');
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}

/**
 * Simulate transaction outcomes, including errors that ROLLBACK clears.
 */
final class ClaimDatabase {
    public string $prefix = 'fixture_', $last_error = '';
    public mixed $dbh = null;
    public int $starts = 0, $rollbacks = 0, $probes = 0;
    public bool $committed = false, $inProgress = false;
    public bool $available = true;
    private bool $injected = false;
    public function __construct(public string $phase, public int $errorCode = 1213, public bool $failRollback = false) {}
    public function prepare(string $query, mixed ...$args): string { return $query; }
    private function inject(string $phase): void {
        if (!$this->injected && $this->phase === $phase) {
            $this->injected = true;
            throw new mysqli_sql_exception('Database claim failure', $this->errorCode);
        }
    }
    public function query(string $query): int|false {
        if ($query === 'START TRANSACTION') { $this->starts++; return 0; }
        if ($query === 'ROLLBACK') {
            $this->rollbacks++;
            $this->last_error = $this->failRollback ? 'Rollback failed' : '';
            $this->inProgress = false;
            return $this->failRollback ? false : 0;
        }
        if ($query === 'COMMIT') { $this->inject('commit'); $this->committed = $this->inProgress; return 0; }
        if (str_starts_with($query, 'INSERT INTO ')) { $this->inject('heartbeat'); return 1; }
        if (str_starts_with($query, 'UPDATE ')) { $this->inject('update'); $this->inProgress = true; return 1; }
        throw new LogicException('Unexpected query: ' . $query);
    }
    public function get_var(string $query): ?string {
        if (!str_starts_with($query, 'SELECT 1') || str_contains($query, 'FOR UPDATE')
                || !str_contains($query, 'scheduled_at <= UTC_TIMESTAMP()')) {
            throw new LogicException('Unexpected idle probe: ' . $query);
        }
        $this->probes++;
        return $this->available ? '1' : null;
    }
    public function get_row(string $query, string $output): ?array {
        $claim = str_contains($query, 'FOR UPDATE SKIP LOCKED');
        $this->inject($claim ? 'select' : 'reload');
        if ($claim && (!$this->available || $this->committed)) { return null; }
        return ['id' => 1, 'job_token' => str_repeat('a', 64), 'type' => 'probe', 'data' => '[]', 'result' => null,
            'status' => $this->inProgress ? 10 : 0, 'owner_user_id' => 7, 'owner_email' => 'fixture@example.invalid',
            'total_items' => 1, 'successful_items' => 0, 'failed_items' => 0, 'heartbeat_at' => '2026-01-01 00:00:00',
            'created_at' => '2026-01-01 00:00:00', 'expires_at' => '2099-01-01 00:00:00',
            'started_at' => '2026-01-01 00:00:00', 'completed_at' => null, 'error_message' => null, 'is_expired' => 0];
    }
}
$repository = new WpJobRepository();
foreach (['select', 'update', 'reload', 'heartbeat', 'commit'] as $phase) {
    $wpdb = new ClaimDatabase($phase);
    check($repository->pullJob('probe', str_repeat('b', 32), 900) === null
            && $wpdb->rollbacks === 1 && $wpdb->starts === 1 && !$wpdb->committed,
            'Deadlock during ' . $phase . ' rolls back and ends this poll without an internal retry');
    $job = $repository->pullJob('probe', str_repeat('b', 32), 900);
    check($job?->status() === JobStatus::IN_PROGRESS && $wpdb->committed && $wpdb->starts === 2,
            'Next poll can claim the job after ' . $phase . ' deadlock');
}
foreach ([1205, 1146] as $code) {
    $wpdb = new ClaimDatabase('update', $code);
    try {
        $repository->pullJob('probe', str_repeat('b', 32), 900);
        throw new LogicException('Database error was ignored: ' . $code);
    } catch (mysqli_sql_exception $error) {
        check($error->getCode() === $code && $wpdb->rollbacks === 1 && !$wpdb->committed,
                'Database error ' . $code . ' still propagates after rollback');
    }
}
$wpdb = new ClaimDatabase('update', 1213, true);
try {
    $repository->pullJob('probe', str_repeat('b', 32), 900);
    throw new LogicException('Rollback failure was ignored');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'Could not roll back job claim') && $error->getPrevious()?->getCode() === 1213,
            'Rollback failure propagates with the original deadlock attached');
}

$wpdb = new ClaimDatabase('none');
$wpdb->available = false;
$repository = new WpJobRepository();
$runner = str_repeat('b', 32);
check($repository->pullJob('probe', $runner, 900) === null && $wpdb->starts === 1 && $wpdb->probes === 0,
        'First empty claim uses the usual transaction');
check($repository->pullJob('probe', $runner, 900) === null && $wpdb->starts === 1 && $wpdb->probes === 1,
        'Subsequent empty poll uses only a non-locking probe');
$wpdb->available = true;
check($repository->pullJob('probe', $runner, 900)?->status() === JobStatus::IN_PROGRESS
        && $wpdb->starts === 2 && $wpdb->probes === 2,
        'A due job found by the probe is claimed in the usual transaction');
check($repository->pullJob('probe', $runner, 900) === null && $wpdb->starts === 3 && $wpdb->probes === 2,
        'After a successful claim the next poll skips the idle probe');
