<?php

/**
 * Joup Queue
 *
 * Complete validated server input, including saved configuration and execution-only values.
 *
 * File: JobQueueServerSettings.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Settings;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Shared\Normalize;

/**
 * Complete validated server input, including saved configuration and execution-only values.
 */
final class JobQueueServerSettings {

    /**
     * @var array<string,array{default:bool|int|string,min?:int,max?:int,choices?:array<int,string>}>
     */
    public const RULES = [
        'system_cron_multi_process' => ['default' => false],
        'wp_cron_max_parents' => ['default' => 1, 'min' => 1, 'max' => 64],
        'history_retention_hours' => ['default' => 24, 'min' => 1, 'max' => 720],
        'system_cron_enabled' => ['default' => true],
        'system_cron_multi_process_runtime_seconds' => ['default' => 600, 'min' => 1, 'max' => 86400],
        'wp_cron_runtime_seconds' => ['default' => 20, 'min' => 1, 'max' => 86400],
        'wp_cron_runtime_buffer_seconds' => ['default' => 5, 'min' => 0, 'max' => 300],
        'wp_cron_job_timeout' => ['default' => 120, 'min' => 10, 'max' => 86400],
        'wp_cron_heartbeat_interval_seconds' => ['default' => 5, 'min' => 1, 'max' => 3600],
        'wp_cron_enabled' => ['default' => false],
        'wp_cron_interval' => ['default' => 60, 'min' => 60, 'max' => 86400],
        'runtime_buffer_seconds' => ['default' => 5, 'min' => 0, 'max' => 300],
        'system_cron_multi_process_runtime_buffer_seconds' => ['default' => 5, 'min' => 0, 'max' => 300],
        'runtime_seconds' => ['default' => 600, 'min' => 1, 'max' => 86400],
        'queue_name' => ['default' => ''],
        'processes' => ['default' => 1, 'min' => 1, 'max' => 64],
        'max_parents' => ['default' => 1, 'min' => 1, 'max' => 64],
        'poll_interval_ms' => ['default' => 5000, 'min' => 10, 'max' => 60000],
        'termination_grace_seconds' => ['default' => 2, 'min' => 0, 'max' => 60],
        'retry_limit' => ['default' => 3, 'min' => 0, 'max' => 10],
        'job_timeout' => ['default' => 900, 'min' => 10, 'max' => 86400],
        'heartbeat_interval_seconds' => ['default' => 60, 'min' => 1, 'max' => 3600],
        'default_job_expiration_hours' => ['default' => 1, 'min' => 1, 'max' => 24],
        'log_file' => ['default' => ''],
        'log_level' => ['default' => 0, 'min' => 0, 'max' => 4],
        'trigger' => ['default' => 'system_cron', 'choices' => ['system_cron', 'wp_cron']],
        'mode' => ['default' => 'manager', 'choices' => ['manager', 'runner']],
        'runner_id' => ['default' => ''],
    ];

    /**
     * @var array<int,string> Per-invocation values that must never be persisted as configuration.
     */
    public const EXECUTION_KEYS = ['mode', 'runner_id', 'trigger', 'queue_name'];

    private static ?self $current = null;

    /**
     * @var array<string,bool|int|string> Validated, normalized configuration.
     */
    private readonly array $values;

