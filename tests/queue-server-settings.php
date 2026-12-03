<?php

/**
 * Joup Queue
 *
 * Resolve identifier placeholders so maintenance guards inspect the intended fixture table.
 *
 * File: queue-server-settings.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// php tests/queue-server-settings.php
// Isolated option storage and process handles; no live jobs, tables, or processes.
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Client\Api\JobQueue;
use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Adapter\JobQueueWpCliAdapter;
use JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;
use JOUP\Queue\Server\Application\Repository\ProcessRegistrationRepository;
use JOUP\Queue\Server\Application\JobQueueProcessSupervisor;
use JOUP\Queue\Server\Application\JobQueueRunner;
use JOUP\Queue\Server\Application\Service\RunnerActivity;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings as Repository;
use JOUP\Queue\Server\JobQueueServer;
use JOUP\Queue\Shared\Job;
use JOUP\Queue\Shared\JobResult;

define('JOUP_QUEUE_PLATFORM', 'wp');
$GLOBALS['test_options'] = ['amsas_job_queue_schema_version' => '99.0.0'];
define('ARRAY_A', 'ARRAY_A');
// Empty-queue manager runs still inspect orphan records, without touching a live database.
$wpdb = new class {
    public string $prefix = 'fixture_', $last_error = '';
    public int $rows_affected = 0;
    /**
     * Resolve identifier placeholders so maintenance guards inspect the intended fixture table.
     */
    public function prepare(string $query, mixed ...$args): string {
        return preg_replace_callback('/%i/', static function () use (&$args): string { return (string) array_shift($args); }, $query);
    }
    public function query(string $query): int {
        if (!(str_contains($query, 'fixture_joup_queue_job') || str_contains($query, 'fixture_joup_queue_manager') || str_contains($query, 'fixture_joup_queue_runner'))) {
            throw new LogicException('Unexpected maintenance query');
        }
        return 0;
    }
    public function get_results(string $query, string $output): array {
        if (!str_contains($query, 'FROM fixture_joup_queue_manager') && !str_contains($query, 'FROM fixture_joup_queue_runner') && !str_contains($query, 'FROM fixture_joup_queue_job')) { throw new LogicException('Unexpected query'); }
        return [];
    }
};
function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['test_options'][$key] ?? $default; }
function update_option(string $key, mixed $value, bool $autoload = false): bool { $changed = get_option($key) !== $value; $GLOBALS['test_options'][$key] = $value; return $changed; }
function get_home_url(): string { return 'https://fixture.invalid'; }
class WP_CLI {
    public static array $messages = [];
    public static function success(string $message): void { self::$messages[] = $message; }
    public static function warning(string $message): void { throw new RuntimeException($message); }
}
function check(bool $condition, string $message): void { if (!$condition) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL; }
function rejects(callable $call, string $message): void { try { $call(); } catch (InvalidArgumentException $e) { check(true, $message); return; } throw new RuntimeException('Expected rejection: ' . $message); }

$repo = new Repository();
$repo->save(Settings::fromArray(['wp_cron_enabled' => true, 'runtime_seconds' => 61]));
$cli = new JobQueueWpCliAdapter();
$parse = new ReflectionMethod($cli, 'getSettings');
Settings::configure(Settings::fromArray(['runtime_seconds' => 999]));
$loaded = $parse->invoke($cli, [], []);
check($loaded->getInt('runtime_seconds') === 61, 'CLI loads saved settings instead of an unrelated current snapshot');
$cli([], ['runtime' => 5]);
check(Settings::current()->getInt('runtime_seconds') === 5 && str_contains(end(WP_CLI::$messages), 'No parent started'), 'CLI passes its normalized input to JobQueueServer');
JobQueueWpCronAdapter::run();
check(Settings::current()->getInt('runtime_seconds') === 5, 'Inline WP-Cron does not overwrite system-cron runtime settings');
check($parse->invoke($cli, [], ['runtime' => 5])->getInt('wp_cron_runtime_seconds') === $repo->get()->getInt('wp_cron_runtime_seconds'),
    'System Cron runtime override does not alter WP-Cron Runtime or conflict with its buffer');

