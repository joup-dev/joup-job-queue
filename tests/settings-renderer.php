<?php

/**
 * Joup Queue
 *
 * In-memory options implementation selected by the normal options factory.
 *
 * File: settings-renderer.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// Run without WordPress or WordPress function stubs.
require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require_once __DIR__ . '/fixtures/license.php';
\JOUP\Queue\Server\Application\JobQueueLicense::configure(ClientTestLicense::service());

use JOUP\Queue\Server\Infrastructure\Persistence\Options\Options;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings as Settings;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Support\WpEnvironment;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView;
use JOUP\Queue\Shared\Debug;

function check(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
    echo 'PASS: ' . $message . PHP_EOL;
}
function document(string $html): DOMXPath {
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
}

check(!function_exists('esc_html') && !function_exists('wp_nonce_field') && !defined('WP_DEBUG'), 'Renderer test runs without WordPress');
$view = new JobQueueSettingsView(proEnabled: true);
$general = document($view->handleRenderRequest([]));
$wp = document($view->handleRenderRequest([], 'wp_cron'));
$system = document($view->handleRenderRequest([], 'system_cron'));
check($wp->query('//input[@id="jobqueue-wp_cron_runtime_seconds"]')->length === 1
        && $wp->query('//input[@id="jobqueue-runtime_seconds"]')->length === 0
        && $system->query('//input[@id="jobqueue-runtime_seconds"]')->length === 1
        && $system->query('//input[@id="jobqueue-wp_cron_runtime_seconds"]')->length === 0
        && $general->query('//select[@id="jobqueue-log_level"]')->length === 0,
        'Cron tabs display their own runtime settings and shared settings remain separate');
check($wp->query('//input[@type="radio" and @checked and @value="disabled"]')->length === 1
        && $system->query('//input[@type="radio" and @checked and @value="single_process"]')->length === 1
        && $wp->query('//input[@type="radio"]')->length === 2 && $system->query('//input[@type="radio"]')->length === 3,
        'Cron tabs each have one three-state mode group reflecting saved/default configuration');
$payload = '\"><script>alert(1)</script>&\'';
$values = Settings::defaults();
$values['log_file'] = $payload;
$values['log_level'] = 3; $values['wp_cron_enabled'] = true;
$renderer = new JobQueueSettingsView('/settings?x=1&y=2', static function (): void { ?><input type="hidden" name="csrf" value="trusted-token"><?php }, proEnabled: true);
$xpath = document($renderer->handleRenderRequest($values, 'system_cron'));
check($xpath->query('//script')->length === 0
        && $xpath->query('//input[@id="jobqueue-queue_name"]')->length === 0
        && document($renderer->handleRenderRequest($values, 'logging'))->query('//input[@id="jobqueue-log_file"]')->item(0)->getAttribute('value') === $payload
        && $xpath->query('//input[@name="csrf"]')->item(0)->getAttribute('value') === 'trusted-token',
        'Submitted values are escaped and trusted Settings API fields remain intact');
check($xpath->query('//form')->length === 1 && $xpath->query('//form')->item(0)->getAttribute('action') === '/settings?x=1&y=2'
        && $xpath->query('//input[@name="submit"]')->length === 1
        && $xpath->query('//input[@id="jobqueue-php_binary"]')->length === 0,
        'System Cron retains its form destination without executable path fields');
$wp = document($renderer->handleRenderRequest($values, 'wp_cron'));
check($wp->query('//fieldset[contains(@class,"jobqueue-execution-mode")]/following::input[@id="jobqueue-wp_cron_runtime_seconds"]')->length === 1
        && $wp->query('//input[@id="jobqueue-wp_cron_enabled"]')->length === 0,
        'Mode radios precede settings and replace separate enable controls');
foreach ([$wp, $system] as $cronView) {
    $headings = [];
    foreach ($cronView->query('//section[@data-settings-section]/h2') as $summary) { $headings[] = $summary->textContent; }
    check($headings === ($cronView === $wp ? ['Manager Settings', 'Health Settings'] : ['Manager Settings', 'Runner Settings', 'Health Settings']),
        'Cron tabs use the same plain section order');
    check($cronView->query('//tr[@data-execution-mode="multi_process"]//input[not(@disabled)]')->length === 0
        && $cronView->query('//input[@type="radio" and @checked]')->length === 1,
        'Inactive multi-process settings are disabled while mode radios remain available');
    check($cronView->query('//section[@data-settings-section="Health Settings"]//label')->length === 2
        && $cronView->query('//section[@data-settings-section="Health Settings"]//label')->item(0)->textContent === 'Heartbeat Interval (seconds)'
        && $cronView->query('//section[@data-settings-section="Health Settings"]//label')->item(1)->textContent === 'Inactivity Timeout (seconds)'
        && $cronView->query('//section[@data-settings-section="Runner Settings"]//label[contains(., "Heartbeat") or contains(., "timeout")]')->length === 0,
        'Heartbeat and inactivity timeout belong only to Health settings');
}
$general = document($renderer->handleRenderRequest($values, 'logging'));
check($general->query('//select[@id="jobqueue-log_level"]/option[@selected]')->item(0)->getAttribute('value') === '3'
        && $general->query('//button')->length === 0,
        'Shared Settings retains the logging selection without a trigger toggle');
$level = ob_get_level();
try {
    $badValue = new class {
        public function __toString(): string { throw new RuntimeException('Render failed'); }
    };
    (new JobQueueSettingsView())->handleRenderRequest(['log_level' => $badValue], 'logging');
    throw new LogicException('Expected rendering failure.');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Render failed' && ob_get_level() === $level, 'Rendering failures restore the output buffer and propagate');
}
/**
 * In-memory options implementation selected by the normal options factory.
 */
