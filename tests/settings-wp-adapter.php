<?php

/**
 * Joup Queue
 *
 * Exercise Settings API registration, validation, rendering and post-save effects.
 *
 * File: settings-wp-adapter.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// php tests/settings-wp-adapter.php debug|production
require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfiguration;
use JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Settings\Wp\WpJobQueueSettingsAdapter;
use JOUP\Queue\Shared\Debug;

/**
 * Assert a configuration integration result.
 */
function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['options'][$key] ?? $default; }
function update_option(string $key, mixed $value, bool $autoload = false): bool { $GLOBALS['writes']++; $GLOBALS['options'][$key] = $value; return true; }
function current_user_can(string $capability): bool { return $GLOBALS['capabilities'][$capability] ?? false; }
function admin_url(string $path): string { return 'https://fixture.invalid/admin/' . $path; }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function wp_enqueue_style($handle, $url, $dependencies, $version): void { $GLOBALS['styles'][] = $handle; }
function wp_enqueue_script($handle, $url, $dependencies, $version, $footer): void { $GLOBALS['scripts'][] = $handle; }
function plugins_url($path, $file): string { return 'https://fixture.invalid/plugins/jobqueue/' . $path; }
function site_url(string $path, string $scheme = ''): string { return '/' . $path; }
function wp_create_nonce(string $action): string { return 'status-nonce'; }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function wp_die(string $message, string $title, array $args): never { throw new RuntimeException('HTTP ' . $args['response'] . ': ' . $message); }
function wp_get_scheduled_event(string $hook): false { return false; }
function wp_schedule_event($time, $schedule, $hook, $args = [], $wpError = false): bool { $GLOBALS['scheduled']++; $GLOBALS['event_exists'] = true; return true; }
function wp_next_scheduled(string $hook): int|false { return !empty($GLOBALS['event_exists']) ? 123 : false; }
function wp_clear_scheduled_hook($hook, $args = [], $wpError = false): int { $GLOBALS['cleared']++; $GLOBALS['event_exists'] = false; return 1; }
function is_wp_error(mixed $value): bool { return false; }
function did_action(string $hook): int { return $GLOBALS['actions_done'][$hook] ?? 0; }
function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void { $GLOBALS['hooks'][$hook][] = $callback; }
function register_setting(string $group, string $name, array $args): void {
    $GLOBALS[$name === JobQueueSettings::OPTION ? 'registered' : 'registered_license'] = [$group, $name, $args];
}
function add_options_page($title, $label, $capability, $slug, $callback): string { $GLOBALS['page'] = [$capability, $slug, $callback]; return 'settings_page_' . $slug; }
function add_settings_error(string $setting, string $code, string $message): void { $GLOBALS['errors'][] = [$setting, $code, $message]; }
function settings_errors(): void { echo '<div class="notice">Settings API notices</div>'; }
function settings_fields(string $group): void {
    if (!in_array($group, [WpJobQueueSettingsAdapter::GROUP, WpJobQueueSettingsAdapter::LICENSE_GROUP], true)) { throw new LogicException('Unexpected option group'); }
    echo '<input type="hidden" name="option_page" value="' . $group . '">'
        . '<input type="hidden" name="action" value="update">'
        . '<input type="hidden" id="_wpnonce" name="_wpnonce" value="settings-api-nonce">';
}

/**
 * Expect authorization to stop processing without changing storage.
 */