    /**
     * @param array<string,mixed> $input Configuration values; omitted keys use defaults.
     * @return void
     * @throws \InvalidArgumentException When configuration values or their relationships are invalid.
     */
    private function __construct(array $input) {
        Debug::trace('Entering', __METHOD__);
        try {
            $errors = [];
            if (\array_diff_key($input, self::RULES) !== []) {
                $errors[] = 'The settings contain an unknown field.';
            }
            $input += [
                'system_cron_multi_process_runtime_buffer_seconds' => $input['runtime_buffer_seconds'] ?? self::RULES['runtime_buffer_seconds']['default'],
            ];
            $values = self::defaults();
            foreach (self::RULES as $key => $rule) {
                $value = \array_key_exists($key, $input) ? $input[$key] : $rule['default'];
                $label = \ucfirst(\str_replace('_', ' ', $key));
                if (\is_bool($rule['default'])) {
                    if (!\in_array($value, [true, false, 0, 1, '0', '1'], true)) {
                        $errors[] = $label . ' must be enabled or disabled.';
                    } else {
                        $values[$key] = (bool) $value;
                    }
                } elseif (\is_int($rule['default'])) {
                    $number = !\is_bool($value) && (\is_int($value) || \is_string($value)) ? \filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $rule['min'], 'max_range' => $rule['max']]]) : false;
                    if ($number === false) {
                        $errors[] = $label . ' must be a whole number between ' . $rule['min'] . ' and ' . $rule['max'] . '.';
                    } else {
                        $values[$key] = $number;
                    }
                } elseif (!\is_string($value) || \strlen($value) > 4096 || \str_contains($value, "\0")) {
                    $errors[] = $label . ' must be a valid text value.';
                } else {
                    $value = \trim($value);
                    if (isset($rule['choices']) && !\in_array($value, $rule['choices'], true)) {
                        $errors[] = $label . ' has an invalid selection.';
                    } else {
                        $values[$key] = $value;
                    }
                }
            }
            if ($values['queue_name'] !== '') {
                try {
                    $values['queue_name'] = Normalize::jobqueueIdentifier($values['queue_name']);
                } catch (\InvalidArgumentException $error) {
                    $errors[] = $error->getMessage();
                }
            }
            if ($values['mode'] === 'runner' && !\preg_match('/\A[a-f0-9]{32}\z/', $values['runner_id'])) {
                $errors[] = 'Runner mode requires an assigned 32-character hexadecimal runner ID.';
            } elseif ($values['mode'] === 'manager' && $values['runner_id'] !== '') {
                $errors[] = 'A runner ID is only accepted in runner mode.';
            }
            foreach (['log_file'] as $key) {
                $path = $values[$key];
                if ($path !== '' && !\preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $path)) {
                    $errors[] = \ucfirst(\str_replace('_', ' ', $key)) . ' must be an absolute path.';
                }
            }
            if (!\array_key_exists('heartbeat_interval_seconds', $input)) {
                $values['heartbeat_interval_seconds'] = \min($values['heartbeat_interval_seconds'], $values['job_timeout'] - 1);
            }
            if ($values['heartbeat_interval_seconds'] >= $values['job_timeout']) {
                $errors[] = 'The heartbeat interval must be shorter than the job timeout.';
            }
            if ($values['wp_cron_heartbeat_interval_seconds'] >= $values['wp_cron_job_timeout']) {
                $errors[] = 'The WP-Cron heartbeat interval must be shorter than its job timeout.';
            }
            if ($values['wp_cron_enabled'] && $values['wp_cron_runtime_buffer_seconds'] >= $values['wp_cron_runtime_seconds']) {
                $errors[] = 'Runtime Buffer (seconds) must be shorter than Runtime (seconds).';
            }
            if ($errors !== []) {
                throw new \InvalidArgumentException(\implode("\n", $errors));
            }
            $this->values = $values;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<string,bool|int|string> Factory defaults before legacy configuration.
     */
    public static function defaults(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return \array_map(static fn(array $rule): bool|int|string => $rule['default'], self::RULES);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<string,mixed> Host-aware defaults with legacy constant overrides.
     */
    public static function initialValues(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            $values = self::defaults();
            $limit = (int) ini_get('max_execution_time');
            if ($limit > 0) {
                $values['wp_cron_runtime_seconds'] = min(self::RULES['wp_cron_runtime_seconds']['max'],
                        max(1, $limit));
            }
            foreach ([
        'wp_cron_enabled' => 'JOUP_QUEUE_WP_CRON_ENABLED',
        'max_parents' => 'JOUP_QUEUE_MAX_PARENTS',
        'wp_cron_runtime_seconds' => 'JOUP_QUEUE_WP_CRON_RUNTIME',
        'log_level' => 'JOUP_QUEUE_DEBUG_LOG_LEVEL',
            ] as $key => $constant) {
                if (\defined($constant)) {
                    $values[$key] = \constant($constant);
                }
            }
            return $values;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Validate the complete configuration atomically; no partial update is accepted.
     *
     * @param array<string,mixed> $input Configuration values; omitted keys use factory defaults.
     * @return self Normalized settings.
     * @throws \InvalidArgumentException When configuration is invalid.
     */
    public static function fromArray(array $input): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return new self($input);
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Resolve this invocation's queue selection and configured runner count.
     *
     * @param array<int,string> $registered All registered queues, used to reject unknown selections.
     * @return array<string|int,int> Selected queues and runner counts.
     */
    public function getProcessCounts(array $registered): array {
        Debug::trace('Entering', __METHOD__);
        try {
            $selected = $this->getString('queue_name');
            if ($selected !== '' && !\in_array($selected, $registered, true)) {
                throw new \InvalidArgumentException('No worker is registered for queue: ' . $selected);
            }
            $out = [];
            foreach ($selected === '' ? $registered : [$selected] as $name) {
                $out[$name] = $this->getInt('processes');
            }
            return $out;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Map trigger-specific policy to the shared manager/runner setting names.
     * @param string $context system_cron or wp_cron.
     * @return self Invocation-local settings; saved values remain unchanged.
     */
    public function forContext(string $context): self {
        if ($context === 'system_cron') {
            if (!$this->getBool('system_cron_multi_process')) {
                return $this;
            }
            return self::fromArray(array_replace($this->values,
                                    ['runtime_seconds' => $this->values['system_cron_multi_process_runtime_seconds'],
                                        'runtime_buffer_seconds' => $this->values['system_cron_multi_process_runtime_buffer_seconds']]));
        }
        if ($context !== 'wp_cron') {
            throw new \InvalidArgumentException('Unknown cron context.');
        }
        $values = $this->values;
        foreach (['runtime_seconds', 'runtime_buffer_seconds', 'job_timeout', 'heartbeat_interval_seconds', 'max_parents'] as $key) {
            $values[$key] = $values['wp_cron_' . $key];
        }
        $values['processes'] = 1;
        $values['queue_name'] = '';
        return self::fromArray($values);
    }

    /**
     * @return self Effective configuration for this request; standalone API users receive initial defaults.
     */
    public static function current(): self {
        Debug::trace('Entering', __METHOD__);
        try {
            return self::$current ??= self::fromArray(self::initialValues());
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param self $settings Effective request configuration.
     * @return void
     */
    public static function configure(self $settings): void {
        Debug::trace('Entering', __METHOD__);
        try {
            self::$current = $settings;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<string,bool|int|string> Complete normalized configuration.
     */
    public function toArray(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->values;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @return array<string,bool|int|string> Configuration values without per-invocation process identity.
     */
    public function toPersistentArray(): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return \array_diff_key($this->values, \array_fill_keys(self::EXECUTION_KEYS, true));
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $key Integer setting.
     * @return int
     */
    public function getInt(string $key): int {
        Debug::trace('Entering', __METHOD__);
        try {
            $value = $this->values[$key] ?? null;
            if (!\is_int($value)) {
                throw new \LogicException('Not an integer setting: ' . $key);
            }
            return $value;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $key Boolean setting.
     * @return bool
     */
    public function getBool(string $key): bool {
        Debug::trace('Entering', __METHOD__);
        try {
            $value = $this->values[$key] ?? null;
            if (!\is_bool($value)) {
                throw new \LogicException('Not a boolean setting: ' . $key);
            }
            return $value;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param string $key Text setting.
     * @return string
     */
    public function getString(string $key): string {
        Debug::trace('Entering', __METHOD__);
        try {
            $value = $this->values[$key] ?? null;
            if (!\is_string($value)) {
                throw new \LogicException('Not a text setting: ' . $key);
            }
            return $value;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