final class RendererTestOptions extends Options {
    public static array $values = [];
    public function get(string $name, mixed $default = null): mixed { return self::$values[$name] ?? $default; }
    public function set(string $name, mixed $value): bool { self::$values[$name] = $value; return true; }
    public function delete(string $name): bool { unset(self::$values[$name]); return true; }
}
define('JOUP_QUEUE_OPTIONS_IMPLEMENTATION', RendererTestOptions::class);
$settings = new JobQueueSettings();
$beforeTabs = $settings->get()->toPersistentArray();
$partialTab = $settings->sanitize(['wp_cron_enabled' => true, 'wp_cron_runtime_seconds' => 17]);
check($partialTab['wp_cron_enabled'] && $partialTab['wp_cron_runtime_seconds'] === 17
        && $partialTab['runtime_seconds'] === $beforeTabs['runtime_seconds'] && $partialTab['log_level'] === $beforeTabs['log_level']
        && $partialTab['history_retention_hours'] === $beforeTabs['history_retention_hours'],
        'Saving a cron tab preserves other trigger and shared settings');
$toggleOnly = $settings->sanitize(['system_cron_enabled' => false]);
check(!$toggleOnly['system_cron_enabled'] && $toggleOnly['runtime_seconds'] === $beforeTabs['runtime_seconds']
        && $toggleOnly['wp_cron_enabled'] === $beforeTabs['wp_cron_enabled'],
        'An enable/disable request updates only its switch');

$seconds = $settings->sanitize(['poll_interval_seconds' => '5',
    'history_retention_hours' => '24', 'default_job_expiration_hours' => '1']);
check($seconds['poll_interval_ms'] === 5000
    && $seconds['history_retention_hours'] === 24 && $seconds['default_job_expiration_hours'] === 1,
    'Polling seconds convert to milliseconds and history retention stays in hours');
$renderedSeconds = document($view->handleRenderRequest($seconds, 'system_cron'));
check($renderedSeconds->query('//input[@id="jobqueue-poll_interval_seconds"]')->item(0)->getAttribute('value') === '5',
    'Existing millisecond values render in seconds without changing their meaning');