function rejected(callable $callback, string $message): void {
    $writes = $GLOBALS['writes'];
    try {
        $callback();
        throw new LogicException('Forbidden operation was accepted.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'HTTP 403:') || $GLOBALS['writes'] !== $writes) { throw $error; }
    }
    check(true, $message);
}

define('JOUP_QUEUE_PLATFORM', 'wp');
define('JOUP_QUEUE_PLUGIN_FILE', dirname(__DIR__) . '/plugin/joup-job-queue.php');
define('JOUP_QUEUE_PLUGIN_VERSION', 'test');
$_GET = ['tab' => 'settings'];
define('WP_DEBUG', ($argv[1] ?? 'production') === 'debug');
$GLOBALS['options'] = [JobQueueSettings::OPTION => Settings::fromArray(['wp_cron_enabled' => false])->toPersistentArray()];
$GLOBALS['writes'] = $GLOBALS['scheduled'] = $GLOBALS['cleared'] = 0;
$GLOBALS['errors'] = $GLOBALS['hooks'] = [];
$GLOBALS['capabilities'] = ['manage_options' => true, 'install_plugins' => true];
$adapter = JobQueueConfiguration::create(new JobQueueSettings());
check($adapter instanceof WpJobQueueSettingsAdapter
        && isset($GLOBALS['hooks']['admin_menu'], $GLOBALS['hooks']['admin_init']), 'Configuration factory selects and registers the WordPress adapter');
($GLOBALS['hooks']['admin_menu'][0])();
($GLOBALS['hooks']['admin_init'][0])();
check($GLOBALS['page'][0] === 'manage_options' && $GLOBALS['page'][1] === JobQueueConfiguration::PAGE_SLUG
        && $GLOBALS['registered'][0] === WpJobQueueSettingsAdapter::GROUP
        && $GLOBALS['registered'][1] === JobQueueSettings::OPTION, 'Settings API registers the existing option and administrator-only page');
$GLOBALS['scripts'] = $GLOBALS['styles'] = [];
$adapter->enqueueAssets('settings_page_' . JobQueueConfiguration::PAGE_SLUG);
check($GLOBALS['scripts'] === [] && $GLOBALS['styles'] === ['joup-queue-configuration'], 'Settings tab loads page styling without starting monitoring');
$_GET = ['tab' => 'status'];
$adapter->enqueueAssets('settings_page_' . JobQueueConfiguration::PAGE_SLUG);
check($GLOBALS['scripts'] === ['joup-queue-status'], 'Status tab enqueues the polling script before rendering');
$_GET = ['tab' => 'wp_cron'];
$GLOBALS['scripts'] = [];
$adapter->enqueueAssets('settings_page_' . JobQueueConfiguration::PAGE_SLUG);
check($GLOBALS['scripts'] === ['joup-queue-settings'], 'Cron settings load mode controls without monitoring');
$_GET = ['tab' => 'settings'];
$sanitize = $GLOBALS['registered'][2]['sanitize_callback'];
$previous = $GLOBALS['options'];
$valid = $sanitize(['log_level' => '4', 'wp_cron_enabled' => '0']);
check($valid['log_level'] === 4 && $GLOBALS['writes'] === 0 && $GLOBALS['options'] === $previous,
        'Sanitization validates without saving, logging-policy changes or cron side effects');
$GLOBALS['options'][JobQueueSettings::OPTION] = $valid;
($GLOBALS['hooks']['update_option_' . JobQueueSettings::OPTION][0])();
check((new ReflectionProperty(Debug::class, 'logLevel'))->getValue() === (WP_DEBUG ? 4 : 1)
        && Settings::current()->getInt('log_level') === 4, 'Post-save hook refreshes runtime settings and effective logging policy');
Debug::setLogLevel(0);
$previous = $GLOBALS['options'];
$invalid = $sanitize(['runtime_seconds' => 0]);
check($invalid === $previous[JobQueueSettings::OPTION] && $GLOBALS['errors'] !== [] && $GLOBALS['writes'] === 0,
        'Invalid settings retain the complete previous configuration and add Settings API errors');
$invalid = $sanitize(['wp_cron_enabled' => true]);
check($invalid['wp_cron_enabled'] === true, 'Inline WP-Cron can be enabled without CLI paths');
$valid = $sanitize(['wp_cron_enabled' => true]);
$GLOBALS['options'][JobQueueSettings::OPTION] = $valid;
($GLOBALS['hooks']['add_option_' . JobQueueSettings::OPTION][0])();
check($GLOBALS['scheduled'] === 1 && Settings::current()->getBool('wp_cron_enabled'), 'First option creation applies WP-Cron only after persistence');
Debug::setLogLevel(0);
$valid = $sanitize(['wp_cron_enabled' => false]);
$GLOBALS['options'][JobQueueSettings::OPTION] = $valid;
$GLOBALS['cleared'] = 0;
($GLOBALS['hooks']['update_option_' . JobQueueSettings::OPTION][0])();
check($GLOBALS['cleared'] === 1 && !Settings::current()->getBool('wp_cron_enabled'), 'Disabling WP-Cron clears the old event after persistence');
Debug::setLogLevel(0);
ob_start();
$adapter->handleRender();
$html = ob_get_clean();
check(str_contains($html, 'action="https://fixture.invalid/admin/options.php"')
        && str_contains($html, 'name="_wpnonce" value="settings-api-nonce"')
        && str_contains($html, 'name="amsas_jobqueue_settings[retry_limit]"')
        && !str_contains($html, 'queue_settings_nonce') && $GLOBALS['writes'] === 0,
        'Renderer submits to options.php with Settings API nonce fields and the registered option name');
foreach (['wp_cron', 'system_cron'] as $tab) {
    $_GET = ['tab' => $tab];
    ob_start(); $adapter->handleRender(); $tabHtml = ob_get_clean();
    $document = new DOMDocument(); $document->loadHTML($tabHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    check($xpath->query('//form')->length === 1 && $xpath->query('//*[@id="_wpnonce"]')->length === 1
        && $xpath->query('//form//input[@type="radio" and @name="amsas_jobqueue_settings[' . $tab . '_execution_mode]"]')->length === ($tab === 'wp_cron' ? 2 : 3),
        'Three-state mode group shares the authorized Settings API form: ' . $tab);
}
$GLOBALS['capabilities']['install_plugins'] = false;
check($sanitize(['log_level' => 2])['log_level'] === 2, 'Restricted administrators can update non-executable settings');
$GLOBALS['capabilities']['manage_options'] = false;
rejected(fn() => $sanitize(['log_level' => 2]), 'Unauthorized users cannot validate settings');
rejected(fn() => $adapter->handleRender(), 'Unauthorized users cannot view configuration');
Debug::setLogLevel(0);

// Render plain English help without a translation map or callback.
$plainView = new \JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView();
foreach (['wp_cron', 'system_cron', 'settings'] as $tab) {
    $html = $plainView->handleRenderRequest([], $tab);
    check(str_contains($html, $tab === 'settings' ? 'History Retention (hours)' : 'Configure how queued jobs are processed.'), 'Settings renders English without translation functions: ' . $tab);
    if ($tab === 'wp_cron') {
        check(str_contains($html, '<strong>Runtime Buffer (seconds)</strong>'), 'English help preserves explicit control-name emphasis');
    }
}

function nocache_headers(): void { $GLOBALS['no_cache'] = true; }
$GLOBALS['capabilities']['manage_options'] = true;
$_GET = ['tab' => 'logging', 'log_file' => '/arbitrary-request-path'];
ob_start();
$adapter->handleRender();
$debugHtml = ob_get_clean();
check(!empty($GLOBALS['no_cache']) && str_contains($debugHtml, 'joup-queue-log-viewer')
    && str_contains($debugHtml, 'name="amsas_jobqueue_settings[log_file]"')
    && !str_contains($debugHtml, '/arbitrary-request-path'), 'Authorized Logging rendering uses saved configuration, disables caching and ignores request file paths');

$GLOBALS['scripts'] = [];
$_GET = ['tab' => 'logging'];
$adapter->enqueueAssets('settings_page_' . JobQueueConfiguration::PAGE_SLUG);
check($GLOBALS['scripts'] === ['joup-queue-log'], 'Logging loads only its own automatic-refresh script');

// Licensing uses its own Settings API group; it cannot overwrite queue configuration.
require_once __DIR__ . '/fixtures/license.php';
$licenseService = new \JOUP\Queue\Server\Application\JobQueueLicense(
        \JOUP\Queue\Server\Infrastructure\Persistence\Options\Options::create(), ClientTestLicense::verifier());
\JOUP\Queue\Server\Application\JobQueueLicense::configure($licenseService);
$licenseOption = \JOUP\Queue\Server\Application\JobQueueLicense::OPTION;
check($GLOBALS['registered_license'][0] === WpJobQueueSettingsAdapter::LICENSE_GROUP
    && $GLOBALS['registered_license'][1] === $licenseOption, 'License uses a separate registered option group');
$licenseSanitize = $GLOBALS['registered_license'][2]['sanitize_callback'];
$licenseKey = ClientTestLicense::token(['customer' => '<script>customer</script>']);
$queueBefore = $GLOBALS['options'][JobQueueSettings::OPTION];
$normalized = $licenseSanitize(['command' => 'save', 'key' => chunk_split($licenseKey, 72)]);
check($normalized === $licenseKey && $licenseSanitize($normalized) === $licenseKey,
    'Settings API initial and repeated sanitization preserve an authentic normalized license');
$GLOBALS['options'][$licenseOption] = $normalized;
($GLOBALS['hooks']['add_option_' . $licenseOption][0])();
check(\JOUP\Queue\Server\Application\JobQueueLicense::allowsMultiProcess(), 'Post-save license hook refreshes entitlement');
$previousErrors = count($GLOBALS['errors']);
check($licenseSanitize(['command' => 'save', 'key' => 'forged']) === $licenseKey
    && count($GLOBALS['errors']) === $previousErrors + 1, 'Invalid replacement preserves the saved license and adds a Settings API error');
$_GET = ['tab' => 'license'];
$GLOBALS['scripts'] = [];
$adapter->enqueueAssets('settings_page_' . JobQueueConfiguration::PAGE_SLUG);
ob_start();
$adapter->handleRender();
$licenseHtml = ob_get_clean();
$document = new DOMDocument();
$document->loadHTML($licenseHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
check($xpath->query('//form')->length === 1
    && $xpath->query('//input[@name="option_page" and @value="joup_queue_license"]')->length === 1
    && $xpath->query('//*[@id="_wpnonce"]')->length === 1
    && $xpath->query('//textarea[@name="joup_queue_license[key]"]')->length === 1
    && $xpath->query('//button[@name="joup_queue_license[command]"]')->length === 2
    && $GLOBALS['scripts'] === [], 'License tab has one authorized Settings API form with save/remove commands and no polling');
check(!str_contains($licenseHtml, '<script>customer</script>') && str_contains($licenseHtml, '&lt;script&gt;customer&lt;/script&gt;'),
    'Verified customer labels are still escaped');
$GLOBALS['options'][JobQueueSettings::OPTION]['system_cron_multi_process'] = true;
$GLOBALS['options'][$licenseOption] = $licenseSanitize(['command' => 'remove', 'key' => $licenseKey]);
($GLOBALS['hooks']['update_option_' . $licenseOption][0])();
check(!\JOUP\Queue\Server\Application\JobQueueLicense::allowsMultiProcess()
    && !Settings::current()->getBool('system_cron_multi_process')
    && $GLOBALS['options'][JobQueueSettings::OPTION]['system_cron_multi_process'] === true,
    'Removal refreshes effective Single-Process settings without deleting the saved Pro mode');
$GLOBALS['options'][$licenseOption] = $licenseSanitize(['command' => 'save', 'key' => ClientTestLicense::token(['expires' => '20000101'])]);
$adapter->handleLicenseSaved();
ob_start();
$adapter->handleRender();
$expiredHtml = ob_get_clean();
check(str_contains($expiredHtml, 'Expired') && str_contains($expiredHtml, '2000-01-01')
    && !\JOUP\Queue\Server\Application\JobQueueLicense::allowsMultiProcess(), 'Authentic expired licenses show their expiry without enabling Pro');
$GLOBALS['options'][$licenseOption] = '</textarea><script>invalid</script>';
$adapter->handleLicenseSaved();
ob_start();
$adapter->handleRender();
$invalidHtml = ob_get_clean();
check(str_contains($invalidHtml, 'Invalid') && !str_contains($invalidHtml, '<script>invalid</script>'),
    'Invalid stored licensing renders safely without enabling Pro');
$GLOBALS['capabilities']['manage_options'] = false;
rejected(fn() => $licenseSanitize(['command' => 'remove']), 'Unauthorized users cannot change licenses');
rejected(fn() => $adapter->handleRender(), 'Unauthorized users cannot view the License tab');
$GLOBALS['capabilities']['manage_options'] = true;
$GLOBALS['options'][JobQueueSettings::OPTION] = $queueBefore;
