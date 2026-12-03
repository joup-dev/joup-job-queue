<?php

/**
 * Joup Queue
 *
 * Registration schema contract checks without WordPress.
 *
 * File: registration-schema.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';

/**
 * Collect installer declarations without accessing a database.
 */
function dbDelta(string $sql): void {
    $GLOBALS['schema_definitions'][] = $sql;
}

/**
 * Assert a schema boundary requirement.
 */
function checkRegistrationSchema(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}

$wpdb = new class {
    public string $prefix = 'fixture_', $last_error = '';
    public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }

    /**
     * Preserve the expected Job table name for the installer's engine check.
     */
    public function prepare(string $sql, string $table): string {
        if ($table !== 'fixture_joup_queue_job') {
            throw new LogicException('Unexpected engine lookup table.');
        }
        return str_replace('%s', "'" . $table . "'", $sql);
    }

    /**
     * Emulate the required InnoDB engine without connecting to a database.
     */
    public function get_var(string $sql): string {
        if (!str_contains($sql, 'information_schema.TABLES')) {
            throw new LogicException('Unexpected schema inspection.');
        }
        return 'InnoDB';
    }
};
$tables = dirname(__DIR__) . '/plugin/src/Server/Infrastructure/Persistence/Wp/Install/CurrentSchema/tables';
$files = array_map('basename', glob($tables . '/*.php'));
sort($files);
checkRegistrationSchema($files === ['joup_queue_heartbeat.php', 'joup_queue_job.php', 'joup_queue_manager.php', 'joup_queue_runner.php'],
        'Each owned table has exactly one definition with the full table suffix as its filename');
require $tables . '/joup_queue_manager.php';
require $tables . '/joup_queue_runner.php';
\JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables\joup_queue_manager();
\JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables\joup_queue_runner();
[$manager, $runner] = $GLOBALS['schema_definitions'];
checkRegistrationSchema(str_contains($manager, 'CREATE TABLE fixture_joup_queue_manager')
        && !str_contains($manager, 'server_id') && !str_contains($manager, 'queue_name') && str_contains($manager, 'PRIMARY KEY  (id)')
        && !str_contains($manager, 'runtime_seconds') && !str_contains($manager, 'runner_result'),
        'Manager schema stores invocation identity without Queue ownership or server grouping');
checkRegistrationSchema(str_contains($runner, 'CREATE TABLE fixture_joup_queue_runner')
        && str_contains($runner, 'manager_id CHAR(32)') && str_contains($runner, 'PRIMARY KEY  (id)')
        && str_contains($runner, 'runner_state') && str_contains($runner, 'claim_deadline') && !str_contains($runner, 'runtime_seconds') && !str_contains($runner, 'runtime_buffer_seconds')
        && !str_contains($runner, 'server_id') && !str_contains($runner, 'FOREIGN KEY'),
        'Runner schema retains its manager reference and execution data for recovery after a manager disappears');

require $tables . '/joup_queue_heartbeat.php';
\JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables\joup_queue_heartbeat();
$heartbeat = $GLOBALS['schema_definitions'][2];
checkRegistrationSchema(str_contains($heartbeat, 'PRIMARY KEY  (component_key)')
    && str_contains($heartbeat, 'runner_id CHAR(32)') && str_contains($heartbeat, 'job_id BIGINT UNSIGNED DEFAULT NULL')
    && str_contains($heartbeat, '(manager_id, heartbeat_at)') && str_contains($heartbeat, '(runner_id, heartbeat_at)')
    && str_contains($heartbeat, '(job_id, heartbeat_at)') && str_contains($heartbeat, '(manager_id, runner_id, heartbeat_at)')
    && str_contains($heartbeat, '(manager_id, runner_id, job_id, heartbeat_at)'),
    'Heartbeat schema has stable component keys, nullable child IDs and all hierarchy/time indexes');

require $tables . '/joup_queue_job.php';
\JOUP\Queue\Server\Infrastructure\Persistence\Wp\Install\CurrentSchema\Tables\joup_queue_job();
$job = $GLOBALS['schema_definitions'][3];
checkRegistrationSchema(str_contains($job, 'CREATE TABLE fixture_joup_queue_job')
    && str_contains($heartbeat, 'CREATE TABLE fixture_joup_queue_heartbeat'),
    'Jobs and heartbeats use the same Joup JobQueue table prefix as registrations');
$wpdb->prefix = 'other_site_';
checkRegistrationSchema(\JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables::job() === 'other_site_joup_queue_job'
    && \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables::manager() === 'other_site_joup_queue_manager'
    && \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables::runner() === 'other_site_joup_queue_runner'
    && \JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpJobQueueTables::heartbeat() === 'other_site_joup_queue_heartbeat',
    'All owned tables retain the current WordPress site prefix');