foreach (['bad', [], '-1', '0.0001', '61'] as $invalidSeconds) {
    try {
        $settings->sanitize(['poll_interval_seconds' => $invalidSeconds]);
        throw new LogicException('Invalid seconds accepted');
    } catch (InvalidArgumentException) {
        check(true, 'Malformed, out-of-range or overprecise seconds are rejected');
    }
}


Debug::setLogLevel(Debug::LEVEL_WARN);
$settings->save(Settings::fromArray($settings->sanitize(['log_level' => 4])));
check($settings->get()->getInt('log_level') === 4
        && (new ReflectionProperty(Debug::class, 'logLevel'))->getValue() === Debug::LEVEL_WARN,
        'Application settings persist through the options factory without WordPress logging policy');
$validated = $settings->sanitize(['wp_cron_enabled' => true]);
check($validated['wp_cron_enabled'] === true, 'WP-Cron needs no executable paths');
Debug::setLogLevel(0);
$wpdb = new class {
    public int $queries = 0;
    public function get_var(string $query): string { $this->queries++; return 'fixture-db'; }
};
Debug::dumpEnv();
check($wpdb->queries === 0, 'Shared diagnostics do not inspect the WordPress database');
check(WpEnvironment::dbInfo()['db_server'] === 'fixture-db' && $wpdb->queries === 1, 'Explicit WP diagnostics retain database inspection');

$generalUnits = document($view->handleRenderRequest($seconds));
check($generalUnits->query('//input[@id="jobqueue-history_retention_hours"]')->item(0)->getAttribute('value') === '24'
    && $generalUnits->query('//input[@id="jobqueue-default_job_expiration_hours"]')->item(0)->getAttribute('value') === '1',
    'History retention and Job expiry both display hours');

foreach (['system_cron'] as $tab) {
    $modeValues = Settings::defaults();
    $modeValues[$tab . '_enabled'] = true;
    $modeValues[$tab . '_multi_process'] = true;
    $modeView = document($view->handleRenderRequest($modeValues, $tab));
    check($modeView->query('//tr[@data-execution-mode="multi_process"]//input[@disabled]')->length === 0,
        'Multi-process fields are enabled when their mode is saved: ' . $tab);
    $runnerLabels = [];
    foreach ($modeView->query('//section[@data-settings-section="Runner Settings"]//label') as $label) {
        $runnerLabels[] = $label->textContent;
    }
    check($runnerLabels === ['Runners per Queue', 'Polling Interval (seconds)', 'Termination Grace Period (seconds)'],
        'Runner execution controls share the same section and order: ' . $tab);
    $pollId = 'jobqueue-' . ($tab === 'wp_cron' ? 'wp_cron_' : '') . 'poll_interval_seconds';
    check($modeView->query('//section[@data-settings-section="Runner Settings"]//input[@id="' . $pollId . '" and not(@disabled)]')->length === 1,
        'Polling Interval appears once under Runner Options and is enabled in multi-process mode: ' . $tab);
    $modeValues[$tab . '_multi_process'] = false;
    $disabledView = document($view->handleRenderRequest($modeValues, $tab));
    check($disabledView->query('//section[@data-settings-section="Runner Settings"]//tr[@data-execution-mode="multi_process"]//input[@disabled]')->length === ($tab === 'wp_cron' ? 3 : 2),
        'Runner multi-process controls remain disabled in single-process mode: ' . $tab);
    $pollControl = $disabledView->query('//input[@id="' . $pollId . '"]');
    check($pollControl->length === 1 && $pollControl->item(0)->hasAttribute('disabled') === ($tab === 'wp_cron'),
        'Single-process polling is disabled only for WP-Cron: ' . $tab);
    check($disabledView->query('//section[@data-settings-section="Health Settings"]//input[@disabled]')->length === 0
        && $disabledView->query('//section[@data-settings-section="Manager Settings"]//tr[not(@data-execution-mode)]//input[@disabled]')->length === 0,
        'Health and manager settings remain available in single-process mode: ' . $tab);
}
$settings->save(Settings::fromArray(['processes' => 4, 'system_cron_multi_process_runtime_seconds' => 123]));
$preserved = $settings->sanitize(['system_cron_multi_process' => '0', 'runtime_seconds' => '600']);
check($preserved['processes'] === 4 && $preserved['system_cron_multi_process_runtime_seconds'] === 123,
    'Saving single-process mode preserves omitted disabled multi-process values');

