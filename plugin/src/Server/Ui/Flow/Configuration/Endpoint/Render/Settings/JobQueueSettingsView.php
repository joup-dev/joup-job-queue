<?php
/**
 * Joup Queue
 *
 * Render an escaped HTML form from caller-supplied integration data, without WordPress APIs.
 *
 * File: JobQueueSettingsView.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings;

use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use function JOUP\Queue\Shared\Html\esc_html;
use function JOUP\Queue\Shared\Html\esc_attr;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;

/**
 * Render an escaped HTML form from caller-supplied integration data, without WordPress APIs.
 */
final class JobQueueSettingsView {

    /**
     * @param string $formAction Trusted destination supplied by the adapter.
     * @param \Closure|null $settingsFields Adapter callback that outputs framework-generated hidden fields.
     * @param int|null $phpTimeLimit Detected PHP limit in seconds, zero for unlimited, or null if unavailable.
     * @param string|null $homeDirectory Detected account home, including its trailing separator.
     * @param bool|null $logFileWritable Access check for the saved destination, or null for the default log.
     * @param string|null $logFileError Last dedicated log configuration/write failure.
     * @param bool $proEnabled Whether the adapter verified a valid Pro license.
     * @return void
     */
    public function __construct(
            private readonly string $formAction = '',
            private readonly ?\Closure $settingsFields = null,
            private readonly ?int $phpTimeLimit = null,
            private readonly ?string $homeDirectory = null,
            private readonly ?bool $logFileWritable = null,
            private readonly ?string $logFileError = null,
            private readonly bool $proEnabled = false
    ) {
        
    }

