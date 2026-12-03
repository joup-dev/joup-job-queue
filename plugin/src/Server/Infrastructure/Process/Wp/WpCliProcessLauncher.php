<?php

/**
 * Joup Queue
 *
 * Launch supervised Runner children for the System Cron Multi-Process Manager.
 *
 * File: WpCliProcessLauncher.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Process\Wp;

use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Process\ProcessLauncher;

/**
 * Launch supervised Runner children for the System Cron Multi-Process Manager.
 */
final class WpCliProcessLauncher implements ProcessLauncher {

    /**
     * @var array<int,resource> Child PID => native process handle.
     */
    private array $processes = [];

    /**
     * @var array<int,int> Cache the first observed exit code for PHP versions that consume it.
     */
    private array $exitCodes = [];

    /**
     * Null paths reuse the invoking System Cron CLI session. Explicit paths support controlled process tests.
     *
     * @param string|null $phpBinary Explicit PHP CLI executable, or null to reuse the current CLI.
     * @param string|null $wpCliScript WP-CLI PHP entry point/phar, not a shell or batch wrapper.
     * @param array<string,mixed>|null $config Local runtime context, or null to reuse CLI globals.
     * @return void
     */
    public function __construct(
            private readonly ?string $phpBinary = null,
            private readonly ?string $wpCliScript = null,
            private readonly ?array $config = null
    ) {
        
    }

    /**
     * @param string $runnerId Manager-assigned identity; the server loads its queue/settings from registration.
     * @return int Launched PID, retained for parent supervision.
     */
    public function launch(string $runnerId): int {
        JobQueueLicense::requireMultiProcess();
        Debug::trace('Entering', __METHOD__);
        try {
            if (!\function_exists('proc_open')) {
                throw new \RuntimeException('Parallel runners require proc_open().');
            }
            $command = $this->command(['--mode=runner', '--runner-id=' . $runnerId]);
            // Capture output before child bootstrap; Debug owns the destination and fallback.
            $logStream = Debug::openLogStream();
            $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            // Argument-array execution bypasses the shell; process creation is required for supervised CLI workers and OS identity checks.
            try {
                $process = @\proc_open($command, [
                            0 => ['file', $nullDevice, 'r'],
                            1 => $logStream,
                            2 => $logStream,
                                ], $pipes, null, null, ['bypass_shell' => true]);
            } finally {
                \fclose($logStream);
            }
            if (!\is_resource($process)) {
                throw new \RuntimeException('Could not start queue runner ' . $runnerId . '; check WP-CLI paths and the configured log.');
            }
            $status = \proc_get_status($process);
            if (!$status['running'] && $status['exitcode'] !== 0) {
                \proc_close($process);
                throw new \RuntimeException('Queue runner startup failed for ' . $runnerId . '; see the configured log.');
            }
            $this->processes[(int) $status['pid']] = $process;
            if (!$status['running'] && $status['exitcode'] >= 0) {
                $this->exitCodes[(int) $status['pid']] = $status['exitcode'];
            }
            return (int) $status['pid'];
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<int,string> $arguments Queue command arguments.
     * @return array<int,string> Local WP-CLI command and context.
     */
    private function command(array $arguments): array {
        Debug::trace('Entering', __METHOD__);
        try {
            $cli = \defined('WP_CLI') && WP_CLI && \class_exists('WP_CLI');
            $script = $this->wpCliScript ?? ($cli ? ($GLOBALS['argv'][0] ?? '') : '');
            $phpBinary = $this->phpBinary ?? ($cli ? \WP_CLI::get_php_binary() : '');
            if ($phpBinary === '') {
                throw new \RuntimeException('Could not determine the current PHP CLI executable.');
            }
            $script = \realpath($script) ?: $script;
            if (!\is_file($script) || !\is_readable($script)) {
                throw new \RuntimeException('Could not locate the running WP-CLI entry point.');
            }
            $command = array_merge([$phpBinary, __DIR__ . '/run-wp-cli.php', $script, 'joup', 'queue', 'run'], $arguments);
            $config = $this->config ?? ($cli ? \WP_CLI::get_runner()->config : []);
            // Preserve the local WordPress context, but never forward SSH/HTTP or parent-only options.
            $config['path'] = ABSPATH;
            foreach (['path', 'url', 'user', 'allow-root', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context'] as $key) {
                $value = $config[$key] ?? null;
                if ($value === null || $value === false || $value === '') {
                    continue;
                }
                foreach (\is_array($value) ? $value : [$value] as $argument) {
                    $command[] = $argument === true ? '--' . $key : '--' . $key . '=' . $argument;
                }
            }
            return $command;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function isRunning(int $pid): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            if (!isset($this->processes[$pid])) {
                return false;
            }
            $status = \proc_get_status($this->processes[$pid]);
            if (!$status['running'] && $status['exitcode'] >= 0) {
                $this->exitCodes[$pid] ??= $status['exitcode'];
            }
            return $status['running'];
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function terminate(int $pid, bool $force = false): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->isRunning($pid) && \proc_terminate($this->processes[$pid], $force ? 9 : 15);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function close(int $pid): ?int {
        Debug::trace('Entering', __METHOD__);
        try {
            if (isset($this->processes[$pid])) {
                $closedCode = \proc_close($this->processes[$pid]);
                $exitCode = $this->exitCodes[$pid] ?? ($closedCode >= 0 ? $closedCode : null);
                unset($this->processes[$pid], $this->exitCodes[$pid]);
                return $exitCode;
            }
            return null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