$previousLimit = ini_get('max_execution_time');
$previousOptions = RendererTestOptions::$values;
try {
    ini_set('max_execution_time', '30');
    RendererTestOptions::$values = [];
    check($settings->get()->getInt('wp_cron_runtime_seconds') === 30
        && $settings->get()->getInt('wp_cron_runtime_buffer_seconds') === 5,
        'Detected PHP limit supplies Runtime before subtracting the buffer');
    RendererTestOptions::$values[JobQueueSettings::OPTION] = ['wp_cron_runtime_buffer_seconds' => 10];
    check($settings->get()->getInt('wp_cron_runtime_seconds') === 30,
        'Changing the buffer does not subtract it from the displayed Runtime');
    RendererTestOptions::$values[JobQueueSettings::OPTION]['wp_cron_runtime_buffer_seconds'] = 2;
    RendererTestOptions::$values[JobQueueSettings::OPTION]['wp_cron_runtime_seconds'] = 7;
    check($settings->get()->getInt('wp_cron_runtime_seconds') === 7, 'A saved shorter runtime is preserved');
    RendererTestOptions::$values[JobQueueSettings::OPTION]['wp_cron_runtime_seconds'] = 99;
    $effective = $settings->get()->toArray();
    $effectiveView = document($view->handleRenderRequest($effective, 'wp_cron'));
    check($effectiveView->query('//input[@id="jobqueue-wp_cron_runtime_seconds"]')->item(0)->getAttribute('value') === '99'
        && $effectiveView->query('//input[@id="jobqueue-wp_cron_runtime_buffer_seconds"]')->item(0)->getAttribute('value') === '2',
        'User Runtime above the PHP reference is preserved without a cap');
    ini_set('max_execution_time', '0');
    RendererTestOptions::$values = [];
    check($settings->get()->getInt('wp_cron_runtime_seconds') === 20, 'Unlimited PHP retains the 20-second fallback');
} finally {
    ini_set('max_execution_time', $previousLimit);
    RendererTestOptions::$values = $previousOptions;
}

foreach ([30 => 'PHP time limit: 30 seconds.', 0 => 'PHP time limit: Unlimited.'] as $limit => $reference) {
    $referenceView = new JobQueueSettingsView(phpTimeLimit: $limit);
    check(str_contains($referenceView->handleRenderRequest([], 'wp_cron'), $reference)
        && !str_contains($referenceView->handleRenderRequest([], 'system_cron'), $reference),
        'Detected PHP time limit is shown only beside WP-Cron single-process runtime');
}
check(str_contains((new JobQueueSettingsView())->handleRenderRequest([], 'wp_cron'), 'PHP time limit: Unavailable.'),
    'Missing PHP time limit is reported as unavailable');

foreach (['wp_cron', 'system_cron'] as $tab) {
    $groups = document($view->handleRenderRequest([], $tab));
    check($groups->query('//input[@id="jobqueue-php_binary" and ancestor::section[@data-settings-section="Process"]]')->length === 0,
        'Neither cron tab needs executable path controls: ' . $tab);
}

try {
    Settings::fromArray(['wp_cron_enabled' => true, 'wp_cron_runtime_seconds' => 5,
        'wp_cron_runtime_buffer_seconds' => 5]);
    throw new LogicException('Buffer consumed the whole runtime');
} catch (InvalidArgumentException) {
    check(true, 'Enabled single-process WP-Cron rejects a buffer that leaves no time for Jobs');
}

