<?php

/**
 * Joup Queue
 *
 * Connect configuration rendering and validation to the WordPress Settings API.
 *
 * File: WpJobQueueSettingsAdapter.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Settings\Wp;

use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLicenseAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\License\JobQueueLicenseView;
use JOUP\Queue\Server\Infrastructure\Logging\LogReader;
use JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Ajax\Wp\WpJobQueueLogAjax;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLogAction;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Adapter\JobQueueWpCronAdapter;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfiguration;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\JobQueueConfigurationRenderer;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueStatusAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Status\JobQueueStatusView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Ajax\Wp\WpJobQueueStatusAjax;

/**
 * Register and render administrator configuration through WordPress settings transport.
 */
final class WpJobQueueSettingsAdapter extends JobQueueConfiguration {

    public const GROUP = 'joup_queue';
    public const LICENSE_GROUP = 'joup_queue_license';
    private const CAPABILITY = 'manage_options';

    private ?string $pageHook = null;

    /**
     * @param JobQueueSettings $settings Persistent configuration.
     * @param JobQueueStatusAction $status Read-only status action.
     */
    public function __construct(private JobQueueSettings $settings, private readonly JobQueueStatusAction $status) {
        
    }

    /**
     * Register the page, Settings API validation, and post-persistence effects.
     */
    protected function register(): void {
        if (\did_action('admin_menu') > 0) {
            $this->registerAdminPage();
        } else {
            \add_action('admin_menu', [$this, 'registerAdminPage']);
        }
        if (\did_action('admin_init') > 0) {
            $this->registerSettings();
        } else {
            \add_action('admin_init', [$this, 'registerSettings']);
        }
        \add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        (new WpJobQueueStatusAjax($this->status))->register();
        (new WpJobQueueLogAjax(new JobQueueLogAction(LogReader::create())))->register();
        \add_action('update_option_' . JobQueueSettings::OPTION, [$this, 'handleSaved']);
        \add_action('add_option_' . JobQueueSettings::OPTION, [$this, 'handleSaved']);
        \add_action('update_option_' . JobQueueLicense::OPTION, [$this, 'handleLicenseSaved']);
        \add_action('add_option_' . JobQueueLicense::OPTION, [$this, 'handleLicenseSaved']);
    }

    /**
     * Add the administrator-only configuration page under Settings.
     */
    public function registerAdminPage(): void {
        $hook = \add_options_page('Joup JobQueue', 'Joup JobQueue',
                self::CAPABILITY, self::PAGE_SLUG, [$this, 'handleRender']);
        $this->pageHook = \is_string($hook) ? $hook : null;
    }

    /**
     * @param string $hook Current administrator page.
     * @return void Load monitoring scripts only on its Status tab.
     */
    public function enqueueAssets(string $hook): void {
        if ($hook !== $this->pageHook) {
            return;
        }
        \wp_enqueue_style('joup-queue-configuration', \plugins_url('assets/css/configuration.css', JOUP_QUEUE_PLUGIN_FILE), [], JOUP_QUEUE_PLUGIN_VERSION);
        $request = Request::parseRequest(\wp_unslash($_GET));
        if ($request->tab === Request::STATUS) {
            \wp_enqueue_script('joup-queue-status', \plugins_url('assets/js/status.js', JOUP_QUEUE_PLUGIN_FILE), [], JOUP_QUEUE_PLUGIN_VERSION . '-' . (string) \filemtime(\dirname(JOUP_QUEUE_PLUGIN_FILE) . '/assets/js/status.js'), true);
        } elseif ($request->tab === Request::LOGGING) {
            \wp_enqueue_script('joup-queue-log', \plugins_url('assets/js/log.js', JOUP_QUEUE_PLUGIN_FILE), [],
                    JOUP_QUEUE_PLUGIN_VERSION . '-' . (string) \filemtime(\dirname(JOUP_QUEUE_PLUGIN_FILE) . '/assets/js/log.js'), true);
        } elseif (in_array($request->tab, [Request::WP_CRON, Request::SYSTEM_CRON], true)) {
            \wp_enqueue_script('joup-queue-settings', \plugins_url('assets/js/settings.js', JOUP_QUEUE_PLUGIN_FILE), [],
                    JOUP_QUEUE_PLUGIN_VERSION . '-' . (string) \filemtime(\dirname(JOUP_QUEUE_PLUGIN_FILE) . '/assets/js/settings.js'), true);
        }
    }