$repo->save(Settings::fromArray(['runtime_seconds' => 61, 'processes' => 4, 'max_parents' => 2]));
$before = $GLOBALS['test_options'];
$settings = $parse->invoke($cli, [], ['runtime' => '7', 'processes' => '8']);
check($settings->getInt('runtime_seconds') === 7 && $settings->getInt('system_cron_multi_process_runtime_seconds') === 7 && $settings->getInt('max_parents') === 2 && $settings->getProcessCounts(['one', 'two', 'three']) === ['one' => 8, 'two' => 8, 'three' => 8], 'CLI runner count applies uniformly and retains unspecified saved values');
check($GLOBALS['test_options'] === $before, 'CLI overrides are never persisted');
$selected = $parse->invoke($cli, [], ['queue' => ' ONE ']);
check($selected->getString('queue_name') === 'one' && $selected->getProcessCounts(['one', 'two']) === ['one' => 4], 'Single-queue selection is normalized in the settings object');
check(!array_key_exists('queue_name', $selected->toPersistentArray()), 'CLI Queue selection is never persisted');
$GLOBALS['test_options'][Repository::OPTION]['queue_name'] = 'one';
check($repo->get()->getString('queue_name') === '', 'Legacy saved Queue filters are ignored');
unset($GLOBALS['test_options'][Repository::OPTION]['queue_name']);
$child = $parse->invoke($cli, [], ['mode' => 'runner', 'runner-id' => str_repeat('a', 32)]);
check($child->getString('runner_id') === str_repeat('a', 32) && $child->getString('mode') === 'runner', 'Runner invocation needs only explicit mode and its assigned opaque ID');
$repo->save($child);
check(!array_key_exists('runner_id', get_option(Repository::OPTION)) && !array_key_exists('mode', get_option(Repository::OPTION)), 'Execution mode and runner ID are never persisted');
$GLOBALS['test_options'][Repository::OPTION]['runner_id'] = str_repeat('a', 32);
$GLOBALS['test_options'][Repository::OPTION]['mode'] = 'runner';
check($repo->get()->getString('runner_id') === '' && $repo->get()->getString('mode') === 'manager', 'Saved configuration cannot select runner mode or revive a runner ID');

foreach ([['runtime' => 0], ['unexpected' => 1], ['processes-ONE' => 1, 'processes-one' => 2], ['mode' => 'runner'], ['mode' => 'runner', 'runner-id' => 0], ['runner-id' => str_repeat('a', 32)], ['mode' => 'invalid'], ['mode' => 'runner', 'runner-id' => str_repeat('a', 32), 'queue' => 'one'], ['mode' => ' runner ', 'runner-id' => str_repeat('a', 32), 'queue' => 'one'], ['mode' => 'runner', 'runner-id' => str_repeat('a', 32), 'runtime' => 7], ['mode' => 'runner', 'runner-id' => str_repeat('a', 32), 'parents' => 1], ['mode' => 'runner', 'runner-id' => str_repeat('a', 32), 'processes-one' => 1]] as $args) {
    rejects(fn() => $parse->invoke($cli, [], $args), 'Invalid CLI invocation rejected: ' . implode(', ', array_keys($args)));
}
check(Settings::fromArray(['processes' => 2])->getProcessCounts(['123']) === [123 => 2], 'Numeric ASCII queue names remain supported');
rejects(fn() => $parse->invoke($cli, ['unexpected'], []), 'Positional arguments remain rejected');
rejects(fn() => $repo->sanitize(['mode' => 'runner', 'runner_id' => str_repeat('a', 32)]), 'Admin settings cannot set runner mode or identity');

