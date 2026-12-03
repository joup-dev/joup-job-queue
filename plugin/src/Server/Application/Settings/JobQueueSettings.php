<?php

/**
 * Joup Queue
 *
 * Read, validate and persist JobQueue configuration through platform-selected options.
 *
 * File: JobQueueSettings.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Settings;

use JOUP\Queue\Server\Application\JobQueueLicense;
use function JOUP\Queue\Shared\Html\esc_html;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Infrastructure\Persistence\Options\Options;

/**
 * Read and validate persistent configuration independently of the host framework.
 */
final class JobQueueSettings {

    public const OPTION = 'amsas_jobqueue_settings';

    /**
     * @var array<string,array{string,float|int}> Form fields mapped to stored units and display units per stored unit.
     */
    public const DISPLAY_UNITS = [
        'poll_interval_seconds' => ['poll_interval_ms', 0.001],
    ];

    private ?string $loadError = null;
    private Options $options;

    /**
     * Resolve option persistence through its platform/test factory.
     */
    public function __construct() {
        $this->options = Options::create();
    }

    /**
     * @return JobQueueServerSettings Effective saved configuration, or safe defaults on corrupt storage.
     */
    public function get(): JobQueueServerSettings {
        Debug::trace('Entering', __METHOD__);
        try {
            $saved = $this->options->get(self::OPTION, []);
            try {
                $this->loadError = null;
                if (!\is_array($saved)) {
                    throw new \InvalidArgumentException('Saved settings are not a settings map.');
                }
                $saved = \array_diff_key(\array_intersect_key($saved, JobQueueServerSettings::RULES),
                        \array_fill_keys(JobQueueServerSettings::EXECUTION_KEYS, true));
                // Preserve the previously shared buffer as each mode's starting value.
                foreach (['system_cron' => 'runtime_buffer_seconds'] as $context => $legacyKey) {
                    $newKey = $context . '_multi_process_runtime_buffer_seconds';
                    if (!array_key_exists($newKey, $saved) && array_key_exists($legacyKey, $saved)) {
                        $saved[$newKey] = $saved[$legacyKey];
                    }
                }
                // Keep free installs usable when saved options came from a Pro installation.
                if (!JobQueueLicense::allowsMultiProcess()) {
                    $saved['system_cron_multi_process'] = false;
                }
                $initial = JobQueueServerSettings::initialValues();
                // Let the default heartbeat adjust to a saved timeout when no interval was saved.
                unset($initial['heartbeat_interval_seconds']);
                return JobQueueServerSettings::fromArray(\array_replace($initial, $saved));
            } catch (\InvalidArgumentException $error) {
                // Corrupt options must not take down the site or enable automatic processing unexpectedly.
                $this->loadError = $error->getMessage();
                Debug::fatal('Invalid configuration; automatic processing is paused: ' . $this->loadError);
                return JobQueueServerSettings::fromArray(\array_replace(JobQueueServerSettings::defaults(), ['wp_cron_enabled' => false, 'system_cron_enabled' => false]));
            }
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param JobQueueServerSettings $settings Validated configuration to persist.
     * @return void
     */
    public function save(JobQueueServerSettings $settings): void {
        Debug::trace('Entering', __METHOD__);
        try {
            $values = $settings->toPersistentArray();
            if (!$this->options->set(self::OPTION, $values) && $this->options->get(self::OPTION) !== $values) {
                throw new \RuntimeException('Could not save Joup JobQueue settings.');
            }
            $this->loadError = null;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Validate a submitted settings map without saving or changing runtime configuration.
     *
     * @param mixed $input Submitted persistent settings.
     * @return array<string,bool|int|string> Complete normalized persistent settings.
     * @throws \InvalidArgumentException When input is invalid.
     */
    public function sanitize(mixed $input): array {
        if (!\is_array($input)) {
            throw new \InvalidArgumentException('The settings form is invalid. Reload the page and try again.');
        }
        if (\array_intersect(\array_keys($input), JobQueueServerSettings::EXECUTION_KEYS) !== []) {
            throw new \InvalidArgumentException('Execution-only values cannot be changed through the settings form.');
        }
        // Mode is a form control; retain the existing enable/multi-process storage contract.
        foreach (['wp_cron', 'system_cron'] as $context) {
            $key = $context . '_execution_mode';
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $mode = $input[$key];
            if (!is_string($mode) || !in_array($mode, ['disabled', 'single_process', 'multi_process'], true)) {
                throw new \InvalidArgumentException('Select a valid execution mode.');
            }
            $input[$context . '_enabled'] = $mode !== 'disabled';
            if ($context === 'wp_cron' && $mode === 'multi_process') {
                throw new \InvalidArgumentException('WP-Cron supports Single-Process execution only. Use System Cron for Multi-Process execution.');
            }
            if ($context === 'system_cron') {
                $input['system_cron_multi_process'] = $mode === 'multi_process';
            }
            unset($input[$key]);
        }
        if (!JobQueueLicense::allowsMultiProcess()
                && !empty($input['system_cron_multi_process'])) {
            throw new \InvalidArgumentException('Multi-Process execution requires a Joup JobQueue Pro license.');
        }
        // Convert display units while retaining existing persisted units and execution contracts.
        foreach (self::DISPLAY_UNITS as $field => [$storedKey, $displayUnitsPerUnit]) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $displayValue = is_string($input[$field]) || is_int($input[$field]) || is_float($input[$field]) ? filter_var($input[$field], FILTER_VALIDATE_FLOAT) : false;
            $units = $displayValue === false ? NAN : $displayValue / $displayUnitsPerUnit;
            $rule = JobQueueServerSettings::RULES[$storedKey];
            if (!is_finite($units) || $units < $rule['min'] || $units > $rule['max'] || abs($units - round($units)) > 0.000001) {
                throw new \InvalidArgumentException('Invalid time value for ' . esc_html($field) . '.');
            }
            $input[$storedKey] = (int) round($units);
            unset($input[$field]);
        }
        // Resolve home-relative input once on save so web and CLI use the same absolute file.
        if (isset($input['log_file']) && is_string($input['log_file'])) {
            $path = trim($input['log_file']);
            if ($path !== '' && !preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', $path)) {
                $home = Debug::getHomeDirectory();
                if ($home === null) {
                    throw new \InvalidArgumentException('Home directory is unavailable. Enter the full Log File path.');
                }
                $input['log_file'] = $home . $path;
            }
        }
        $settings = JobQueueServerSettings::fromArray(\array_replace($this->get()->toArray(), $input));
        return $settings->toPersistentArray();
    }

    /**
     * @return string|null Last loading error for the settings flow to display.
     */
    public function getLoadError(): ?string {
        Debug::trace('Entering', __METHOD__);
        try {
            return $this->loadError;
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }
}
