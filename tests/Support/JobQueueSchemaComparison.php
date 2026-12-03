<?php

/**
 * Joup Queue
 *
 * Compare installed queue storage with an isolated CurrentSchema installation.
 *
 * File: JobQueueSchemaComparison.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Tests\Support;

require_once __DIR__ . '/JobQueueDatabaseFixture.php';

/** Own queue schema discovery, comparison and disposal for cross-plugin checks. */
final class JobQueueSchemaComparison {

    /**
     * Run the real baseline in disposable storage and compare only queue-owned tables.
     * Installed tables/options are never changed. Restore the caller's connection on all exits.
     * @param \wpdb $installed Connection to the installed site's tables.
     * @return list<string> Human-readable schema differences; empty when matching.
     */
    public static function compare(\wpdb $installed): array {
        global $wpdb;
        $previous = $wpdb;
        $shadow = new \wpdb(DB_USER, DB_PASSWORD, (string) $installed->get_var('SELECT DATABASE()'), DB_HOST);
        if (!$shadow->ready) {
            throw new \RuntimeException('Cannot connect to the queue schema test database.');
        }
        $shadow->set_prefix('jq_schema_' . bin2hex(random_bytes(6)) . '_');
        $fixture = null;
        try {
            $wpdb = $shadow;
            $fixture = new JobQueueDatabaseFixture();
            $expectedTables = self::tables($shadow);
            $installedTables = self::tables($installed);
            $failures = [];
            foreach ($expectedTables as $table) {
                $original = $installed->prefix . substr($table, strlen($shadow->prefix));
                $expected = self::definition($shadow, $table, [$table => $original]);
                $actual = in_array($original, $installedTables, true) ? self::definition($installed, $original) : [];
                if ($expected !== $actual) {
                    $failures[] = $original . ': Missing/different: '
                            . json_encode(array_values(array_diff($expected, $actual)), JSON_UNESCAPED_SLASHES)
                            . '; Unexpected/different: '
                            . json_encode(array_values(array_diff($actual, $expected)), JSON_UNESCAPED_SLASHES);
                }
            }
            $expectedInstalled = array_map(static fn(string $table): string => $installed->prefix . substr($table, strlen($shadow->prefix)), $expectedTables);
            foreach (array_diff($installedTables, $expectedInstalled) as $extra) {
                $failures[] = 'Unexpected installed queue table: ' . $extra;
            }
            return $failures;
        } finally {
            try {
                $fixture?->close();
            } finally {
                $wpdb = $previous;
                $shadow->close();
            }
        }
    }

    /**
     * Discover tables belonging to this plugin, without exposing their naming to consumers.
     * @param \wpdb $database Installed or disposable connection.
     * @return list<string> Owned table names.
     */
    private static function tables(\wpdb $database): array {
        $tables = $database->get_col($database->prepare('SHOW TABLES LIKE %s', $database->esc_like($database->prefix . 'joup_queue_') . '%'));
        if ($database->last_error !== '') {
            throw new \RuntimeException('Could not discover queue schema: ' . $database->last_error);
        }
        return $tables;
    }

    /**
     * Normalize identifier prefixes, generated IDs and declaration order only.
     * @param \wpdb $database Connection owning the table.
     * @param string $table Owned table name.
     * @param array<string,string> $names Temporary-to-installed table identifiers.
     * @return list<string> Canonical schema declarations.
     */
    private static function definition(\wpdb $database, string $table, array $names = []): array {
        $row = $database->get_row($database->prepare('SHOW CREATE TABLE %i', $table), ARRAY_A);
        if ($database->last_error !== '' || !isset($row['Create Table'])) {
            throw new \RuntimeException('Could not inspect queue schema: ' . $database->last_error);
        }
        $ddl = $row['Create Table'];
        foreach ($names as $temporary => $original) {
            $ddl = str_replace('`' . $temporary . '`', '`' . $original . '`', $ddl);
        }
        $ddl = preg_replace('/\bAUTO_INCREMENT=\d+\s*/', '', $ddl);
        $lines = array_map(static fn(string $line): string => rtrim(trim($line), ','), explode("\n", $ddl));
        sort($lines, SORT_STRING);
        return $lines;
    }
}
