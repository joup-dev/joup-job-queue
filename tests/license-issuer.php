<?php

/**
 * Joup Queue
 *
 * Verify the separate publisher tool issues licenses accepted by the offline verifier.
 *
 * File: license-issuer.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/plugin/vendor/autoload.php';
require dirname(__DIR__, 3) . '/tools/joup-queue-license.php';

use JOUP\Tools\Licensing\JobQueueLicenseIssuer;
use JOUP\Queue\Server\Application\Licensing\JobQueueLicenseVerifier;

/**
 * Fail when issuer/verifier compatibility or private-key handling is incorrect.
 */
function checkIssuer(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$folder = sys_get_temp_dir() . '/joup-license-' . bin2hex(random_bytes(6));
mkdir($folder, 0700);
$private = $folder . '/private.php';
$public = $folder . '/public.pem';
try {
    $result = JobQueueLicenseIssuer::run(['keygen', '--private-key=' . $private, '--public-key=' . $public]);
    checkIssuer(!str_contains($result, 'BEGIN PRIVATE KEY') && (PHP_OS_FAMILY === 'Windows' || (fileperms($private) & 0777) === 0600),
        'Key generation creates owner-only private material without printing it');
    checkIssuer(str_starts_with(file_get_contents($private), \JOUP\LicenseIssuer\Infrastructure\Signing\SigningKey::FILE_PREFIX), 'Generated private files start with the PHP exit guard');
    $expires = gmdate('Ymd', time() + 86400);
    $token = trim(JobQueueLicenseIssuer::run(['issue', '--private-key=' . $private, '--expires=' . $expires, '--customer=Test Customer']));
    $status = (new JobQueueLicenseVerifier(file_get_contents($public)))->verify($token);
    checkIssuer($status->isValid() && $status->customer === 'Test Customer' && str_replace('-', '', $status->expiresOn) === $expires,
        'Issuer and plugin agree on signatures, product, customer and inclusive UTC expiry');
    $before = file_get_contents($private);
    foreach ([['keygen', '--private-key=' . $private, '--public-key=' . $public],
        ['issue', '--private-key=' . $private, '--expires=20000101'],
        ['issue', '--private-key=' . $private, '--expires=20270230'],
        ['issue', '--private-key=' . $private, '--expires=' . $expires, '--unknown=value']] as $arguments) {
        try {
            JobQueueLicenseIssuer::run($arguments);
            throw new LogicException('Invalid issuer command was accepted.');
        } catch (InvalidArgumentException) {
            checkIssuer(file_get_contents($private) === $before, 'Invalid commands do not overwrite the existing signing key');
        }
    }
} finally {
    foreach (glob($folder . '/*') as $file) {
        unlink($file);
    }
    rmdir($folder);
}
