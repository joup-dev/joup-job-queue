<?php

/**
 * Joup Queue
 *
 * Identify runners by PID, host/boot scope, and the OS start value; no process titles are used. Start values are opaque strings, not calculated Unix timestamps. Unknown identities fail closed, without sending signals.
 *
 * File: PhpProcessControl.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Process\Php;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Process\ProcessControl;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;

/**
 * Identify runners by PID, host/boot scope, and the OS start value; no process titles are used.
 * Start values are opaque strings, not calculated Unix timestamps.
 * Unknown identities fail closed, without sending signals.
 */
final class PhpProcessControl implements ProcessControl {

    private ?string $hostId = null;
    private bool $hostVerified = false;

    /**
     * @inheritDoc
     */
    public function getIdentity(int $pid): array {
        Debug::trace('Entering', __METHOD__);
        try {
            $state = $this->inspect($pid);
            return [
                'process_pid' => $pid,
                'host_id' => $this->hostId ?? \hash('sha256', 'unknown:' . \php_uname('n')),
                'process_start_id' => $this->hostVerified ? ($state['start'] ?? null) : null,
            ];
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @inheritDoc
     */
    public function terminate(array $identity): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            $pid = $identity['process_pid'];
            if ($pid <= 1 || $pid > 2_147_483_647 || $pid === \getmypid() || $identity['process_start_id'] === null) {
                return false;
            }
            $local = $this->getIdentity(\getmypid());
            if (!$this->hostVerified || !\hash_equals($local['host_id'], $identity['host_id'])) {
                return false;
            }
            if (PHP_OS_FAMILY === 'Windows') {
                $result = $this->windows('terminate', $pid, $identity['process_start_id'], $identity['host_id']);
                return ($result['stopped'] ?? false) === true;
            }
            if (!\function_exists('posix_kill')) {
                return false;
            }
            // Recheck immediately before both signals; never signal PID 0, a group, or ourselves.
            foreach ([15, 9] as $signal) {
                $state = $this->inspect($pid);
                if ($this->originalGone($pid, $state, $identity['process_start_id'])) {
                    return true;
                }
                if ($state === null || !\hash_equals($identity['process_start_id'], $state['start'])) {
                    return false;
                }
                if (!@\posix_kill($pid, $signal)) {
                    return $this->originalGone($pid, $this->inspect($pid), $identity['process_start_id']);
                }
                $deadline = \hrtime(true) / 1e9 + ($signal === 15 ? JobQueueServerSettings::current()->getInt('termination_grace_seconds') : 1.0);
                do {
                    \usleep(50_000);
                    if ($this->originalGone($pid, $this->inspect($pid), $identity['process_start_id'])) {
                        return true;
                    }
                } while (\hrtime(true) / 1e9 < $deadline);
            }
            return false;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param int $pid Local process ID.
     * @param array{start:string,state:string}|null $state Current process details.
     * @param string $expected Original start identity.
     * @return bool Whether the original process is absent; permission failures remain unknown.
     */
    private function originalGone(int $pid, ?array $state, string $expected): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($state !== null) {
                return !\hash_equals($expected, $state['start']) || \str_starts_with($state['state'], 'Z');
            }
            if (\function_exists('posix_kill') && !@\posix_kill($pid, 0)) {
                return \posix_get_last_error() === 3; // ESRCH, not EPERM.
            }
            return false;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param int $pid Process ID.
     * @return array{start:string,state:string}|null
     */
    private function inspect(int $pid): ?array {
        Debug::trace('Entering', __METHOD__);
        try {
            if ($pid <= 1 || $pid > 2_147_483_647) {
                return null;
            }
            if (PHP_OS_FAMILY === 'Linux') {
                if ($this->hostId === null) {
                    $boot = @\file_get_contents('/proc/sys/kernel/random/boot_id');
                    $namespace = @\readlink('/proc/self/ns/pid');
                    $this->hostVerified = $boot !== false && $namespace !== false;
                    $this->hostId = \hash('sha256', \php_uname('n') . ':' . $boot . ':' . $namespace);
                }
                $stat = @\file_get_contents('/proc/' . $pid . '/stat');
                if ($stat === false || ($end = \strrpos($stat, ')')) === false) {
                    return null;
                }
                // Fields after the final ')' begin at field 3; field 22 is the kernel start tick.
                $fields = \preg_split('/\s+/', \trim(\substr($stat, $end + 1)));
                return isset($fields[19], $fields[0]) && \ctype_digit($fields[19]) ? ['start' => $fields[19], 'state' => $fields[0]] : null;
            }
            if (PHP_OS_FAMILY === 'Darwin') {
                if ($this->hostId === null) {
                    $boot = $this->run(['/usr/sbin/sysctl', '-n', 'kern.bootsessionuuid']);
                    $this->hostVerified = $boot !== null && \trim($boot) !== '';
                    $this->hostId = \hash('sha256', \php_uname('n') . ':' . $boot);
                }
                $output = $this->run(['/bin/ps', '-ww', '-p', (string) $pid, '-o', 'lstart=', '-o', 'stat=']);
                if ($output !== null && \preg_match('/^\s*(\w{3} \w{3}\s+\d{1,2} \d{2}:\d{2}:\d{2} \d{4})\s+(\S+)$/', \trim($output), $match)) {
                    // Keep the OS value unchanged; macOS ps exposes start times only to seconds.
                    return ['start' => $match[1], 'state' => $match[2]];
                }
                return null;
            }
            if (PHP_OS_FAMILY === 'Windows') {
                $result = $this->windows('inspect', $pid);
                if (isset($result['host_id'])) {
                    $this->hostId = $result['host_id'];
                    $this->hostVerified = true;
                }
                return isset($result['process_start_id']) ? ['start' => $result['process_start_id'], 'state' => 'running'] : null;
            }
            return null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $operation Inspect or terminate.
     * @param int $pid Target process ID.
     * @param string $start Expected start identity for termination.
     * @param string $host Expected host identity for termination.
     * @return array<string,mixed>|null Decoded helper response, or null when unsupported/unknown.
     */
    private function windows(string $operation, int $pid, string $start = '', string $host = ''): ?array {
        Debug::trace('Entering', __METHOD__);
        try {
            $output = $this->run(['powershell.exe', '-NoProfile', '-NonInteractive', '-File', __DIR__ . '/process-control.ps1',
                '-Operation', $operation, '-ProcessId', (string) $pid, '-ExpectedStart', $start, '-ExpectedHost', $host, '-GraceSeconds', (string) JobQueueServerSettings::current()->getInt('termination_grace_seconds')]);
            $result = $output === null ? null : \json_decode($output, true);
            return \is_array($result) ? $result : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<int,string> $command Executable and arguments.
     * @return string|null Standard output on success.
     */
    private function run(array $command): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            if (!\function_exists('proc_open')) {
                return null;
            }
            $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $environment = \getenv();
            // Argument-array execution bypasses the shell; process creation is required for supervised CLI workers and OS identity checks.
            $process = @\proc_open($command, [0 => ['file', $nullDevice, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $nullDevice, 'a']],
                            $pipes, null, \array_merge($environment ?: [], ['LC_ALL' => 'C', 'TZ' => 'UTC']), ['bypass_shell' => true]);
            if (!\is_resource($process)) {
                return null;
            }
            $output = \stream_get_contents($pipes[1]);
            // This is a child-process pipe, not a WordPress filesystem resource.
            \fclose($pipes[1]);
            return \proc_close($process) === 0 && $output !== false ? $output : null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