    /**
     * Define each tab directly in display order; metadata controls execution-mode availability.
     * @param string $tab Selected configuration tab.
     * @return array<string,array<string,array{label:string,help:string,choices?:array<string|int,string>,mode?:string}>>
     */
    private function sections(string $tab): array {
        Debug::trace('Entering', __METHOD__);
        try {
            return match ($tab) {
                Request::WP_CRON => [
                    'Manager Settings' => [
                        'wp_cron_runtime_seconds' => ['label' => 'Runtime (seconds)', 'help' => '<strong>Runtime (seconds)</strong> sets one time budget for the Manager and all its Runners. Startup uses part of this budget. An active Job may finish after the budget ends. PHP and web-server time limits may stop execution before <strong>Runtime (seconds)</strong> ends.', 'mode' => 'single_process'],
                        'wp_cron_runtime_buffer_seconds' => ['label' => 'Runtime Buffer (seconds)', 'help' => 'Runners stop taking new Jobs at <strong>Runtime (seconds)</strong> minus <strong>Runtime Buffer (seconds)</strong>. This leaves time for Jobs already running to finish.', 'mode' => 'single_process'],
                        'wp_cron_max_parents' => ['label' => 'Maximum Concurrent Managers', 'help' => '<strong>Maximum Concurrent Managers</strong> limits how many Managers this trigger can run at once. WP-Cron and System Cron have separate limits.'],
                        'wp_cron_interval' => ['label' => 'Schedule Interval (seconds)', 'help' => '<strong>Schedule Interval (seconds)</strong> sets how often Joup JobQueue becomes due to run through WP-Cron. It runs when a site visit or another request triggers WP-Cron.'],
                    ],
                    'Health Settings' => [
                        'wp_cron_heartbeat_interval_seconds' => ['label' => 'Heartbeat Interval (seconds)', 'help' => 'Managers and Runners use <strong>Heartbeat Interval (seconds)</strong> to report that they are still running. Keep it shorter than <strong>Inactivity Timeout (seconds)</strong>. JobWorkers must report Job activity during long tasks.'],
                        'wp_cron_job_timeout' => ['label' => 'Inactivity Timeout (seconds)', 'help' => 'If an execution stops reporting heartbeats for <strong>Inactivity Timeout (seconds)</strong>, it may be stuck, waiting for a response, or no longer running. Cleanup may stop its Runner and retry its Job. <strong>Timeout Retry Limit</strong> under Settings > Jobs sets how many retries are allowed. When no retries remain, the Job is marked Failed.'],
                    ],
                ],
                Request::SYSTEM_CRON => [
                    'Manager Settings' => [
                        'runtime_seconds' => ['label' => 'Runtime (seconds)', 'help' => '<strong>Runtime (seconds)</strong> sets one time budget for the Manager and all its Runners. Startup uses part of this budget. An active Job may finish after the budget ends. Your host may limit process time and how often cron can run. Choose <strong>Runtime (seconds)</strong> to fit those limits.', 'mode' => 'single_process'],
                        'runtime_buffer_seconds' => ['label' => 'Runtime Buffer (seconds)', 'help' => 'Runners stop taking new Jobs at <strong>Runtime (seconds)</strong> minus <strong>Runtime Buffer (seconds)</strong>. This leaves time for Jobs already running to finish.', 'mode' => 'single_process'],
                        'system_cron_multi_process_runtime_seconds' => ['label' => 'Runtime (seconds)', 'help' => '<strong>Runtime (seconds)</strong> sets one time budget for the Manager and all its Runners. Startup uses part of this budget. An active Job may finish after the budget ends. Your host may limit process time and how often cron can run. Choose <strong>Runtime (seconds)</strong> to fit those limits.', 'mode' => 'multi_process'],
                        'system_cron_multi_process_runtime_buffer_seconds' => ['label' => 'Runtime Buffer (seconds)', 'help' => 'Runners stop taking new Jobs at <strong>Runtime (seconds)</strong> minus <strong>Runtime Buffer (seconds)</strong>. This leaves time for Jobs already running to finish.', 'mode' => 'multi_process'],
                        'max_parents' => ['label' => 'Maximum Concurrent Managers', 'help' => '<strong>Maximum Concurrent Managers</strong> limits how many Managers this trigger can run at once. WP-Cron and System Cron have separate limits.'],
                    ],
                    'Runner Settings' => [
                        'processes' => ['label' => 'Runners per Queue', 'help' => '<strong>Runners per Queue</strong> sets how many Runners each Manager starts for each registered Queue. More Runners can process more Jobs at once, but use more server resources.', 'mode' => 'multi_process'],
                        'poll_interval_ms' => ['label' => 'Polling Interval (seconds)', 'help' => 'Runners wait for <strong>Polling Interval (seconds)</strong> before checking again when no Jobs are ready. They do not wait between Jobs that are ready to run.'],
                        'termination_grace_seconds' => ['label' => 'Termination Grace Period (seconds)', 'help' => 'The Manager waits for <strong>Termination Grace Period (seconds)</strong> after asking an unresponsive Runner to stop before forcing it to stop.', 'mode' => 'multi_process'],
                    ],
                    'Health Settings' => [
                        'heartbeat_interval_seconds' => ['label' => 'Heartbeat Interval (seconds)', 'help' => 'Managers and Runners use <strong>Heartbeat Interval (seconds)</strong> to report that they are still running. Keep it shorter than <strong>Inactivity Timeout (seconds)</strong>. JobWorkers must report Job activity during long tasks.'],
                        'job_timeout' => ['label' => 'Inactivity Timeout (seconds)', 'help' => 'If an execution stops reporting heartbeats for <strong>Inactivity Timeout (seconds)</strong>, it may be stuck, waiting for a response, or no longer running. Cleanup may stop its Runner and retry its Job. <strong>Timeout Retry Limit</strong> under Settings > Jobs sets how many retries are allowed. When no retries remain, the Job is marked Failed.'],
                    ],
                ],
                Request::LOGGING => [
                    'Log Settings' => [
                        'log_file' => ['label' => 'Log File', 'help' => 'When <strong>Log File</strong> is blank, the default WordPress log file is used. For a custom log file, enter a file path in an accessible, writable folder. Paths without a home directory use the home directory shown before the field. For security, store the log file outside the public www directory.'],
                        'log_level' => ['label' => 'Log Level', 'help' => '<strong>Log Level</strong> controls how much detail Joup JobQueue writes to the log. Higher levels write more detail. Nonfatal entries also require WP_DEBUG to be enabled. Fatal errors are always logged.', 'choices' => ['Disabled', 'Errors', 'Warnings', 'Information', 'Trace']],
                    ],
                ],
                default => [
                    'History' => [
                        'history_retention_hours' => ['label' => 'History Retention (hours)', 'help' => '<strong>History Retention (hours)</strong> sets how long to keep Manager, Runner, and Job records. The period starts after a process completes, expires, or fails.'],
                    ],
                    'Jobs' => [
                        'retry_limit' => ['label' => 'Timeout Retry Limit', 'help' => '<strong>Timeout Retry Limit</strong> sets how many times a timed-out Job can be tried again after its first attempt. Set it to 0 to prevent retries. Jobs that report a failure are not retried.'],
                        'default_job_expiration_hours' => ['label' => 'Job Expiry (hours)', 'help' => 'Jobs that wait more than <strong>Job Expiry (hours)</strong> after their scheduled start date are marked Expired and will no longer run. Expired jobs are deleted after <strong>History Retention (hours)</strong>.'],
                    ],
                ],
            };
        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * @param array<string,bool|int|string> $values Saved or submitted values.
     * @param string $tab Configuration tab defining which fields are displayed.
     * @return string Complete admin settings view.
     */
    public function handleRenderRequest(array $values, string $tab = Request::SETTINGS): string {
        \ob_start();
        try {
            $this->handleRenderOutput($values, $tab);
            return (string) \ob_get_clean();
        } catch (\Throwable $error) {
            \ob_end_clean();
            throw $error;
        }
    }

    /**
     * @param array<string,bool|int|string> $values Saved or submitted values.
     * @param string $tab Configuration tab defining which fields are displayed.
     * @return void Outputs the settings form with values escaped at each insertion.
     */
    public function handleRenderOutput(array $values, string $tab = Request::SETTINGS): void {
        Debug::trace('Entering', __METHOD__);
        try {
            $cronTab = in_array($tab, [Request::WP_CRON, Request::SYSTEM_CRON], true);
            $executionMode = 'disabled';
            if ($cronTab && ($values[$tab . '_enabled'] ?? JobQueueServerSettings::RULES[$tab . '_enabled']['default'])) {
                $executionMode = $tab === Request::SYSTEM_CRON && $this->proEnabled && !empty($values['system_cron_multi_process']) ? 'multi_process' : 'single_process';
            }
            ?>
                <div class="jobqueue-settings">
                    <form id="joup-queue-settings-form" method="post" action="<?php echo esc_attr($this->formAction); ?>">
                        <?php if ($this->settingsFields !== null) { ($this->settingsFields)(); } ?>
                        <?php if ($cronTab): ?>
                            <h2><?php echo esc_html('Execution Mode'); ?></h2>
                            <fieldset class="jobqueue-execution-mode">
                                <legend class="screen-reader-text"><?php echo esc_html('Execution Mode'); ?></legend>
                                <div class="jobqueue-mode-choices">
                                    <?php foreach (array_merge(['disabled' => 'Disabled', 'single_process' => 'Single-Process'], $tab === Request::SYSTEM_CRON ? ['multi_process' => 'Multi-Process (Pro)'] : []) as $mode => $label): ?>
                                        <label><input type="radio" data-execution-mode-choice name="<?php echo esc_attr(JobQueueSettings::OPTION . '[' . $tab . '_execution_mode]'); ?>" value="<?php echo esc_attr($mode); ?>" <?php echo $mode === 'multi_process' && !$this->proEnabled ? 'disabled' : ''; ?> <?php echo $executionMode === $mode ? 'checked' : ''; ?>> <?php echo esc_html($label); ?></label>
                                    <?php endforeach; ?>
                                </div>
                                <?php if ($tab === Request::SYSTEM_CRON): ?>
                                    <p class="description"><?php echo esc_html('Multi-Process is a Pro feature and requires a valid license. Enter your license on the License tab. It is not available in the free version.'); ?></p>
                                <?php else: ?>
                                    <p class="description"><?php echo esc_html('WP-Cron intentionally supports Single-Process execution only. For Multi-Process execution, use System Cron with a Pro license.'); ?></p>
                                <?php endif; ?>
                            </fieldset>
                        <?php endif; ?>
                        <?php if ($cronTab): ?>
                            <div class="jobqueue-settings-introduction">
                                <?php if ($tab === Request::SYSTEM_CRON): ?>
                                    <p><?php echo esc_html('Most hosting providers support system cron jobs, even on shared hosting plans. We recommend Single-Process system cron to trigger and run Joup JobQueue for most users. Multi-Process is an advanced mode and may require a dedicated hosting plan. It is a Pro feature and requires a license; it is not available in the free version.'); ?></p>
                                <?php endif; ?>
                                <p><?php echo esc_html('Configure how queued jobs are processed.'); ?></p>
                                <p><?php echo esc_html('Joup JobQueue needs WP-Cron or system cron to regularly trigger it to check for and process queued jobs. You can use both together. We recommend system cron with WP-CLI because it runs on a set schedule. WP-Cron depends on visits to your site. To learn more about WP-Cron, search WordPress.org.'); ?></p>
                                <p><?php echo esc_html('Single-process mode works with the widest range of hosts. Multi-process mode requires a Pro license and hosting that supports separate processes.'); ?></p>
                            </div>
                        <?php endif; ?>
                        <div data-execution-settings <?php echo $cronTab && $executionMode === 'disabled' ? 'hidden' : ''; ?>>
                            <?php foreach ($this->sections($tab) as $section => $fields): ?>
                                <?php
                                $modes = array_values(array_unique(array_map(static fn(array $field): string => $field['mode'] ?? 'shared', $fields)));
                                $sectionMode = count($modes) === 1 && $modes[0] !== 'shared' ? $modes[0] : null;
                                ?>
                                <section class="jobqueue-settings-section" data-settings-section="<?php echo esc_attr($section); ?>" <?php if ($sectionMode !== null): ?>data-execution-mode="<?php echo esc_attr($sectionMode); ?>" <?php echo $executionMode !== $sectionMode ? 'hidden' : ''; ?><?php endif; ?>>
                                    <h2><?php echo esc_html($section); ?></h2>
                                    <table class="form-table" role="presentation"><tbody>
                                            <?php
                                            foreach ($fields as $key => $field):
                                                $fieldMode = $field['mode'] ?? null;
                                                $hidden = $fieldMode !== null && $executionMode !== $fieldMode;
                                                $disabled = $cronTab && ($executionMode === 'disabled' || $hidden);
                                                $rule = JobQueueServerSettings::RULES[$key];
                                                $value = $values[$key] ?? $rule['default'];
                                                $id = 'jobqueue-' . $key;
                                                $step = 1;
                                                foreach (JobQueueSettings::DISPLAY_UNITS as $fieldKey => [$storedKey, $displayUnitsPerUnit]) {
                                                    if ($key !== $storedKey) {
                                                        continue;
                                                    }
                                                    $key = $fieldKey;
                                                    $id = 'jobqueue-' . $key;
                                                    $value *= $displayUnitsPerUnit;
                                                    $rule['min'] *= $displayUnitsPerUnit;
                                                    $rule['max'] *= $displayUnitsPerUnit;
                                                    $step = $displayUnitsPerUnit;
                                                    break;
                                                }
                                                if ($key === 'log_file' && $this->homeDirectory !== null && str_starts_with((string) $value, $this->homeDirectory)) {
                                                    $value = substr((string) $value, strlen($this->homeDirectory));
                                                }
                                                $name = JobQueueSettings::OPTION . '[' . $key . ']';
                                                ?>
                                                <tr <?php if ($fieldMode !== null): ?>data-execution-mode="<?php echo esc_attr($fieldMode); ?>" <?php echo $hidden ? 'hidden' : ''; ?><?php endif; ?>><th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($field['label']); ?></label></th><td>
                                                        <?php if (\is_bool($rule['default'])): ?>
                                                            <input type="hidden" name="<?php echo esc_attr($name); ?>" value="0">
                                                            <input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="1" <?php echo \in_array($value, [true, 1, '1'], true) ? 'checked' : ''; ?> aria-describedby="<?php echo esc_attr($id . '-help'); ?>">
                                                        <?php elseif (isset($field['choices'])): ?>
                                                            <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" aria-describedby="<?php echo esc_attr($id . '-help'); ?>">
                                                                <?php foreach ($field['choices'] as $option => $label): ?>
                                                                    <option value="<?php echo esc_attr((string) $option); ?>" <?php echo (string) $value === (string) $option ? 'selected' : ''; ?>><?php echo esc_html($label); ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        <?php elseif (\is_int($rule['default'])): ?>
                                                            <input type="number" <?php echo $disabled ? 'disabled' : ''; ?> id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr((string) $value); ?>" min="<?php echo esc_attr((string) $rule['min']); ?>" max="<?php echo esc_attr((string) $rule['max']); ?>" step="<?php echo esc_attr((string) $step); ?>" required aria-describedby="<?php echo esc_attr($id . '-help'); ?>">
                                                        <?php else: ?>
                                                            <?php if ($key === 'log_file'): ?><span class="joup-queue-log-path">
                                                                    <?php if ($this->homeDirectory !== null && ($value === '' || !preg_match('~^(?:/|[A-Za-z]:[\\\\/])~', (string) $value))): ?><code><?php echo esc_html($this->homeDirectory); ?></code><?php endif; ?>
                                                                <?php endif; ?>
                                                                <input type="text" <?php echo $disabled ? 'disabled' : ''; ?> class="regular-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr((string) $value); ?>" aria-describedby="<?php echo esc_attr($id . '-help'); ?>">
                                                                <?php if ($key === 'log_file'): ?>
                                                                    <?php if ($this->logFileWritable !== null): ?>
                                                                        <span class="joup-queue-log-access <?php echo $this->logFileWritable ? 'is-writable' : 'is-unwritable'; ?>" role="img" aria-label="<?php echo esc_attr($this->logFileWritable ? 'Log file is accessible and writable' : 'Log file is not accessible or writable'); ?>" title="<?php echo esc_attr($this->logFileWritable ? 'Log file is accessible and writable' : 'Log file is not accessible or writable'); ?>"><?php echo $this->logFileWritable ? '✓' : '✕'; ?></span>
                                                                        <?php if (!$this->logFileWritable): ?><span class="joup-queue-log-error"><?php echo esc_html($this->logFileError ?? 'The log destination is not accessible or writable.'); ?></span><?php endif; ?>
                                                                    <?php endif; ?>
                                                                </span><?php endif; ?>
                                                        <?php endif; ?>
                                                        <?php if (isset($lockedPath) && $lockedPath): ?><p class="description"><?php echo esc_html('Changing executable paths requires permission to install plugins.'); ?></p><?php endif; ?>
                                                        <?php unset($lockedPath); ?>

                                                        <?php
                                                        if ($key === 'wp_cron_runtime_seconds'):
                                                            $phpReference = $this->phpTimeLimit === null ? 'PHP time limit: Unavailable.' : ($this->phpTimeLimit === 0 ? 'PHP time limit: Unlimited.' : sprintf('PHP time limit: %d seconds.', $this->phpTimeLimit));
                                                            ?>
                                                            <p class="description"><?php echo esc_html($phpReference); ?></p>
                                                        <?php endif; ?>
                                                        <p class="description" id="<?php echo esc_attr($id . '-help'); ?>"><?php $this->renderHelp($field['help']); ?></p>
                                                    </td></tr>
                                            <?php endforeach; ?>
                                        </tbody></table>
                                </section>
                            <?php endforeach; ?>
                            <?php if ($tab === Request::SYSTEM_CRON): ?>
                                <p class="description"><?php echo esc_html('Explicit command-line options override saved defaults.'); ?></p>
                            <?php endif; ?>
                        </div>
                        <p class="submit"><input type="submit" name="submit" id="submit" class="button button-primary" value="<?php echo esc_attr('Save changes'); ?>"></p>
                    </form>
                </div>
                <?php

        } finally {
            Debug::trace('Exiting', __METHOD__);
        }
    }

    /**
     * Escape help text, preserving only explicit strong tags.
     * @param string $message Help message with optional attribute-free strong tags.
     * @return void Outputs help with attribute-free strong tags; all other markup is escaped.
     */
    private function renderHelp(string $message): void {
        foreach (\preg_split('/(<\/?strong>)/', $message, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            if ($part === '<strong>') {
                ?><strong><?php
            } elseif ($part === '</strong>') {
                ?></strong><?php
            } else {
                echo esc_html($part);
            }
        }
    }
}
