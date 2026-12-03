<?php
/**
 * Joup Queue
 *
 * Inline execution on isolated MySQL tables.
 *
 * File: wp-cron-manager-mysql.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require_once WP_PLUGIN_DIR . '/joup-job-queue/vendor/autoload.php';
use JOUP\Queue\Client\Api\{JobQueue, JobQueueFactory};
use JOUP\Queue\Client\Application\JobWorker;
use JOUP\Queue\Server\Application\{JobQueueManager, JobWorkerCatalog};
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\JobQueueInstaller;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\{WpJobRepository, WpProcessRegistrationRepository};
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables;
use JOUP\Queue\Shared\{Job, JobPayload, JobResult, JobStatus};
/**
 * Assert a real database inline execution outcome.
 */
function checkInlineDb(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); } echo 'PASS: ' . $message . PHP_EOL;
}
global $wpdb;
$original = $wpdb;
$shadow = new wpdb(DB_USER, DB_PASSWORD, $original->get_var('SELECT DATABASE()'), DB_HOST);
$shadow->set_prefix('jq_inline_' . bin2hex(random_bytes(5)) . '_');
$shadow->show_errors(false);
if (!defined('JOUP_QUEUE_PLUGIN_VERSION')) {
    $data = get_file_data(WP_PLUGIN_DIR . '/joup-job-queue/joup-job-queue.php', ['Version' => 'Version']);
    define('JOUP_QUEUE_PLUGIN_VERSION', $data['Version']);
}
$version = static fn() => JOUP_QUEUE_PLUGIN_VERSION;
add_filter('pre_option_amsas_job_queue_schema_version', $version);
$tables = [];
$repositoryProperty = new ReflectionProperty(JobQueueFactory::class, 'repository');
$queuesProperty = new ReflectionProperty(JobQueueFactory::class, 'queues');
$savedRepository = $repositoryProperty->getValue(); $savedQueues = $queuesProperty->getValue();
try {
    $wpdb = $shadow;
    $tables = [WpJobQueueTables::job(), WpJobQueueTables::manager(), WpJobQueueTables::runner(), WpJobQueueTables::heartbeat()];
    JobQueueInstaller::install(true);
    $jobs = new WpJobRepository(); $records = new WpProcessRegistrationRepository();
    $repositoryProperty->setValue(null, $jobs); $queuesProperty->setValue(null, []);
    $catalog = JobWorkerCatalog::instance();
    $worker = new class implements JobWorker {
        public array $order = [];
        /**
         * Complete whole jobs using normal queue progress/heartbeat access.
         */
        public function executeJob(Job $job, JobPayload $payload, JobQueue $queue): JobResult {
            $this->order[] = $queue->name(); $queue->heartbeatJob($job);
            return ($payload->data()['fail'] ?? false) ? JobResult::failed('Expected failure') : JobResult::completed();
        }
    };
    $catalog->register('inline_one', $worker); $catalog->register('inline_two', $worker);
    $one = (new JobQueueFactory())->createQueue('inline_one'); $two = (new JobQueueFactory())->createQueue('inline_two');
    $one->createJob(1, 'fixture@example.invalid'); $one->createJob(1, 'fixture@example.invalid', ['fail' => true]);
    $two->createJob(1, 'fixture@example.invalid');
    $future = $two->createJob(1, 'fixture@example.invalid', scheduledAt: new DateTimeImmutable('+1 day'));
    $system = $records->reserveManager(1, 900);
    $manager = JobQueueManager::create(JobQueueManager::WP_CRON, $records, $jobs, $catalog);
    $result = $manager->run(Settings::fromArray(['wp_cron_enabled' => true, 'wp_cron_runtime_seconds' => 2, 'wp_cron_runtime_buffer_seconds' => 0]));
    checkInlineDb($result['admitted'] && $result['started'] === 3
        && $worker->order === ['inline_one', 'inline_two', 'inline_one'], 'Real SQL claims and finishes jobs sequentially while a system manager is admitted');
    $counts = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) AS n FROM %i GROUP BY status', WpJobQueueTables::job()), OBJECT_K);
    checkInlineDb((int) $counts[JobStatus::COMPLETED->code()]->n === 2 && (int) $counts[JobStatus::FAILED->code()]->n === 1
        && $jobs->peekJob($future->token())->status() === JobStatus::PENDING,
        'Success, failure and future-pending outcomes remain distinct; future Jobs remain unclaimed');
    checkInlineDb((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status = %s', WpJobQueueTables::manager(), 'active')) === 1
        && (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status = %s', WpJobQueueTables::runner(), 'active')) === 0,
        'Inline execution finishes its registrations and leaves the system manager active');
    checkInlineDb((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status = %s', WpJobQueueTables::runner(), 'finished')) === 2,
        'Finished inline runner diagnostics survive completion');
    $records->removeManager($system);
} finally {
    foreach ($tables as $table) { $shadow->query($shadow->prepare('DROP TABLE IF EXISTS %i', $table)); }
    $wpdb = $original;
    $repositoryProperty->setValue(null, $savedRepository); $queuesProperty->setValue(null, $savedQueues);
    remove_filter('pre_option_amsas_job_queue_schema_version', $version); $shadow->close();
}