$helpView = document($view->handleRenderRequest([], 'wp_cron'));
$runtimeReferences = $helpView->query('//*[@id="jobqueue-wp_cron_runtime_buffer_seconds-help"]/strong');
check($runtimeReferences->length === 2 && $runtimeReferences->item(0)->textContent === 'Runtime (seconds)'
    && $runtimeReferences->item(1)->textContent === 'Runtime Buffer (seconds)',
    'Help notes bold control references with their displayed capitalization');
$retryReferences = $helpView->query('//*[@id="jobqueue-wp_cron_job_timeout-help"]/strong');
check($retryReferences->length === 2 && $retryReferences->item(1)->textContent === 'Timeout Retry Limit',
    'References to controls on another tab are also bold and use Title Case');

ob_start();
(new ReflectionMethod(JobQueueSettingsView::class, 'renderHelp'))->invoke($view,
    '<strong>Runtime Buffer (seconds)</strong><script>alert("unsafe")</script><strong onclick="unsafe()">unsafe</strong>');
$unsafeHelp = (string) ob_get_clean();
check(!str_contains($unsafeHelp, '<script>') && !str_contains($unsafeHelp, '<strong onclick=')
    && str_contains($unsafeHelp, '&lt;script&gt;') && str_contains($unsafeHelp, '<strong>Runtime Buffer (seconds)</strong>'),
    'Help preserves explicit emphasis and escapes other markup and attributes');

foreach (['wp_cron', 'system_cron'] as $tab) {
    foreach ($tab === 'wp_cron' ? ['disabled', 'single_process'] : ['disabled', 'single_process', 'multi_process'] as $mode) {
        $modeValues = Settings::defaults();
        $modeValues[$tab . '_enabled'] = $mode !== 'disabled';
        $modeValues[$tab . '_multi_process'] = $mode === 'multi_process';
        $modeView = document($view->handleRenderRequest($modeValues, $tab));
        check($modeView->query('//input[@data-execution-mode-choice and @checked and @value="' . $mode . '"]')->length === 1,
            'Exactly the saved execution mode is checked: ' . $tab . '/' . $mode);
        check($modeView->query('//div[@data-execution-settings and @hidden]')->length === ($mode === 'disabled' ? 1 : 0),
            'Disabled mode hides the execution settings: ' . $tab . '/' . $mode);
        check($modeView->query('//div[@class="jobqueue-settings-introduction"]/p')->length === ($tab === 'system_cron' ? 4 : 3)
            && $modeView->query('//div[@class="jobqueue-settings-introduction"]/ancestor::*[@hidden or @data-execution-settings]')->length === 0
            && $modeView->query('//fieldset[contains(@class,"jobqueue-execution-mode")]/following::div[@class="jobqueue-settings-introduction"]')->length === 1,
            'Introduction follows the mode group and stays visible in every mode: ' . $tab . '/' . $mode);
        check($modeView->query('//h2[text()="Execution Mode"]/following-sibling::fieldset[contains(@class,"jobqueue-execution-mode")]')->length === 1
            && $modeView->query('//fieldset[contains(@class,"jobqueue-execution-mode")]/legend[@class="screen-reader-text"]')->length === 1,
            'Execution Mode uses the same native heading element as sections and retains an accessible fieldset legend: ' . $tab . '/' . $mode);
        $singleRuntime = 'jobqueue-' . ($tab === 'wp_cron' ? 'wp_cron_' : '') . 'runtime_seconds';
        check($modeView->query('//input[@id="' . $singleRuntime . '" and @disabled]')->length === ($mode === 'single_process' ? 0 : 1),
            'Single-process runtime is enabled only in its own mode: ' . $tab . '/' . $mode);
    }
}
$settings->save(Settings::fromArray(['processes' => 4, 'system_cron_multi_process_runtime_seconds' => 123]));
foreach (['disabled', 'single_process', 'multi_process'] as $mode) {
    $savedMode = $settings->sanitize(['system_cron_execution_mode' => $mode]);
    check($savedMode['system_cron_enabled'] === ($mode !== 'disabled')
        && $savedMode['system_cron_multi_process'] === ($mode === 'multi_process')
        && $savedMode['processes'] === 4 && $savedMode['system_cron_multi_process_runtime_seconds'] === 123
        && !array_key_exists('system_cron_execution_mode', $savedMode),
        'Mode selection preserves inactive settings and maps to existing saved switches: ' . $mode);
}
foreach (['bad', [], null] as $invalidMode) {
    try { $settings->sanitize(['system_cron_execution_mode' => $invalidMode]); throw new LogicException('Invalid mode accepted'); }
    catch (InvalidArgumentException) { check(true, 'Invalid execution-mode input is rejected'); }
}

