<?php
/**
 * Joup Queue
 *
 * Verify Job heartbeat throttling across repeated calls, progress writes and retries.
 *
 * File: job-heartbeat-interval.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository {
    /** Supply deterministic whole-second time to the real heartbeat gate. */
    function time(): int { return $GLOBALS['heartbeat_test_time']; }
}

namespace {
    define('WP_DEBUG', true);
    require dirname(__DIR__) . '/plugin/vendor/autoload.php';
    require __DIR__ . '/fixtures/process-registrations.php';

    use JOUP\Queue\Shared\{Debug, Job, JobProgress, JobStatus};
    use JOUP\Queue\Server\Application\Service\RunnerActivity;
    use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\{WpHeartbeatRepository, WpJobRepository};

    /** Assert database-operation counts at observable timing boundaries. */
    function checkJobInterval(bool $ok, string $message): void {
        if (!$ok) { throw new RuntimeException($message); }
        echo 'PASS: ' . $message . PHP_EOL;
    }

    /** Create a claimed Job attempt with a specific execution owner. */
    function intervalJob(string $runner, int $id = 12): Job {
        return new Job($id, str_repeat('a', 64), 'test', JobStatus::IN_PROGRESS, 1, 'test@example.invalid',
            new JobProgress(2), new DateTimeImmutable(), new DateTimeImmutable('+1 day'), runnerId: $runner);
    }

    $wpdb = new class {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $heartbeats = 0;
        public int $progress = 0;
        public bool $fail = false;
        public function prepare(string $sql, mixed ...$args): string { return $sql; }
        public function query(string $sql): int|false {
            if (str_contains($sql, 'INSERT INTO')) { $this->heartbeats++; }
            else { $this->progress++; }
            $this->last_error = $this->fail ? 'Injected write failure' : '';
            return $this->fail ? false : 1;
        }
    };
    $log = tempnam(sys_get_temp_dir(), 'jq-heartbeat-interval-');
    if ($log === false) { throw new RuntimeException('Could not create log fixture.'); }
    try {
        Debug::setLogFile($log);
        Debug::setLogLevel(Debug::LEVEL_INFO);
        RunnerActivity::start(new ClientTestProcessRegistrations(), 'runner-one', 5);
        $GLOBALS['heartbeat_test_time'] = 1000;
        $job = intervalJob('runner-one');
        for ($i = 0; $i < 434; $i++) { (new WpHeartbeatRepository())->job($job); }
        checkJobInterval($wpdb->heartbeats === 1, '434 same-second calls across repository instances write one Job heartbeat');
        for ($i = 0; $i < 10; $i++) { (new WpJobRepository())->updateJobProgress($job, new JobProgress(2, 1)); }
        checkJobInterval($wpdb->heartbeats === 1 && $wpdb->progress === 10, 'Progress counters still save while their heartbeat writes are gated');
        $GLOBALS['heartbeat_test_time'] = 1004;
        (new WpHeartbeatRepository())->job($job);
        checkJobInterval($wpdb->heartbeats === 1, 'No heartbeat before the assigned five-second interval');
        $GLOBALS['heartbeat_test_time'] = 1005;
        (new WpHeartbeatRepository())->job($job);
        checkJobInterval($wpdb->heartbeats === 2, 'Heartbeat writes again exactly at the assigned interval');
        (new WpHeartbeatRepository())->job(intervalJob('replacement-runner'));
        checkJobInterval($wpdb->heartbeats === 3, 'A replacement attempt receives its own immediate heartbeat');
        checkJobInterval(substr_count(file_get_contents($log), 'Job heartbeat:') === 3, 'Only actual heartbeat writes produce INFO log entries');
        $wpdb->fail = true;
        try {
            (new WpHeartbeatRepository())->job(intervalJob('runner-one', 13));
            throw new LogicException('Write failure was hidden.');
        } catch (RuntimeException $error) {
            checkJobInterval(str_contains($error->getMessage(), 'Injected write failure'), 'Actual Job heartbeat failures still propagate');
        }
        (new WpHeartbeatRepository())->job(intervalJob('runner-one', 13));
        checkJobInterval($wpdb->heartbeats === 4, 'Failed writes do not create an immediate retry loop');
        $wpdb->fail = false;
        (new WpHeartbeatRepository())->startJob(intervalJob('runner-one', 13));
        (new WpHeartbeatRepository())->job(intervalJob('runner-one', 13));
        checkJobInterval($wpdb->heartbeats === 5, 'A new claim after rollback resets its initial heartbeat and then resumes gating');
    } finally {
        RunnerActivity::stop();
        Debug::setLogFile(null);
        Debug::setLogLevel(0);
        unlink($log);
    }
}