$jobs = new ClientTestJobRepository();
(new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
(new ReflectionProperty(JobQueueFactory::class, 'queues'))->setValue(null, []);
(new JobQueueFactory())->createQueue('one')->registerJobWorker(new class implements JobWorker {
    public function executeJob(Job $job, \JOUP\Queue\Shared\JobPayload $payload, JobQueue $queue): JobResult { return JobResult::completed(); }
});
$records = new ClientTestProcessRegistrations();
$handles = new class($records) implements ProcessLauncher {
    public array $ids = [];
    public function __construct(private ClientTestProcessRegistrations $records) {}
    public function launch(string $runnerId): int {
        $this->ids[] = $runnerId;
        $this->records->reportRunnerStatus($runnerId, new \JOUP\Queue\Server\Application\RunnerStatus(\JOUP\Queue\Server\Application\RunnerStatus::SHUTTING_DOWN, new DateTimeImmutable()));
        $this->records->reportRunnerResult($runnerId, \JOUP\Queue\Server\Application\RunnerResult::completed());
        return 100 + count($this->ids);
    }
    public function isRunning(int $pid): bool { return false; }
    public function terminate(int $pid, bool $force = false): bool { throw new LogicException('No test child should be terminated'); }
    public function close(int $pid): ?int { return 0; }
};
$processes = new class implements ProcessControl {
    public function getIdentity(int $pid): array { return ['process_pid' => $pid, 'host_id' => str_repeat('b', 64), 'process_start_id' => 'fixture']; }
    public function terminate(array $identity): bool { throw new LogicException('No test orphan should be terminated'); }
};
$server = new JobQueueServer($records, $handles, $processes, $jobs, JobWorkerCatalog::instance());
$result = $server->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'queue_name' => 'one', 'processes' => 2, 'runtime_seconds' => 1, 'system_cron_multi_process_runtime_seconds' => 1]));
check($result['started'] === 2 && count(array_unique($handles->ids)) === 2 && $records->removed === [$handles->ids[0], $handles->ids[1], $records->history[$handles->ids[0]]['manager_id']], 'Managers assign unique runner IDs; QueueServer and managers delete their own registrations');
foreach ($handles->ids as $id) {
    check($records->history[$id]['settings']->queueName === 'one' && $records->history[$id]['settings']->claimDeadline > 0, 'Manager stores queue and execution settings in each registration');
}
$job = $jobs->createJob('one', 7, 'fixture@example.invalid', new \JOUP\Queue\Shared\JobPayload(), new \JOUP\Queue\Shared\JobProgress(1));
$id = testRunner($records, 'one', 10);
$closedBefore = $records->removed;
$count = $server->run(Settings::fromArray(['system_cron_multi_process' => true, 'mode' => 'runner', 'runner_id' => $id]));
check($count === 1 && $jobs->peekJob($job->token())->status() === \JOUP\Queue\Shared\JobStatus::COMPLETED, 'Server loads assigned queue/settings and constructs the runner with its required identity');
check($records->removed === $closedBefore && in_array($id, $records->beats, true) && RunnerActivity::current() === null, 'Runner only reports activity and clears process-local reporting; manager retains record ownership');
$records->failHeartbeat = true;
$server->run(Settings::fromArray(['system_cron_multi_process' => true, 'mode' => 'runner', 'runner_id' => $id]));
check(RunnerActivity::current() === null && $records->removed === $closedBefore,
    'Best-effort activity reports do not stop the Runner or change registration ownership');
$records->failHeartbeat = false;
$jobsBefore = $jobs->jobs; $beatsBefore = $records->beats;
try { $server->run(Settings::fromArray(['system_cron_multi_process' => true, 'mode' => 'runner', 'runner_id' => str_repeat('f', 32)])); throw new LogicException('Unknown ID accepted'); }
catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'registration'), 'Server rejects missing/deleted runner registrations before construction'); }
check($jobs->jobs === $jobsBefore && $records->beats === $beatsBefore && RunnerActivity::current() === null, 'Guessing an unissued ID causes no job or runner activity');
rejects(fn() => Settings::fromArray(['mode' => 'runner', 'runner_id' => '123']), 'Sequential numeric IDs cannot start a runner');
rejects(fn() => $server->run(Settings::fromArray(['system_cron_multi_process' => true, 'runtime_buffer_seconds' => 0, 'queue_name' => 'missing'])), 'Unknown manager queue is rejected before process launch');

$beforeHandles = $handles->ids;
$result = $server->run(Settings::fromArray(['system_cron_multi_process' => true, 'system_cron_enabled' => false]));
check(!$result['admitted'] && $handles->ids === $beforeHandles, 'Disabled System Cron starts no new manager or child process');
$repo->save(Settings::fromArray(['system_cron_enabled' => false]));
$cli([], []);
check(str_contains(end(WP_CLI::$messages), 'System Cron is disabled'), 'CLI reports the saved disabled switch clearly');

$triggered = Settings::fromArray(['trigger' => 'wp_cron', 'wp_cron_enabled' => true]);
check(!array_key_exists('trigger', $triggered->toPersistentArray()), 'Cron trigger is never persisted as plugin configuration');
rejects(fn() => $parse->invoke($cli, [], ['trigger' => 'unknown']), 'Unknown execution trigger is rejected');