try {
    $settings->sanitize(['wp_cron_execution_mode' => 'multi_process']);
    throw new LogicException('Unsupported WP-Cron mode was accepted');
} catch (InvalidArgumentException) {
    check(true, 'Radio mode selection rejects unsupported WP-Cron Multi-Process');
}
foreach (['wp_cron', 'system_cron', 'settings'] as $tab) {
    check(str_contains($view->handleRenderRequest([], $tab), 'Explicit command-line options override saved defaults.') === ($tab === 'system_cron'),
        'Command-line override explanation appears only on System Cron: ' . $tab);
}

$wpSingle = document($view->handleRenderRequest(['wp_cron_enabled' => true], 'wp_cron'));
check($wpSingle->query('//section[@data-settings-section="Runner Settings"]')->length === 0,
    'WP-Cron has no native Runner controls');

check(!str_contains($view->handleRenderRequest([], 'wp_cron'), 'process ownership')
    && str_contains($view->handleRenderRequest([], 'wp_cron'), 'Configure how queued jobs are processed.'),
    'Introduction describes available settings without implying configurable process ownership');

foreach (['wp_cron' => 'WP-Cron', 'system_cron' => 'System Cron'] as $tab => $title) {
    $headingView = document($view->handleRenderRequest([], $tab));
    check($headingView->query('//h2[text()="' . $title . '"]')->length === 0
        && $headingView->query('//form/h2[1]')->item(0)->textContent === 'Execution Mode',
        'Execution Mode starts the cron tab without a redundant context heading: ' . $tab);
}
check($wp->query('//details')->length === 0 && $system->query('//details')->length === 0
    && $general->query('//details')->length === 0, 'Settings tabs use plain sections without accordions');

$sharedSections = document($view->handleRenderRequest([], 'settings'));
$debugSections = document($view->handleRenderRequest([], 'logging'));
check($debugSections->query('//section[@data-settings-section="Log Settings"]//select[@id="jobqueue-log_level"]')->length === 1
    && $sharedSections->query('//section[@data-settings-section="Log Settings"]')->length === 0
    && $sharedSections->query('//section[@data-settings-section="History"]//input[@id="jobqueue-history_retention_hours"]')->length === 1
    && $sharedSections->query('//section[@data-settings-section="Jobs"]//input[@id="jobqueue-history_retention_hours"]')->length === 0,
    'Log Settings contains logging and History has one shared retention control');

foreach (['wp_cron', 'system_cron'] as $context) {
    foreach ($context === 'wp_cron' ? ['single_process'] : ['single_process', 'multi_process'] as $mode) {
        $values = Settings::defaults();
        $values[$context . '_enabled'] = true;
        $values[$context . '_multi_process'] = $mode === 'multi_process';
        $markup = document($view->handleRenderRequest($values, $context));
        $labels = [];
        foreach ($markup->query('//section[@data-settings-section="Manager Settings"]//tr[@data-execution-mode="' . $mode . '"]//label') as $label) { $labels[] = $label->textContent; }
        check($labels === ['Runtime (seconds)', 'Runtime Buffer (seconds)'], 'Each mode uses matching timing labels under Manager Settings: ' . $context . '/' . $mode);
    }
}
$separate = Settings::fromArray(['runtime_buffer_seconds' => 2, 'system_cron_multi_process_runtime_buffer_seconds' => 9,
    'wp_cron_runtime_buffer_seconds' => 3, 'system_cron_multi_process' => true]);
