<?php

/**
 * Joup Queue
 *
 * Lightweight logging and environment diagnostic utility.  Responsibilities: - Format messages with a consistent caller-selected prefix (for example [Joup]). - Always report fatal errors; filter other messages by configured log level. - Apply the selected threshold and suppress all nonfatal entries when WP_DEBUG is disabled. - Truncate oversized log entries to reduce log noise. - Provide convenience helpers for common log levels. - Provide lightweight environment dump helpers.
 *
 * File: Debug.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

// src/Shared/Debug.php

namespace JOUP\Queue\Shared;

/**
 * Escape startup diagnostic text without Composer or renderer-helper dependencies.
 * This function belongs to Debug's namespace, separate from Shared\Html helpers.
 *
 * @param string $value Diagnostic text or filename.
 * @return string UTF-8 HTML text with quotes escaped and invalid sequences replaced.
 */
function esc_html(string $value): string {
    return \htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


/**
 * Lightweight logging and environment diagnostic utility.
 *
 * Responsibilities:
 * - Format messages with a consistent caller-selected prefix (for example [Joup]).
 * - Always report fatal errors; filter other messages by configured log level.
 * - Apply the selected threshold and suppress all nonfatal entries when WP_DEBUG
 * is disabled.
 * - Truncate oversized log entries to reduce log noise.
 * - Provide convenience helpers for common log levels.
 * - Provide lightweight environment dump helpers.
 */
final class Debug {

    /**
     * Log levels for debug output, ordered by priority.
     *
     * Levels are ordered by priority:
     * 0 = fatal errors only (ordinary logging disabled)
     * 1 = ERROR
     * 2 = WARN
     * 3 = INFO
     * 4 = TRACE
     *
     * Lower numbers are higher priority.
     */
    public const LEVEL_FATAL = 0;
    public const LEVEL_ERROR = 1;
    public const LEVEL_WARN = 2;
    public const LEVEL_INFO = 3;
    public const LEVEL_TRACE = 4;

    /**
     * Maximum TRACE call depth relative to where trace logging is enabled.
     * Zero allows only that depth or shallower; -1 disables depth filtering.
     * Counts PHP frames, including WordPress hooks and helpers, excluding Debug.
     */
    public const TRACE_MAX_DEPTH = 10;

    /**
     * Maximum message length written to the error log.
     *
     * Large stack traces and dumped payloads are truncated to keep
     * log files readable and bounded.
     */
    private const DEBUG_LOG_MESSAGE_LIMIT = 4000;

    /**
     * @var int Global caller-selected threshold; ordinary logging is disabled until configured.
     */
    private static int $logLevel = 0;

    /**
     * @var int Stack depth at the most recent transition into trace logging.
     */
    private static int $traceBaseDepth = 0;

    /**
     * @var string Caller-selected prefix, supplied with any desired brackets.
     */
    private static string $prefix = '';

    /**
     * @var int|null Process ID, resolved once on the first enabled log message.
     */
    private static ?int $pid = null;

    /**
     * @var string|null Dedicated log destination; null uses normal PHP logging.
     */
    private static ?string $logFile = null;

    /** @var string|null Last dedicated log failure, available to authorized configuration views. */
    private static ?string $logFileError = null;

    /** @return string|null Last configuration/write error, cleared when a new destination is configured. */
    public static function getLogFileError(): ?string {
        return self::$logFileError;
    }

    /**
     * Find the PHP account's home without depending on WordPress or Composer.
     * Prefer the effective operating-system account; environment values are fallbacks.
     * Skip inaccessible candidates without emitting warnings or changing the log error.
     *
     * @return string|null Existing absolute home directory, or null when unavailable.
     */
    public static function getHomeDirectory(): ?string {
        // Optional home discovery must not overwrite an actual log configuration failure.
        $previousError = self::$logFileError;
        try {
            $candidates = [];
            if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
                $account = posix_getpwuid(posix_geteuid());
                $candidates[] = is_array($account) ? ($account['dir'] ?? null) : null;
            }
            $candidates[] = getenv('HOME');
            $candidates[] = getenv('USERPROFILE');
            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $candidate !== '' && preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $candidate) && self::attemptLogOperation(static fn(): bool => is_dir($candidate))) {
                    return rtrim($candidate, '/\\') . DIRECTORY_SEPARATOR;
                }
            }
            return null;
        } finally {
            self::$logFileError = $previousError;
        }
    }

    /**
     * Check whether a log can be appended or created, without changing the filesystem.
     * For missing folders, check the nearest existing parent that would create them.
     *
     * @param string $path Absolute log filename.
     * @return bool Whether the current PHP account has access; filesystem warnings are retained as log errors, never printed.
     */
    public static function canWriteLogFile(string $path): bool {
        return self::attemptLogOperation(static function () use ($path): bool {
                    clearstatcache(true, $path);
                    if ($path === '' || str_contains($path, "\0")) {
                        return false;
                    }
                    if (file_exists($path)) {
                        return is_file($path) && is_writable($path);
                    }
                    $directory = dirname($path);
                    while (!file_exists($directory)) {
                        $parent = dirname($directory);
                        if ($parent === $directory) {
                            return false;
                        }
                        $directory = $parent;
                    }
                    return is_dir($directory) && is_writable($directory) && (DIRECTORY_SEPARATOR === '\\' || is_executable($directory));
                });
    }

    /**
     * Select an absolute log path and create its parent directory when necessary.
     * Failed configuration restores normal PHP logging and reports the failure there.
     * The file itself is created when the first message is appended.
     *
     * @param string|null $path Absolute file path, or null to restore normal PHP logging.
     * @return bool Whether the destination was configured successfully.
     */
    public static function setLogFile(?string $path): bool {
        self::$logFile = null;
        self::$logFileError = null;

        if ($path === null) {
            return true;
        }

        if ($path === '' || str_contains($path, "\0") || !preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $path)) {
            self::$logFileError = 'The dedicated log requires an absolute file path.';
            self::fatal(self::$logFileError, __METHOD__);
            return false;
        }

        if (!self::canWriteLogFile($path)) {
            self::$logFileError = 'Cannot write to log file: ' . $path . '. ' . (self::$logFileError ?? 'Check folder access and write permissions.');
            self::fatal(self::$logFileError, __METHOD__);
            return false;
        }
        $directory = dirname($path);
        $created = self::attemptLogOperation(static fn(): bool => is_dir($directory) || mkdir($directory, 0750, true));
        // A concurrent creator may have succeeded even when mkdir reported an error.
        if (!$created && !self::attemptLogOperation(static fn(): bool => is_dir($directory))) {
            self::$logFileError = 'Cannot create log directory: ' . $directory . '. ' . (self::$logFileError ?? 'Check folder access and write permissions.');
            self::fatal(self::$logFileError, __METHOD__);
            return false;
        }
        if (!self::canWriteLogFile($path)) {
            self::$logFileError = 'Cannot write to log file: ' . $path . '. ' . (self::$logFileError ?? 'Check folder access and write permissions.');
            self::fatal(self::$logFileError, __METHOD__);
            return false;
        }

        self::$logFile = $path;
        self::$logFileError = null;

        return true;
    }

    /**
     * Open an append stream for child-process output using the configured logging policy.
     * Prefer the dedicated log, then PHP's file destination, then standard error when
     * PHP uses a non-file destination or its log cannot be opened. Filesystem warnings
     * remain inside Debug, and a failed dedicated destination restores normal logging.
     *
     * @return resource Writable stream; the caller must close its copy after launching the child.
     * @throws \RuntimeException When no diagnostic stream can be opened.
     */
    public static function openLogStream() {
        $default = ini_get('error_log');
        $paths = array_unique(array_filter([
            self::$logFile,
            is_string($default) && $default !== 'syslog' ? $default : null,
            'php://stderr',
        ], static fn(?string $path): bool => $path !== null && $path !== ''));
        foreach ($paths as $path) {
            $stream = false;
            $previousError = self::$logFileError;
            $opened = self::attemptLogOperation(static function () use ($path, &$stream): bool {
                $stream = fopen($path, 'ab');
                return is_resource($stream);
            });
            if ($opened) {
                return $stream;
            }
            if ($path === self::$logFile) {
                self::$logFileError = 'Cannot open log file: ' . $path . '. '
                        . (self::$logFileError ?? 'Check folder access and write permissions.');
                self::$logFile = null;
                self::fatal(self::$logFileError . ' Using the PHP error log.', __METHOD__);
            } else {
                self::$logFileError = $previousError;
            }
        }
        throw new \RuntimeException('Could not open a log stream for child-process output.');
    }

    /**
     * Set the caller-selected logging threshold without reading configuration sources.
     *
     * @param int $level Zero keeps fatal reporting only; levels 1-4 enable errors through trace.
     * @return void
     */
    public static function setLogLevel(int $level): void {
        if ($level < 0 || $level > self::LEVEL_TRACE) {
            throw new \InvalidArgumentException('The logging level must be between 0 and 4.');
        }
        if ($level === self::LEVEL_TRACE && self::$logLevel !== self::LEVEL_TRACE) {
            // Trace logging needs the starting call depth; argument values are intentionally excluded.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
            self::$traceBaseDepth = self::callDepth(\debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        }
        self::$logLevel = $level;
    }

    /**
     * Set the prefix used for each log line, independently of other logger copies.
     *
     * @param string $prefix Formatted plugin label, for example [Joup] or [Joup][Queue].
     * @return void
     */
    public static function setPrefix(string $prefix): void {
        self::$prefix = $prefix;
    }

    /**
     * Write a formatted message to the PHP error log.
     *
     * Behavior:
     * - Messages above the caller-selected threshold are ignored.
     * - All nonfatal entries require WP_DEBUG; fatal entries bypass that requirement.
     * - TRACE messages deeper than TRACE_MAX_DEPTH are ignored.
     * - Large messages are truncated.
     * - The process ID is cached on first use and included at every log level.
     * - Multi-line messages are split so each line carries the prefix.
     *
     * @param int $level One of the LEVEL_* constants.
     * @param string $message Message body to log.
     * @param string|null $context Optional context label appended to the prefix.
     * @return void
     */
    public static function log(int $level, string $message, ?string $context = null): void {
        if ($level > self::$logLevel) {
            return;
        }

        if (($level > self::LEVEL_FATAL) && !(defined('WP_DEBUG') && WP_DEBUG)) {
            return;
        }

        $backtrace = null;
        if ($level === self::LEVEL_TRACE && self::TRACE_MAX_DEPTH >= 0) {
            // Trace logging uses stack depth to limit output; argument values are intentionally excluded.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
            $backtrace = \debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            $depth = \max(0, self::callDepth($backtrace) - self::$traceBaseDepth);
            if ($depth > self::TRACE_MAX_DEPTH) {
                return;
            }
        }
        $context = $context ?? self::caller($backtrace);

        $levelLabel = self::levelLabel($level);
        self::$pid ??= \getmypid();
        $prefix = self::$prefix . "[$levelLabel][PID:" . self::$pid . ']' . ($context === '' ? '' : "[$context]");

        if ($level === self::LEVEL_ERROR || $level === self::LEVEL_FATAL) {
            $message = "" .
                    "==================================================\n" .
                    $levelLabel . "\n" .
                    "--------------------------------------------------\n" .
                    $message . "\n" .
                    "==================================================";
        }

        // Prevent oversized log entries from flooding the log file.
        if (strlen($message) > self::DEBUG_LOG_MESSAGE_LIMIT) {
            $message = substr($message, 0, self::DEBUG_LOG_MESSAGE_LIMIT) . "\n[TRUNCATED]";
        }

        // Convert escaped JSON-style newlines into real line breaks.
        $message = str_replace(
                ["\\r\\n", "\\n", "\\r"],
                ["\r\n", "\n", "\r"],
                $message
        );

        // Split multi-line messages so each line gets the configured prefix.
        $lines = preg_split("/\r\n|\n|\r/", $message);
        if ($lines === false) {
            // Production logging is intentional and centralized here.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            self::write($prefix . ' ' . $message);
            return;
        }

        $entries = [];
        foreach ($lines as $line) {
            if ($line !== '') {
                $entries[] = $prefix . ' ' . $line;
            }
        }

        if ($entries !== []) {
            // Keep an exception or other multi-line message together as one log write.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            self::write(implode("\n", $entries));
        }
    }

    /**
     * Always write a fatal error to the PHP error log, including before configuration.
     * Reporting does not terminate execution; the caller decides whether to throw or stop.
     *
     * @param string $message Fatal error description.
     * @param string|null $context Optional caller context.
     * @return void
     */
    public static function fatal(string $message, ?string $context = null): void {
        self::log(self::LEVEL_FATAL, $message, $context);
    }

    /**
     * Log an error-level message.
     *
     * @param string $message Message.
     * @param string|null $context Context.
     * @return void
     */
    public static function error(string $message, ?string $context = null): void {
        self::log(self::LEVEL_ERROR, $message, $context);
    }

    /**
     * Log a warning-level message.
     *
     * @param string $message Message.
     * @param string|null $context Context.
     * @return void
     */
    public static function warn(string $message, ?string $context = null): void {
        self::log(self::LEVEL_WARN, $message, $context);
    }

    /**
     * Log an info-level message.
     *
     * @param string $message Message.
     * @param string|null $context Context.
     * @return void
     */
    public static function info(string $message, ?string $context = null): void {
        self::log(self::LEVEL_INFO, $message, $context);
    }

    /**
     * Log a trace-level message.
     *
     * Mark function entry and exit, for example trace('Entering', __METHOD__)
     * and trace('Exiting', __METHOD__). Use info() for operational events.
     * Existing begin/end messages express the same function-boundary semantics.
     * TRACE_MAX_DEPTH limits actual PHP nesting relative to where tracing was enabled.
     *
     * @param string $message Message.
     * @param string|null $context Context.
     * @return void
     */
    public static function trace(string $message, ?string $context = null): void {
        self::log(self::LEVEL_TRACE, $message, $context);
    }

    /**
     * Log a Throwable as an error message with file, line, and trace.
     *
     * @param \Throwable $error Exception or error to log.
     * @param string|null $context Optional context label.
     * @return void
     */
    public static function exception(\Throwable $error, ?string $context = null): void {

        $trace = $error->getTraceAsString();

        $message = $error->getMessage() .
                " | " . $error->getFile() . ":" . $error->getLine() .
                "\nTRACE:\n" . $trace;

        self::error($message, $context);
    }

    /**
     * Convert a numeric level constant into a printable label.
     *
     * @param int $level Level.
     * @return string
     */
    private static function levelLabel(int $level): string {
        switch ($level) {
            case self::LEVEL_TRACE:
                return 'TRACE';
            case self::LEVEL_INFO:
                return 'INFO';
            case self::LEVEL_WARN:
                return 'WARN';
            case self::LEVEL_FATAL:
                return 'FATAL';
            case self::LEVEL_ERROR:
                return 'ERROR';
            default:
                return 'LOG';
        }
    }

    /**
     * Return basic PHP runtime environment information.
     *
     * @return array<string,mixed>
     */
    public static function phpInfo(): array {
        return [
            'php_version' => PHP_VERSION,
            'sapi' => php_sapi_name(),
            'os' => PHP_OS_FAMILY,
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'extensions' => get_loaded_extensions(),
        ];
    }

    /**
     * Log a concise PHP environment snapshot; WordPress database diagnostics live in WpEnvironment.
     *
     * @return void
     */
    public static function dumpEnv(): void {
        $php = self::phpInfo();

        $phpJson = json_encode($php, JSON_PARTIAL_OUTPUT_ON_ERROR);

        self::info('ENV PHP: ' . ($phpJson !== false ? $phpJson : '[json_encode failed]'));
    }

    /**
     * Count PHP stack frames outside this logging utility.
     *
     * @param array<int,array<string,mixed>> $backtrace Stack without arguments.
     * @return int External call depth.
     */
    private static function callDepth(array $backtrace): int {
        $depth = 0;
        foreach ($backtrace as $frame) {
            if (($frame['class'] ?? null) !== self::class) {
                $depth++;
            }
        }
        return $depth;
    }

    /**
     * Handle expected filesystem warnings locally so log failures cannot send HTTP output.
     * Convert warnings only during the operation; callers report failures to the fallback log.
     * Always restore the application's previous handler, including when an operation throws.
     *
     * @param callable():bool $operation Directory creation or dedicated log append.
     * @return bool Whether the operation succeeded without a filesystem warning.
     */
    private static function attemptLogOperation(callable $operation): bool {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException(esc_html($message), 0, (int) $severity, esc_html($file), (int) $line);
        }, E_WARNING);
        try {
            return $operation();
        } catch (\ErrorException $error) {
            self::$logFileError = $error->getMessage();
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Append one formatted message, falling back to PHP logging if the write fails.
     * Dedicated files receive UTC timestamps because PHP does not add them in append mode.
     *
     * @param string $message Prefixed message, possibly containing multiple lines.
     * @return void
     */
    private static function write(string $message): void {
        if (self::$logFile !== null) {
            $timestamp = '[' . gmdate('d-M-Y H:i:s') . ' UTC] ';
            $entry = $timestamp . str_replace("\n", "\n" . $timestamp, $message) . PHP_EOL;
            if (self::attemptLogOperation(static fn(): bool => error_log($entry, 3, self::$logFile))) {
                return;
            }
            self::$logFileError = 'Cannot append to log file: ' . self::$logFile . '. ' . (self::$logFileError ?? 'Check folder access and write permissions.');
            self::$logFile = null;
            error_log(self::$logFileError . ' Using the PHP error log.');
        }
        error_log($message);
    }

    /**
     * Determine the first external caller outside the Debug class.
     *
     * Walks the stack and skips all frames belonging to the current Debug class.
     * Returns the first frame that is not part of the Debug utility.
     *
     * @param array<int,array<string,mixed>>|null $backtrace Existing stack inspection, if available.
     * @return string Caller in the form Class::method or function
     */
    private static function caller(?array $backtrace = null): string {

        // Resolve the log caller without capturing argument values.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
        $bt = $backtrace ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

        foreach ($bt as $frame) {

            if (!isset($frame['function'])) {
                continue;
            }

            $class = $frame['class'] ?? null;

            // Skip all frames belonging to Debug itself
            if ($class === __CLASS__) {
                continue;
            }

            $func = $frame['function'];

            if ($class) {
                $func = $class . '::' . $func;
            }

            // Strip namespace for readability
            $pos = strrpos($func, '\\');
            if ($pos !== false) {
                $func = substr($func, $pos + 1);
            }

            return $func;
        }

        return 'global';
    }
}
