<?php
/**
 * Joup Queue
 *
 * Render the shared configuration heading and dispatch its selected tab.
 *
 * File: JobQueueConfigurationRenderer.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render;

use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\License\JobQueueLicenseView;
use JOUP\Queue\Server\Application\Dto\JobQueueLicenseDto;
use JOUP\Queue\Server\Application\Dto\JobQueueStatusDto;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Status\JobQueueStatusView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Log\JobQueueLogView;
use function JOUP\Queue\Shared\Html\esc_html;
use function JOUP\Queue\Shared\Html\esc_attr;

/**
 * Shared page layout; tab-specific views remain independent of WordPress.
 */
final class JobQueueConfigurationRenderer {

    /**
     * @param JobQueueSettingsView $settings Settings form.
     * @param JobQueueStatusView $status Status snapshot renderer.
     * @param JobQueueLicenseView $license License form using adapter-supplied Settings API fields.
     */
    public function __construct(private readonly JobQueueSettingsView $settings, private readonly JobQueueStatusView $status, private readonly JobQueueLicenseView $license = new JobQueueLicenseView()) {
        
    }

    /**
     * @param Request $request Selected tab.
     * @param array<string,mixed> $values Configuration values.
     * @param JobQueueStatusDto|null $snapshot Status snapshot, or null when unavailable.
     * @param array<string,string> $links Adapter-generated tab URLs and AJAX URL/nonce.
     * @param string $error User-facing status loading error, if any.
     * @param array{text:string,message:string}|null $log Recent log snapshot for the Logging tab.
     * @param array{key:string,status:JobQueueLicenseDto}|null $license Stored license and verified state.
     * @return string Complete configuration page, excluding the platform's wrapper.
     */
    public function handleRenderRequest(Request $request, array $values, ?JobQueueStatusDto $snapshot, array $links, string $error = '', ?array $log = null, ?array $license = null): string {
        \ob_start();
        try {
            $this->handleRenderOutput($request, $values, $snapshot, $links, $error, $log, $license);
            return (string) \ob_get_clean();
        } catch (\Throwable $error) {
            \ob_end_clean();
            throw $error;
        }
    }

    /**
     * @param Request $request Selected tab.
     * @param array<string,mixed> $values Configuration values.
     * @param JobQueueStatusDto|null $snapshot Status snapshot, or null when unavailable.
     * @param array<string,string> $links Adapter-generated tab URLs and AJAX URL/nonce.
     * @param string $error User-facing status loading error, if any.
     * @param array{text:string,message:string}|null $log Recent log snapshot for the Logging tab.
     * @param array{key:string,status:JobQueueLicenseDto}|null $license Stored license and verified state.
     * @return void Outputs the configuration page inside the adapter's platform wrapper.
     */
    public function handleRenderOutput(Request $request, array $values, ?JobQueueStatusDto $snapshot, array $links, string $error = '', ?array $log = null, ?array $license = null): void {
        ?>
            <div class="joup-queue-configuration">
                <h1>Joup JobQueue</h1>
                <nav class="nav-tab-wrapper" aria-label="Joup JobQueue">
                    <?php foreach (Request::TABS as $tab => $label): ?>
                        <a class="nav-tab<?php echo $request->tab === $tab ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_attr($links[$tab]); ?>" <?php echo $request->tab === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                    <?php endforeach; ?>
                </nav>
                <?php if ($request->tab === Request::STATUS): ?>
                    <section id="joup-queue-status" data-ajax-url="<?php echo esc_attr($links['ajax']); ?>" data-nonce="<?php echo esc_attr($links['nonce']); ?>" data-action="<?php echo esc_attr(Request::STATUS_ACTION); ?>" data-cron-url="<?php echo esc_attr($links['cronUrl'] ?? ''); ?>" data-cron-enabled="<?php echo!empty($values['wp_cron_enabled']) ? '1' : '0'; ?>">
                        <div class="joup-queue-status-toolbar">
                            <p>Updates every five seconds while this tab is visible. Times use the site timezone.</p>
                            <div><button type="button" class="button" data-refresh>Refresh now</button> <button type="button" class="button" data-pause aria-pressed="false">Pause updates</button></div>
                        </div>
                        <div class="joup-queue-cron-controls">
                            <button type="button" class="button" data-cron-run <?php echo empty($values['wp_cron_enabled']) ? 'disabled' : ''; ?>>Run WP-Cron now</button>
                            <label><input type="checkbox" data-cron-auto <?php echo empty($values['wp_cron_enabled']) ? 'disabled' : ''; ?>> Trigger WP-Cron every 60 seconds</label>
                            <p class="description">WP-Cron must be enabled in Joup JobQueue Settings for this trigger to process queued jobs. Checking this box triggers WP-Cron immediately, then every 60 seconds while this tab is visible.</p>
                            <p data-cron-message role="status" aria-live="polite"></p>
                        </div>
                        <p class="notice notice-error inline" role="alert" data-status-error <?php echo $error === '' ? 'hidden' : ''; ?>><?php echo esc_html($error); ?></p>
                        <div data-status-content><?php $this->status->handleRenderOutput($snapshot); ?></div>
                    </section>
                <?php elseif ($request->tab === Request::LICENSE): ?>
                    <?php $this->license->handleRenderOutput($license['key'] ?? '', $license['status'] ?? new JobQueueLicenseDto(JobQueueLicenseDto::FREE, 'No license is saved.')); ?>
                <?php else: ?>
                    <?php $this->settings->handleRenderOutput($values, $request->tab); ?>
                    <?php if ($request->tab === Request::LOGGING): ?>
                        <?php (new JobQueueLogView())->handleRenderOutput($log, $links); ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php
    }
}
