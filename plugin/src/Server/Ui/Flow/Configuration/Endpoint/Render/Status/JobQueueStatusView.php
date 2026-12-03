<?php
/**
 * Joup Queue
 *
 * Render bounded, escaped job and registration metadata without framework functions.
 *
 * File: JobQueueStatusView.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Status;

use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;
use JOUP\Queue\Shared\JobStatus;
use JOUP\Queue\Server\Application\RunnerStatus;
use function JOUP\Queue\Shared\Html\esc_html;
use function JOUP\Queue\Shared\Html\esc_attr;

/**
 * Shared initial/AJAX status view; all dynamic text and attributes are escaped.
 */
final class JobQueueStatusView {

    /**
     * @param JobQueueStatusDto|null $snapshot Read-only monitoring data, or null when unavailable.
     * @return string Status fragment ready to insert into the configuration view.
     */
    public function handleRenderRequest(?JobQueueStatusDto $snapshot): string {
        \ob_start();
        try {
            $this->handleRenderOutput($snapshot);
            return (string) \ob_get_clean();
        } catch (\Throwable $error) {
            \ob_end_clean();
            throw $error;
        }
    }

    /**
     * @param JobQueueStatusDto|null $snapshot Read-only monitoring data, or null when unavailable.
     * @return void Outputs the status fragment with values escaped at each insertion.
     */
    public function handleRenderOutput(?JobQueueStatusDto $snapshot): void {
        if ($snapshot === null) {
            ?>
            <p>Status is unavailable.</p>
            <?php
            return;
        }
        ?>
            <p class="description">Updated: <?php echo esc_html($snapshot->sampledAt); ?></p>
            <div class="joup-queue-counts">
                <?php foreach (['pending' => 'Pending', 'scheduled' => 'Scheduled', 'running' => 'Running', 'completed' => 'Completed', 'failed' => 'Failed', 'expired' => 'Expired'] as $key => $label): ?>
                    <div><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html((string) ($snapshot->counts[$key] ?? 0)); ?></strong></div>
                <?php endforeach; ?>
            </div>
            <h2>Recent jobs</h2>
            <p class="description">Latest 50 jobs across all queues. Finished jobs remain visible until queue cleanup removes them.</p>
            <div class="joup-queue-table-scroll"><table class="widefat striped joup-queue-jobs">
                    <thead><tr><th scope="col">Job</th><th scope="col">Queue</th><th scope="col">Runner ID</th><th scope="col">Created</th><th scope="col">Status</th><th scope="col">Progress</th><th scope="col">Started</th><th scope="col">Completed</th><th scope="col">Error</th></tr></thead>
                    <tbody>
                        <?php
                        foreach ($snapshot->jobs as $job):
                            [$state, $label] = $this->jobState($job);
                            $total = (int) $job['total_items'];
                            $done = (int) $job['successful_items'] + (int) $job['failed_items'];
                            ?>
                            <tr>
                                <td>#<?php echo esc_html((string) $job['id']); ?></td><td><?php echo esc_html((string) $job['type']); ?></td>
                                <td><?php $this->identifier((string) ($job['runner_id'] ?? '')); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) $job['created_at']); ?></td>
                                <td><span class="joup-queue-state state-<?php echo esc_attr($state); ?>"><?php echo esc_html($label); ?></span>
                                    <?php if ($state === 'scheduled'): ?><small class="joup-queue-date"><?php echo esc_html((string) $job['scheduled_at']); ?></small><?php endif; ?></td>
                                <td><progress max="<?php echo esc_attr((string) \max(1, $total)); ?>" value="<?php echo esc_attr((string) $done); ?>" aria-label="<?php echo esc_attr('Progress for job #' . $job['id']); ?>"></progress>
                                    <span><?php echo esc_html($done . ' / ' . $total); ?></span>
                                    <?php if ((int) $job['failed_items'] > 0): ?><small><?php echo esc_html((string) $job['failed_items']); ?> failed items</small><?php endif; ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) ($job['started_at'] ?? '')); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) ($job['completed_at'] ?? '')); ?></td>
                                <td class="joup-queue-error"><?php $this->errorDetails('job-' . $job['id'], (string) ($job['error_message'] ?? '')); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($snapshot->jobs === []): ?><tr><td colspan="9">No jobs are currently stored.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            <h2>Managers</h2>
            <p class="description">Active managers first, followed by recent finished or failed managers. Up to 100 retained registrations.</p>
            <div class="joup-queue-table-scroll"><table class="widefat striped">
                    <thead><tr><th scope="col">Manager</th><th scope="col">Trigger</th><th scope="col">Mode</th><th scope="col">PID</th><th scope="col">Status</th><th scope="col">Started</th><th scope="col">Finished</th><th scope="col">Last heartbeat</th><th scope="col">Error</th></tr></thead>
                    <tbody>
                        <?php foreach ($snapshot->managers as $manager): ?>
                            <tr><td><?php $this->identifier((string) $manager['id']); ?></td>
                                <td><?php echo esc_html($this->contextLabel($manager)); ?></td>
                                <td><?php echo esc_html($this->modeLabel($manager)); ?></td>
                                <td><?php echo esc_html($this->pidLabel($manager)); ?></td>
                                <td><?php echo esc_html($this->registrationStatus($manager)); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) $manager['created_at']); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) ($manager['completed_at'] ?? '')); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) $manager['heartbeat_at']); ?></td>
                                <td class="joup-queue-error"><?php $this->errorDetails('manager-' . $manager['id'], (string) ($manager['error_message'] ?? '')); ?></td></tr>
                        <?php endforeach; ?>
                            <?php if ($snapshot->managers === []): ?><tr><td colspan="9">No managers are registered.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            <h2>Runners</h2>
            <p class="description">Active runners first, followed by recent finished or failed runners. Up to 100 retained registrations.</p>
            <div class="joup-queue-table-scroll"><table class="widefat striped">
                    <thead><tr><th scope="col">Runner</th><th scope="col">Manager</th><th scope="col">Trigger</th><th scope="col">Mode</th><th scope="col">Queue</th><th scope="col">PID</th><th scope="col">Status</th><th scope="col">State</th><th scope="col">Started</th><th scope="col">Finished</th><th scope="col">Last heartbeat</th><th scope="col">Error</th></tr></thead>
                    <tbody>
                        <?php foreach ($snapshot->runners as $runner): ?>
                            <tr><td><?php $this->identifier((string) $runner['id']); ?></td><td><?php $this->identifier((string) $runner['manager_id']); ?></td>
                                <td><?php echo esc_html($this->contextLabel($runner)); ?></td>
                                <td><?php echo esc_html($this->modeLabel($runner)); ?></td>
                                <td><?php echo esc_html((string) $runner['queue_name']); ?></td><td><?php echo esc_html($this->pidLabel($runner)); ?></td>
                                <td><?php echo esc_html($this->registrationStatus($runner)); ?></td>
                                <td><?php
                                    echo esc_html(match ($runner['runner_state']) {
                                        RunnerStatus::PENDING_STARTUP => 'Starting', RunnerStatus::WAITING_FOR_JOB => 'Waiting for job',
                                        RunnerStatus::PROCESSING_JOB => 'Processing job', RunnerStatus::SHUTTING_DOWN => 'Shutting down', default => 'Unknown',
                                    });
                                    ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) ($runner['started_at'] ?? '')); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) ($runner['completed_at'] ?? '')); ?></td>
                                <td class="joup-queue-date"><?php echo esc_html((string) $runner['heartbeat_at']); ?></td>
                                <td class="joup-queue-error"><?php $this->errorDetails('runner-' . $runner['id'], (string) ($runner['error_message'] ?? '')); ?></td></tr>
                        <?php endforeach; ?>
                            <?php if ($snapshot->runners === []): ?><tr><td colspan="12">No runners are registered.</td></tr><?php endif; ?>
                    </tbody>
                </table></div>
            <?php
    }

    /**
     * @param array<string,mixed> $row Retained execution metadata.
     * @return string Trigger label.
     */
    private function contextLabel(array $row): string {
        return ($row['execution_context'] ?? 'system_cron') === 'wp_cron' ? 'WP-Cron' : 'System Cron';
    }

    /**
     * @param array<string,mixed> $row Retained execution metadata.
     * @return string Execution mode label.
     */
    private function modeLabel(array $row): string {
        return ($row['execution_mode'] ?? 'multi_process') === 'single_process' ? 'Single-process' : 'Multi-process';
    }

    /**
     * @param array<string,mixed> $row Retained execution metadata.
     * @return string Native child PID or inline context.
     */
    private function pidLabel(array $row): string {
        if (($row['execution_mode'] ?? 'multi_process') === 'single_process') {
            return $this->contextLabel($row) === 'WP-Cron' ? 'WP-Cron' : 'Single-process';
        }
        return (string) ($row['process_pid'] ?? '');
    }

    /**
     * @param array<string,mixed> $row Retained execution metadata.
     * @return string Terminal status takes precedence over heartbeat age.
     */
    private function registrationStatus(array $row): string {
        return match ($row['status'] ?? 'active') {
            'finished' => 'Finished', 'failed' => 'Failed',
            default => !empty($row['is_stale']) ? 'Stale' : 'Active',
        };
    }

    /**
     * @param array<string,mixed> $job Job metadata.
     * @return array{string,string} Safe CSS state and label.
     */
    private function jobState(array $job): array {
        return match (JobStatus::tryFrom((int) $job['status'])) {
            JobStatus::PENDING => (int) $job['is_scheduled'] === 1 ? ['scheduled', 'Scheduled'] : ['pending', 'Pending'],
            JobStatus::IN_PROGRESS => ['running', 'Running'], JobStatus::COMPLETED => ['completed', 'Completed'],
            JobStatus::FAILED => ['failed', 'Failed'], JobStatus::EXPIRED => ['expired', 'Expired'], default => ['unknown', 'Unknown'],
        };
    }

    /**
     * @param string $id Full opaque identifier.
     * @return void Outputs an escaped short identifier with the full value on hover.
     */
    private function identifier(string $id): void {
        if ($id === '') {
            return;
        }
        ?>
        <abbr title="<?php echo esc_attr($id); ?>"><?php echo esc_html(\substr($id, 0, 8)); ?></abbr>
        <?php
    }

    /**
     * @param string $id Stable details element ID.
     * @param string $message Bounded diagnostic text.
     * @return void Outputs an escaped error disclosure when a message exists.
     */
    private function errorDetails(string $id, string $message): void {
        if ($message === '') {
            return;
        }
        ?>
        <details id="<?php echo esc_attr($id); ?>"><summary><?php echo esc_html(\mb_substr($message, 0, 80)); ?></summary><pre><?php echo esc_html($message); ?></pre></details>
        <?php
    }
}
