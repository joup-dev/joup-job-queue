<?php
/**
 * Joup Queue
 *
 * Normalization contracts.
 *
 * File: normalize.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
use JOUP\Queue\Shared\Normalize;
use JOUP\Queue\Client\Api\JobQueueFactory;
use JOUP\Queue\Server\Application\Settings\{JobQueueServerSettings, JobQueueRunnerSettings};
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;

/**
 * Assert normalization and its integration without WordPress.
 */
function checkNormalize(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
foreach ([' Email_Reminders ' => 'email_reminders', 'PDF-Archive' => 'pdf-archive', '0' => '0',
    str_repeat('A', 100) => str_repeat('a', 100)] as $input => $expected) {
    checkNormalize(Normalize::jobqueueIdentifier((string) $input) === $expected, 'Identifier trimming, character set, case and length boundaries');
}
foreach (['', '   ', 'two words', 'bad.name', 'bad/name', "bad\0name", "bad\nname", 'café', str_repeat('a', 101), "bad\x7Fname"] as $input) {
    try { Normalize::jobqueueIdentifier($input); throw new LogicException('Invalid identifier was accepted'); }
    catch (InvalidArgumentException) { checkNormalize(true, 'Invalid characters or lengths are rejected without stripping them'); }
}
$runner = new JobQueueRunnerSettings(str_repeat('b', 32), ' Mixed_Queue ', microtime(true) + 60, 1000, 1, 10);
$server = JobQueueServerSettings::fromArray(['queue_name' => ' Mixed_Queue ']);
checkNormalize($runner->queueName === 'mixed_queue'
    && $server->getString('queue_name') === 'mixed_queue'
    && !class_exists(JobQueueFactory::class, false) && !class_exists(WpJobRepository::class, false),
    'Settings normalize Queue names without loading QueueFactory or WordPress persistence');
// Queue aliases still share one process-local Queue object.
$factory = new JobQueueFactory();
checkNormalize($factory->createQueue(' Mixed_Queue ') === $factory->createQueue('mixed_queue'),
    'Factory resolves normalized aliases to the same Queue');
define('ARRAY_A', 'ARRAY_A');
$wpdb = new class {
    public string $prefix = 'fixture_', $last_error = '';
    public array $parameters = [];
    public function prepare(string $query, mixed ...$parameters): string { $this->parameters = $parameters; return $query; }
    public function get_row(string $query, string $output): ?array { return null; }
};
$repository = new WpJobRepository();
$token = str_repeat('abcdef01', 8);
foreach (['peekJob', 'getJob', 'getJobPayload', 'getJobResult'] as $method) {
    $arguments = [' ' . strtoupper($token) . ' '];
    if (in_array($method, ['getJobPayload', 'getJobResult'], true)) { $arguments[] = 'mixed_queue'; }
    checkNormalize($repository->$method(...$arguments) === null && in_array($token, $wpdb->parameters, true),
        'Job-token lookup uses the shared normalization rule: ' . $method);
}
