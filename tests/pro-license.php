<?php

/**
 * Joup Queue
 *
 * Verify offline signatures, expiry boundaries, license state and execution gates.
 *
 * File: pro-license.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require __DIR__ . '/fixtures/license.php';

use JOUP\Queue\Server\Application\Dto\JobQueueLicenseDto;
use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Server\Application\JobQueueManager;
use JOUP\Queue\Server\Application\JobWorkerCatalog;
use JOUP\Queue\Server\Application\Licensing\JobQueueLicenseVerifier;
use JOUP\Queue\Server\Application\Settings\JobQueueServerSettings;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Infrastructure\Persistence\Options\Options;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpJobRepository;
use JOUP\Queue\Server\Infrastructure\Persistence\Wp\Repository\WpProcessRegistrationRepository;
use JOUP\Queue\Server\Infrastructure\Process\Wp\WpCliProcessLauncher;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLicenseAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\License\JobQueueLicenseView;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Settings\JobQueueSettingsView;

/**
 * Assert an observable licensing or execution contract.
 */
function checkLicense(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

/**
 * Assert rejection before native or database work starts.
 */
function rejectsLicense(callable $operation): void {
    try {
        $operation();
    } catch (RuntimeException | InvalidArgumentException $error) {
        checkLicense($error->getMessage() !== '', 'Unsupported execution or license input fails with an explanation');
        return;
    }
    throw new RuntimeException('Unsupported operation was accepted.');
}

/**
 * Preserve old settings while the separate License service reads its own Options implementation.
 */
final class LicenseSettingsOptions extends Options {
    public static array $values = ['system_cron_multi_process' => true, 'wp_cron_enabled' => true,
        'wp_cron_multi_process' => true, 'php_binary' => '/old/php'];

    /** @inheritDoc */
    public function get(string $name, mixed $default = null): mixed {
        return self::$values;
    }

    /** @inheritDoc */
    public function set(string $name, mixed $value): bool {
        throw new LogicException('A read must not write.');
    }

    /** @inheritDoc */
    public function delete(string $name): bool {
        throw new LogicException('A read must not delete.');
    }
}

$verifier = ClientTestLicense::verifier();
$token = ClientTestLicense::token(['expires' => '20271231']);
checkLicense($verifier->verify($token, new DateTimeImmutable('2027-12-31 23:59:59', new DateTimeZone('UTC')))->isValid(),
    'License remains valid through its signed expiry day in UTC');
$expired = $verifier->verify($token, new DateTimeImmutable('2028-01-01 00:00:00', new DateTimeZone('UTC')));
checkLicense($expired->status === JobQueueLicenseDto::EXPIRED && $expired->expiresOn === '2027-12-31',
    'License expires offline at the next UTC midnight and retains verified expiry');
checkLicense($verifier->verify($token, new DateTimeImmutable('2027-12-31 20:00:00-05:00'))->status === JobQueueLicenseDto::EXPIRED,
    'UTC expiry does not depend on PHP or WordPress local timezone');
$parts = explode('.', $token);
$forged = 'JQ1.' . rtrim(strtr(base64_encode(str_replace('20271231', '20991231', base64_decode(strtr($parts[1], '-_', '+/')))), '+/', '-_'), '=') . '.' . $parts[2];
checkLicense($verifier->verify($forged)->status === JobQueueLicenseDto::INVALID,
    'Editing the signed expiry invalidates the license');
checkLicense((new JobQueueLicenseVerifier())->verify($token)->status === JobQueueLicenseDto::INVALID,
    'The embedded publisher public key rejects another issuer');
foreach ([true, [], str_repeat('a', 8193), 'prerelease', 'JQ1.bad.bad', 'JQ2.' . $parts[1] . '.' . $parts[2],
    ClientTestLicense::sign('{broken'), ClientTestLicense::token(['product' => 'other-plugin']),
    ClientTestLicense::token(['edition' => 'free']), ClientTestLicense::token(['expires' => '20270230']),
    ClientTestLicense::token(['expires' => []]), ClientTestLicense::token(['license_id' => '']),
    ClientTestLicense::token(['customer' => []])] as $invalid) {
    $status = $verifier->verify($invalid);
    checkLicense($status->status === JobQueueLicenseDto::INVALID && $status->expiresOn === null && $status->customer === null,
        'Malformed, forged or wrong-product licenses expose no unverified claims');
}
checkLicense($verifier->verify('')->status === JobQueueLicenseDto::FREE
    && $verifier->verify(" \n")->status === JobQueueLicenseDto::FREE, 'Blank licensing means Free');
$options = new ClientTestLicenseOptions('');
$license = new JobQueueLicense($options, $verifier);
JobQueueLicense::configure($license);
// The retired declaration is no longer an entitlement bypass.
define('JOUP_QUEUE_PRO_LICENSE', 'prerelease');
checkLicense(!JobQueueLicense::allowsMultiProcess(), 'The retired pre-release constant cannot enable Pro');
$license->getStatus();
$license->getKey();
checkLicense($options->reads === 1, 'Routine gates share one option read and verified snapshot');

define('JOUP_QUEUE_OPTIONS_IMPLEMENTATION', LicenseSettingsOptions::class);
$settings = new JobQueueSettings();
$before = LicenseSettingsOptions::$values;
checkLicense(!$settings->get()->getBool('system_cron_multi_process') && $settings->get()->getBool('wp_cron_enabled')
    && LicenseSettingsOptions::$values === $before,
    'Free reads fall back to Single-Process, ignore retired WP-Cron options and preserve stored settings');
rejectsLicense(fn() => $settings->sanitize(['system_cron_execution_mode' => 'multi_process']));
rejectsLicense(fn() => $settings->sanitize(['system_cron_multi_process' => true]));
rejectsLicense(fn() => (new WpCliProcessLauncher())->launch(str_repeat('a', 32)));
$policy = JobQueueServerSettings::fromArray(['system_cron_multi_process' => true]);
$records = new WpProcessRegistrationRepository();
$jobs = new WpJobRepository();
rejectsLicense(fn() => JobQueueManager::create('system_cron', $records, $jobs, JobWorkerCatalog::instance(), settings: $policy));
$doc = new DOMDocument();
$view = new JobQueueSettingsView();
$doc->loadHTML($view->handleRenderRequest($policy->toArray(), 'system_cron'), LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($doc);
checkLicense($xpath->query('//input[@value="multi_process" and @disabled]')->length === 1
    && $xpath->query('//input[@value="single_process" and @checked]')->length === 1,
    'Free System Cron controls disable Pro and reflect Single-Process execution');
$action = new JobQueueLicenseAction($license);
rejectsLicense(fn() => $action->handleActionRequest(['command' => 'save', 'key' => 'forged']));
rejectsLicense(fn() => $action->handleActionRequest(['command' => 'other']));
$future = ClientTestLicense::token();
checkLicense($action->handleActionRequest(['command' => 'save', 'key' => chunk_split($future, 70)]) === $future,
    'License input accepts line wrapping and canonicalizes only after signature verification');
$options->key = $future;
$license->refresh();
checkLicense(JobQueueLicense::allowsMultiProcess() && $settings->sanitize(['system_cron_execution_mode' => 'multi_process'])['system_cron_multi_process'],
    'A saved authentic license enables System Cron Pro on refresh');
$options->key = ClientTestLicense::token(['expires' => '20000101']);
$license->refresh();
checkLicense(!JobQueueLicense::allowsMultiProcess() && $license->getStatus()->status === JobQueueLicenseDto::EXPIRED,
    'Expired authentic licensing denies new native execution');
checkLicense($action->handleActionRequest(['command' => 'save', 'key' => $options->key]) === $options->key,
    'An authentic expired license can be saved to show its verified expiry');
$options->key = $action->handleActionRequest(['command' => 'remove']);
$license->refresh();
checkLicense($license->getStatus()->status === JobQueueLicenseDto::FREE, 'Removing a license returns to Free');
JobQueueLicense::configure(ClientTestLicense::service());
rejectsLicense(fn() => $settings->sanitize(['wp_cron_execution_mode' => 'multi_process']));
rejectsLicense(fn() => $records->reserveManager(1, 30, [], 'wp_cron', 'multi_process'));
rejectsLicense(fn() => JobQueueManager::create('wp_cron', $records, $jobs, JobWorkerCatalog::instance(), settings: JobQueueServerSettings::fromArray(['mode' => 'runner', 'runner_id' => str_repeat('a', 32)])));
$doc->loadHTML($view->handleRenderRequest([], 'wp_cron'), LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($doc);
checkLicense($xpath->query('//input[@value="multi_process"]')->length === 0,
    'WP-Cron has no native process mode even with a valid license');
$unsafe = '</textarea><script>alert(1)</script>';
ob_start();
(new JobQueueLicenseView('/options?x=1&y=2', static function (): void { echo '<input name="nonce" value="trusted">'; }))
    ->handleRenderOutput($unsafe, new JobQueueLicenseDto('Invalid', $unsafe, null, $unsafe));
$html = ob_get_clean();
checkLicense(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;')
    && str_contains($html, '/options?x=1&amp;y=2') && str_contains($html, 'value="trusted"'),
    'License text, verified labels and destinations are escaped while adapter nonce fields remain intact');