    /**
     * Register separate queue and license option groups with their validation callbacks.
     */
    public function registerSettings(): void {
        \register_setting(self::GROUP, JobQueueSettings::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this, 'sanitize'],
        ]);
        \register_setting(self::LICENSE_GROUP, JobQueueLicense::OPTION, [
            'type' => 'string',
            'sanitize_callback' => [$this, 'sanitizeLicense'],
        ]);
    }

    /**
     * Validate configuration after options.php has authorized the request and verified its nonce.
     *
     * @param mixed $input Unslashed option value supplied by the Settings API.
     * @return array<string,bool|int|string> Validated settings, or the previous configuration on error.
     */
    public function sanitize(mixed $input): array {
        $this->authorize();
        $previous = $this->settings->get()->toPersistentArray();
        try {
            return $this->settings->sanitize($input);
        } catch (\InvalidArgumentException $error) {
            \add_settings_error(JobQueueSettings::OPTION, 'invalid', $error->getMessage());
            return $previous;
        }
    }

    /**
     * Validate a license only after options.php checks this option group's nonce and capability.
     * WordPress can sanitize a new option twice, including the normalized string on the second pass.
     *
     * @param mixed $input Unslashed form command map or a previously normalized signed token.
     * @return string Verified token or blank removal; invalid replacements preserve the previous license.
     */
    public function sanitizeLicense(mixed $input): string {
        $this->authorize();
        $license = JobQueueLicense::current();
        try {
            if (is_string($input)) {
                return $input === '' ? '' : $license->validate($input);
            }
            return (new JobQueueLicenseAction($license))->handleActionRequest($input);
        } catch (\InvalidArgumentException $error) {
            \add_settings_error(JobQueueLicense::OPTION, 'invalid_license', $error->getMessage());
            return $license->getKey();
        }
    }

    /**
     * @return void Re-read licensing and effective settings after the license option has been saved.
     */
    public function handleLicenseSaved(): void {
        JobQueueLicense::current()->refresh();
        JobQueueServerSettings::configure($this->settings->get());
    }

    /**
     * Refresh runtime settings and cron only after WordPress has persisted the option.
     */
    public function handleSaved(): void {
        $settings = $this->settings->get();
        Debug::setLogFile($settings->getString('log_file') ?: null);
        JobQueueServerSettings::configure($settings);
        $logLevel = $settings->getInt('log_level');
        Debug::setLogLevel(\defined('WP_DEBUG') && WP_DEBUG ? $logLevel : \min($logLevel, Debug::LEVEL_ERROR));
        try {
            if (!JobQueueWpCronAdapter::schedule()) {
                throw new \RuntimeException('Could not update the WordPress schedule.');
            }
        } catch (\Throwable $error) {
            Debug::fatal('Settings saved, but cron scheduling failed: ' . $error->getMessage());
            \add_settings_error(JobQueueSettings::OPTION, 'schedule',
                    'Settings were saved, but the WordPress schedule could not be updated. It will be retried on the next request.');
        }
    }

    /**
     * Render configuration with WordPress-generated Settings API fields and notices.
     */
    public function handleRender(): void {
        $this->authorize();
        $request = Request::parseRequest(\wp_unslash($_GET));
        $links = [
            'ajax' => \admin_url('admin-ajax.php'), 'nonce' => \wp_create_nonce(Request::STATUS_ACTION),
            'logNonce' => \wp_create_nonce(Request::LOG_ACTION),
            'cronUrl' => \site_url('wp-cron.php', 'relative'),
        ];
        foreach (Request::TABS as $tab => $label) {
            $links[$tab] = \admin_url('options-general.php?page=' . self::PAGE_SLUG . '&tab=' . $tab);
        }
        $values = $this->settings->get()->toArray();
        $fields = null;
        $snapshot = null;
        $error = '';
        if ($request->tab === Request::STATUS) {
            try {
                $snapshot = $this->status->handleActionRequest();
            } catch (\Throwable $failure) {
                Debug::fatal('Status loading failed: ' . $failure->getMessage());
                $error = 'Status could not be loaded. Check the log and try again.';
            }
        } else {
            if ($this->settings->getLoadError() !== null) {
                \add_settings_error(JobQueueSettings::OPTION, 'configuration',
                        'Saved configuration needs correction: ' . $this->settings->getLoadError());
            }
            \settings_errors();
            $group = $request->tab === Request::LICENSE ? self::LICENSE_GROUP : self::GROUP;
            $fields = static function () use ($group): void {
                \settings_fields($group);
            };
        }
        $log = null;
        if ($request->tab === Request::LOGGING) {
            \nocache_headers();
            $configured = $values['log_file'];
            $log = (new JobQueueLogAction(LogReader::create()))->handleActionRequest($configured);
        }
        $phpLimit = ini_get('max_execution_time');
        $settingsView = new JobQueueSettingsView(
                \admin_url('options.php'), $fields,
                $phpLimit === false ? null : (int) $phpLimit, Debug::getHomeDirectory(),
                ($values['log_file'] ?? '') === '' ? null : (Debug::getLogFileError() === null && Debug::canWriteLogFile($values['log_file'])),
                Debug::getLogFileError(), JobQueueLicense::allowsMultiProcess()
        );
        $license = null;
        if ($request->tab === Request::LICENSE) {
            $service = JobQueueLicense::current();
            $license = ['key' => $service->getKey(), 'status' => $service->getStatus()];
        }
        $renderer = new JobQueueConfigurationRenderer($settingsView, new JobQueueStatusView(),
                new JobQueueLicenseView(\admin_url('options.php'), $fields));
        // WordPress recommends .wrap for standard admin page spacing.
        ?>
        <div class="wrap"><?php $renderer->handleRenderOutput($request, $values, $snapshot, $links, $error, $log, $license); ?></div>
        <?php
    }

    /**
     * Reject access by users who cannot manage site configuration.
     */
    private function authorize(): void {
        if (!\current_user_can(self::CAPABILITY)) {
            \wp_die(\esc_html('You do not have permission to manage Joup JobQueue settings.'), '', ['response' => 403]);
        }
    }
}
