<?php
/**
 * Joup Queue
 *
 * Verify failed log-directory creation does not send output or replace error handlers.
 *
 * File: debug-log-permissions.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared {
    /** Simulate a destination becoming blocked between the access check and mkdir. */
    function mkdir(string $path, int $permissions, bool $recursive): bool {
        \file_put_contents($path, 'A competing operation blocked the directory.');
        return \mkdir($path, $permissions, $recursive);
    }
}

namespace {
    require dirname(__DIR__) . '/plugin/src/Shared/Debug.php';

    $root = sys_get_temp_dir() . '/jq-log-permission-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $previousLog = ini_set('error_log', $root . '/fallback.log');
    $previousDisplay = ini_set('display_errors', '1');
    $handler = static fn(): bool => true;
    set_error_handler($handler);
    try {
        ob_start();
        try {
            $configured = \JOUP\Queue\Shared\Debug::setLogFile($root . '/blocked/jobqueue.log');
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $restored = set_error_handler($handler);
        restore_error_handler();
        if ($configured || $output !== '' || $restored !== $handler
                || !str_contains(\JOUP\Queue\Shared\Debug::getLogFileError() ?? '', 'mkdir():')
                || !str_contains(file_get_contents($root . '/fallback.log'), 'Cannot create log directory')) {
            throw new RuntimeException('Directory failure must preserve HTTP output, report the error and restore the previous handler.');
        }
        echo "PASS: Directory creation failure logs to fallback without output and restores the application error handler\n";
    } finally {
        restore_error_handler();
        \JOUP\Queue\Shared\Debug::setLogFile(null);
        ini_set('error_log', (string) $previousLog);
        ini_set('display_errors', (string) $previousDisplay);
        foreach (['blocked', 'fallback.log'] as $file) {
            if (is_file($root . '/' . $file)) {
                unlink($root . '/' . $file);
            }
        }
        rmdir($root);
    }
}
