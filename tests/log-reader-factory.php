<?php
/**
 * Joup Queue
 *
 * Verify log-reader factory selection and action substitution through its contract.
 *
 * File: log-reader-factory.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);
require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Infrastructure\Logging\LogReader;
use JOUP\Queue\Server\Infrastructure\Logging\Adapter\Php\PhpLogReader;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLogAction;

/** In-memory reader selected through the normal factory override. */
final class FixtureLogReader extends LogReader {
    public array $reads = [];

    /** @inheritDoc */
    public function read(?string $path, bool $filter): array {
        $this->reads[] = [$path, $filter];
        return ['text' => $filter ? 'default entry' : '', 'message' => '', 'available' => $filter];
    }
}

try {
    LogReader::create();
    throw new LogicException('Missing platform was accepted.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'JOUP_QUEUE_PLATFORM')) { throw $error; }
}
define('JOUP_QUEUE_PLATFORM', 'wp');
if (!(LogReader::create() instanceof PhpLogReader)) {
    throw new RuntimeException('WordPress did not select the local-file adapter.');
}
define('UP_LOG_READER_IMPLEMENTATION', FixtureLogReader::class);
$reader = LogReader::create();
$snapshot = (new JobQueueLogAction($reader))->handleActionRequest('/custom.log');
if (!($reader instanceof FixtureLogReader) || $reader->reads !== [['/custom.log', false], [null, true]]
        || $snapshot['text'] !== 'default entry' || !str_contains($snapshot['message'], 'Showing the default PHP log')) {
    throw new RuntimeException('The action must support a substituted reader without depending on filesystem implementation.');
}
echo "PASS: LogReader validates the platform, selects the PHP adapter and substitutes an in-memory reader through the contract\n";
