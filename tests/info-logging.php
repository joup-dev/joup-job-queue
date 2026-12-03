<?php
/**
 * Joup Queue
 *
 * Verify INFO lifecycle events and single-statement heartbeat result reporting.
 *
 * File: info-logging.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

define('WP_DEBUG', true);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/queue-repository.php';
require __DIR__ . '/fixtures/process-registrations.php';

use JOUP\Queue\Shared\{Debug, Job, JobPayload, JobResult};
use JOUP\Queue\Server\Infrastructure\Process\Wp\WpCliProcessLauncher;
use JOUP\Queue\Server\Infrastructure\Process\Php\PhpProcessControl;
use JOUP\Queue\Client\Api\{JobQueueFactory, JobQueue};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\{JobWorkerCatalog, JobQueueManager};
use JOUP\Queue\Server\Application\Manager\Adapter\SingleProcess\SingleProcessManager;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\{WpHeartbeatRepository, WpJobRepository};

/** Assert an observable INFO event or unchanged database-operation count. */
function checkInfo(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$file = tempnam(sys_get_temp_dir(), 'jq-info-');
if ($file === false) {
    throw new RuntimeException('Could not create INFO log fixture.');
}
try {
    Debug::setLogFile($file);
    Debug::setLogLevel(Debug::LEVEL_INFO);
    foreach (['system_cron' => 'System Cron', 'wp_cron' => 'WP-Cron'] as $context => $label) {
        foreach ([false, true] as $multi) {
            $before = strlen(file_get_contents($file));
            $disabledRecords = new ClientTestProcessRegistrations();
            $disabledSettings = JobQueueServerSettings::fromArray([
                'system_cron_enabled' => false, 'wp_cron_enabled' => false,
                'system_cron_multi_process' => $multi,
            ]);
            $disabledManager = JobQueueManager::create($context, $disabledRecords, new ClientTestJobRepository(),
                JobWorkerCatalog::instance(), new WpCliProcessLauncher(), new PhpProcessControl(), $disabledSettings);
            $disabledResult = $disabledManager->run($disabledSettings);
            $disabledLog = substr(file_get_contents($file), $before);
            checkInfo(!$disabledResult['admitted'] && $disabledRecords->rows === []
                && substr_count($disabledLog, $label . ' Manager not started: ' . $label . ' is disabled.') === 1
                && !str_contains($disabledLog, 'Manager started:'),
                'Disabled ' . $label . ' logs once without registering a Manager: ' . ($multi ? 'multi-process' : 'single-process'));
        }
    }
    $jobs = new ClientTestJobRepository();
    $records = new ClientTestProcessRegistrations();
    (new ReflectionProperty(JobQueueFactory::class, 'repository'))->setValue(null, $jobs);
    $queue = (new JobQueueFactory())->createQueue('info_logging');
    $job = $queue->createJob(1, 'fixture@example.invalid');
    $worker = new class implements JobWorker {
        public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
            return JobResult::completed(['private_data' => 'DO_NOT_LOG_THIS_RESULT']);
        }
    };
    JobWorkerCatalog::instance()->register($queue->name(), $worker);
    $manager = new SingleProcessManager($records, $jobs, JobWorkerCatalog::instance(), JobQueueManager::WP_CRON);
    $manager->run(JobQueueServerSettings::fromArray(['wp_cron_enabled' => true]));
    $wpdb = new class {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $queries = 0;
        public int|false $nextResult = 0;
        public function prepare(string $sql, mixed ...$arguments): string { return $sql; }
        public function query(string $sql): int|false { $this->queries++; return $this->nextResult; }
        public function update(mixed ...$arguments): int { return 1; }
        public function delete(mixed ...$arguments): int { return 1; }
    };
    $heartbeats = new WpHeartbeatRepository();
    $heartbeats->manager('manager-fixture');
    checkInfo($wpdb->queries === 1, 'Zero-row heartbeat succeeds and logs without a registration lookup');
    $wpdb->last_error = 'Injected database outage';
    $wpdb->nextResult = false;
    try {
        $heartbeats->runner('runner-fixture', new DateTimeImmutable());
        throw new LogicException('Failed heartbeat did not propagate.');
    } catch (RuntimeException $error) {
        checkInfo($wpdb->queries === 2 && str_contains($error->getMessage(), 'Injected database outage'), 'Failed heartbeat logs false and preserves strict database failure');
    }
    $wpdb->last_error = '';
    (new WpJobRepository())->finishJob($queue->getJob($job->token())['job']);
    $log = file_get_contents($file);
    foreach (['Manager invocation:', 'Manager started:', 'Runner initialized:', 'Job started:', 'Manager execution ended:',
        'Manager heartbeat: id=manager-fixture, result=true', 'Runner heartbeat: id=runner-fixture, result=false',
        'duration_seconds=', 'successful_items=', 'failed_items='] as $event) {
        checkInfo(str_contains($log, $event), 'INFO includes ' . $event);
    }
    checkInfo(!str_contains($log, '[TRACE]') && !str_contains($log, 'DO_NOT_LOG_THIS_RESULT'), 'INFO excludes TRACE and full result payloads');
} finally {
    Debug::setLogFile(null);
    Debug::setLogLevel(0);
    unlink($file);
}
