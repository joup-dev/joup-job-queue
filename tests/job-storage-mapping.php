<?php

/**
 * Joup Queue
 *
 * Record storage projections/parameters while supplying a controlled persisted row.
 *
 * File: job-storage-mapping.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Shared\{JobPayload, JobProgress, JobResult, JobStatus};
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;

define('ARRAY_A', 'ARRAY_A');
function check(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}

/**
 * Record storage projections/parameters while supplying a controlled persisted row.
 */
final class MappingDatabase {
    public string $prefix = 'fixture_', $last_error = '';
    public int $reads = 0;
    public string $projection = '';
    public array $parameters = [];
    public array $updatedData = [], $updatedWhere = [];
    public bool $failWrite = false;
    public array $deletedWhere = [];
    public array $row = [
        'id' => 1, 'job_token' => 'token', 'type' => 'probe', 'status' => 10,
        'owner_user_id' => 7, 'owner_email' => 'fixture@example.invalid',
        'total_items' => 3, 'successful_items' => 1, 'failed_items' => 1,
        'created_at' => '2026-01-01 00:00:00', 'expires_at' => '2099-01-01 00:00:00',
        'started_at' => '2026-01-02 00:00:00', 'heartbeat_at' => '2026-01-02 00:00:01',
        'scheduled_at' => '2026-01-01 12:00:00',
        'completed_at' => null, 'runner_id' => 'runner', 'retry_count' => 0, 'retry_limit' => 3,
        'data' => '{invalid input', 'result' => '{invalid result', 'error_message' => 'Large error', 'is_expired' => 0,
    ];
    public function prepare(string $query, mixed ...$args): string { $this->parameters = $args; return $query; }
    public function get_row(string $query, string $output): array { $this->reads++; $this->projection = $query; return $this->row; }
    public function get_results(string $query, string $output): array {
        $this->projection = $query;
        return str_contains($query, 'SELECT id, type') ? [] : [$this->row];
    }
    /**
     * Capture a structured update while preserving injected database failures.
     */
    public function update(string $table, array $data, array $where, array $formats, array $whereFormats): int|false {
        $this->updatedData = $data;
        $this->updatedWhere = $where;
        return $this->query('UPDATE');
    }
    /**
     * Capture heartbeat removal independently of the Job snapshot update.
     */
    public function delete(string $table, array $where, array $formats): int|false {
        $this->deletedWhere = $where;
        return $this->query('DELETE');
    }
    public function query(string $query): int|false {
        if ($this->failWrite) { $this->last_error = 'Injected write failure'; return false; }
        return 1;
    }
}
$wpdb = new MappingDatabase(); $repository = new WpJobRepository();
$job = $repository->peekJob('token');
check($job->progress()->successfulItems() === 1 && $job->result() === null
        && !preg_match('/\b(data|result|error_message)\b/', $wpdb->projection),
        'Single peek uses metadata projection and does not decode payload or outcome JSON');
check(count($repository->peekQueue('probe')) === 1
        && !preg_match('/\b(data|result|error_message)\b/', $wpdb->projection),
        'Queue listing remains lightweight with invalid payload/outcome JSON');
try { $repository->getJobPayload('token', 'probe'); throw new LogicException('Corrupt input accepted'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'invalid JSON'), 'Explicit payload loading reports malformed input'); }
$wpdb->row['data'] = '{"nested":{"message":"hello"}}';
$wpdb->row['result'] = '{"output":"done"}';
$wpdb->row['status'] = 20; $wpdb->row['completed_at'] = '2026-01-02 00:01:00';
$before = $wpdb->reads; $loaded = $repository->getJob('token');
check($wpdb->reads === $before + 1 && $loaded['payload'] instanceof JobPayload
        && $loaded['payload']->data() === ['nested' => ['message' => 'hello']]
        && $loaded['job']->result()->returnData() === ['output' => 'done'],
        'One full read maps separate input and finished return data into application objects');
$savedRow = $wpdb->row;
$wpdb->row['data'] = '{invalid input';
$resultOnly = $repository->getJobResult('token', 'probe');
check($resultOnly?->isSuccessful() === true && $resultOnly->returnData() === ['output' => 'done']
        && str_contains($wpdb->projection, 'SELECT status, result, error_message FROM %i')
        && !preg_match('/\bdata\b/', $wpdb->projection)
        && array_slice($wpdb->parameters, -2) === ['token', 'probe'],
        'Result-only lookup selects no payload fields and scopes the read to its queue');
$wpdb->row['status'] = JobStatus::FAILED->code();
$wpdb->row['error_message'] = 'Expected failure';
check($repository->getJobResult('token', 'probe')?->errorMessage() === 'Expected failure',
        'Result-only lookup retains failure messages and partial return data');
$wpdb->row['status'] = JobStatus::PENDING->code();
$wpdb->row['result'] = '{invalid outcome';
check($repository->getJobResult('token', 'probe') === null, 'Unfinished jobs have no result to decode');
$wpdb->row['status'] = JobStatus::COMPLETED->code();
try { $repository->getJobResult('token', 'probe'); throw new LogicException('Corrupt outcome accepted'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'JSON'), 'Malformed result JSON is reported'); }
$wpdb->row = $savedRow;
$finished = $job->withResult(JobResult::failed('Expected failure', ['details' => true]));
check($job->scheduledAt()?->format('Y-m-d H:i:s') === '2026-01-01 12:00:00'
        && $finished->scheduledAt() === $job->scheduledAt()
        && $job->withResult(JobResult::completed())->scheduledAt() === $job->scheduledAt(),
        'Successful and failed snapshots preserve the original scheduled time');
$repository->finishJob($finished);
check(!array_key_exists('scheduled_at', $wpdb->updatedData), 'Finishing a job leaves its stored scheduled time unchanged');
check($wpdb->deletedWhere === ['component_key' => 'job:1', 'runner_id' => 'runner'], 'Completion removes only the finishing attempt heartbeat');
check($wpdb->updatedData['status'] === JobStatus::FAILED->code()
        && $wpdb->updatedData['successful_items'] === 1 && $wpdb->updatedData['failed_items'] === 1
        && $wpdb->updatedData['error_message'] === 'Expected failure' && $wpdb->updatedData['result'] === '{"details":true}'
        && $wpdb->updatedData['heartbeat_at'] === null
        && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $wpdb->updatedData['completed_at']) === 1
        && $wpdb->updatedWhere === ['id' => 1, 'status' => JobStatus::IN_PROGRESS->code(), 'runner_id' => 'runner'],
        'Terminal mapping preserves progress, outcome, SQL timestamp format, and execution ownership');
$repository->finishJob($job->withResult(JobResult::completed()));
check($wpdb->updatedData['error_message'] === null && $wpdb->updatedData['result'] === null,
        'Absent error and result values remain PHP null for SQL NULL persistence');
$wpdb->failWrite = true;
try { $repository->finishJob($finished); throw new LogicException('Write failure hidden'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'Injected write failure'), 'Terminal persistence errors propagate'); }
