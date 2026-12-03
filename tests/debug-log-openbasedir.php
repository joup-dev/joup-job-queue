<?php
/**
 * Joup Queue
 *
 * Verify restricted log-path probes never print warnings and retain their cause.
 *
 * File: debug-log-openbasedir.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/plugin/src/Shared/Debug.php';

use JOUP\Queue\Shared\Debug;

$root = sys_get_temp_dir() . '/jq-openbasedir-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
ini_set('error_log', $root . '/fallback.log');
ini_set('display_errors', '1');
// Tightening open_basedir cannot be undone; this test runs in its own PHP process.
if (ini_set('open_basedir', $root) === false) {
    throw new RuntimeException('Could not enable the open_basedir regression fixture.');
}
$previousHome = getenv('HOME');
$previousProfile = getenv('USERPROFILE');
$handler = static function (): never {
    throw new RuntimeException('A filesystem warning escaped the logger.');
};
set_error_handler($handler);
try {
    $outside = dirname($root) . '/restricted-jobqueue.log';
    ob_start();
    try {
        $writable = Debug::canWriteLogFile($outside);
        $accessError = Debug::getLogFileError();
        $configured = Debug::setLogFile($outside);
        $configurationError = Debug::getLogFileError();
        putenv('HOME=' . dirname($root) . '/restricted-home');
        putenv('USERPROFILE=' . dirname($root) . '/restricted-home');
        $unavailableHome = Debug::getHomeDirectory();
        $homeError = Debug::getLogFileError();
        putenv('HOME=' . $root);
        $availableHome = Debug::getHomeDirectory();
        $fallbackHomeError = Debug::getLogFileError();
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $restored = set_error_handler($handler);
    restore_error_handler();
    if ($writable || $configured || $output !== '' || $restored !== $handler
            || $unavailableHome !== null || $availableHome !== $root . DIRECTORY_SEPARATOR
            || $homeError !== $configurationError || $fallbackHomeError !== $configurationError
            || !str_contains($accessError ?? '', 'open_basedir')
            || !str_contains($configurationError ?? '', 'open_basedir')
            || !str_contains(file_get_contents($root . '/fallback.log'), 'open_basedir')) {
        throw new RuntimeException('Restricted access must fail quietly, retain the cause, log fallback and restore the handler.');
    }
    Debug::setLogFile(null);
    if (Debug::getLogFileError() !== null) {
        throw new RuntimeException('Resetting the destination must clear its previous error.');
    }
    echo "PASS: open_basedir log and home probes emit no output, preserve log errors, find accessible fallback homes and restore the handler\n";
} finally {
    putenv($previousHome === false ? 'HOME' : 'HOME=' . $previousHome);
    putenv($previousProfile === false ? 'USERPROFILE' : 'USERPROFILE=' . $previousProfile);
    restore_error_handler();
    unlink($root . '/fallback.log');
    rmdir($root);
}