check($separate->forContext('system_cron')->getInt('runtime_buffer_seconds') === 9
    && $separate->forContext('wp_cron')->getInt('runtime_buffer_seconds') === 3,
    'Multi-Process maps its own buffer without borrowing Single-Process values');

$settings->save(Settings::fromArray(['runtime_buffer_seconds' => 2, 'system_cron_multi_process_runtime_buffer_seconds' => 9]));
$switched = $settings->sanitize(['system_cron_execution_mode' => 'single_process', 'runtime_buffer_seconds' => 4]);
check($switched['runtime_buffer_seconds'] === 4 && $switched['system_cron_multi_process_runtime_buffer_seconds'] === 9,
    'Saving Single-Process buffer preserves the Multi-Process buffer');

$home = Debug::getHomeDirectory();
if ($home !== null) {
    $resolved = $settings->sanitize(['log_file' => 'logs/joup-queue.log']);
    check($resolved['log_file'] === $home . 'logs/joup-queue.log', 'Home-relative log paths are saved as absolute assignments for web and CLI');
    $homeView = new JobQueueSettingsView(homeDirectory: $home);
    $homeHtml = $homeView->handleRenderRequest($resolved, 'logging');
    check(str_contains($homeHtml, 'value="logs/joup-queue.log"')
        && str_contains($homeHtml, htmlspecialchars($home, ENT_QUOTES, 'UTF-8')),
        'Log File shows the detected home separately and edits only the relative portion');
    check($settings->sanitize(['log_file' => '/separate/logs/jobqueue.log'])['log_file'] === '/separate/logs/jobqueue.log', 'Explicit absolute log paths remain unchanged');
    check($settings->sanitize(['log_file' => ''])['log_file'] === '', 'Blank Log File still selects WordPress logging');
}

foreach ([true => 'is-writable', false => 'is-unwritable'] as $writable => $class) {
    $accessView = new JobQueueSettingsView(homeDirectory: '/home/account/', logFileWritable: (bool) $writable);
    $accessHtml = $accessView->handleRenderRequest(array_replace(Settings::defaults(), ['log_file' => '/home/account/logs/jobqueue.log']), 'logging');
    check(str_contains($accessHtml, $class) && strpos($accessHtml, '/home/account/') < strpos($accessHtml, 'value="logs/jobqueue.log"'),
        'Log access icon and home prefix are rendered beside the input: ' . $class);
}
$absoluteHtml = (new JobQueueSettingsView(homeDirectory: '/home/account/'))->handleRenderRequest(
    array_replace(Settings::defaults(), ['log_file' => '/other/jobqueue.log']), 'logging');
check(!str_contains($absoluteHtml, '<code>/home/account/</code>'), 'Absolute paths outside home do not display a misleading home prefix');

$errorView = new JobQueueSettingsView(logFileWritable: false, logFileError: 'mkdir(): Permission denied <unsafe>');
$errorHtml = $errorView->handleRenderRequest([], 'logging');
check(str_contains($errorHtml, 'mkdir(): Permission denied &lt;unsafe&gt;')
    && strpos($errorHtml, '✕') < strpos($errorHtml, 'mkdir():'), 'Log setup errors appear escaped after the red X');

check(!str_contains($view->handleRenderRequest([], 'settings'), 'jobqueue-settings-introduction')
    && !str_contains($view->handleRenderRequest([], 'logging'), 'jobqueue-settings-introduction')
    && str_contains($view->handleRenderRequest([], 'wp_cron'), 'jobqueue-settings-introduction')
    && str_contains($view->handleRenderRequest([], 'system_cron'), 'jobqueue-settings-introduction'),
    'Processing introduction appears only on the two cron tabs');

$historyControls = document($view->handleRenderRequest([], 'settings'));
check($historyControls->query('//section[@data-settings-section="History"]//input')->length === 1
    && $historyControls->query('//label[@for="jobqueue-history_retention_hours"]')->item(0)->textContent === 'History Retention (hours)',
    'One hours-based History Retention control covers all execution records');
