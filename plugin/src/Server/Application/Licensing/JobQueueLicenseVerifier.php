<?php

/**
 * Joup Queue
 *
 * Verify publisher-signed Pro licenses and their inclusive offline UTC expiry.
 *
 * File: JobQueueLicenseVerifier.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Licensing;

use JOUP\Queue\Server\Application\Dto\JobQueueLicenseDto;

/**
 * Verify fixed-format RSA/SHA-256 signatures using only the publisher's public key.
 */
final class JobQueueLicenseVerifier {

    public const MAX_LENGTH = 8192;

    // Public verification material only. The corresponding private key is never shipped.
    public const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAsLOyXVVwW+r3yj4xJKHb
BDCgSVMxSO0qMA8fTc//5y44UNlG3pEqw32h0VzN00M9NhXfVUopffJ8OAQyoe1e
WjbEmi0mH70DI8NKd1ouiHhd4aMYyJYEaBNrdDYYsVPPwBmzdwx+VFaoFsMbPJ4L
C0CYG4yhA9XoGfN6z4J1qbTqhswz1/DvT72N5lWgDOr324XgyvmWU4VITYYZJHi8
INnYLTsP0Vq9dWlrKRK2nUtD9y19FrOTAwlJIe1ynevluNGIyfrUHHahavpPWQ+i
/+mXjwBv8LgODW6R046+VogjbA4x8qs0qtXwfDxdU6uiDa5SjMpQmhX3VBKAlbnz
9+hDJnA5xB3w8xOXdB3/hzN6b5/5mauZ/27rMuEx3Kxdz98Gz+oFwFZ/ALFaJLEO
+lAoQ6lCkkG29maD/N9bQawqvBI2OyxyQFo5LB4POHTEGzIBOzs0DLV4Ivo9KH88
dcERmIlfcgMXT0/KalhYaovWb6nHU1+9Lsa066+cbwjfAgMBAAE=
-----END PUBLIC KEY-----
PEM;

    /**
     * @param string $publicKey Trusted publisher key; tests supply a separate generated key.
     */
    public function __construct(private readonly string $publicKey = self::PUBLIC_KEY) {
    }

    /**
     * @param mixed $license Stored or submitted license text; only bounded strings are accepted.
     * @param \DateTimeImmutable|null $now Verification time, or current UTC time in production.
     * @param string|null $installedVersion Installed version, or the plugin version constant in production.
     * @return JobQueueLicenseDto Verified status; malformed input never grants entitlement or throws.
     */
    public function verify(mixed $license, ?\DateTimeImmutable $now = null, ?string $installedVersion = null): JobQueueLicenseDto {
        if ($license === '') {
            return new JobQueueLicenseDto(JobQueueLicenseDto::FREE, 'No license is saved. Single-Process execution is available.');
        }
        if (!is_string($license) || strlen($license) > self::MAX_LENGTH) {
            return $this->invalid();
        }
        $license = trim($license);
        if ($license === '') {
            return new JobQueueLicenseDto(JobQueueLicenseDto::FREE, 'No license is saved. Single-Process execution is available.');
        }
        $parts = explode('.', preg_replace('/\s+/', '', $license));
        if (count($parts) !== 3 || $parts[0] !== 'JQ1') {
            return $this->invalid();
        }
        $payload = $this->decode($parts[1]);
        $signature = $this->decode($parts[2]);
        if ($payload === null || $signature === null) {
            return $this->invalid();
        }
        if (!function_exists('openssl_verify')) {
            return new JobQueueLicenseDto(JobQueueLicenseDto::INVALID, 'License verification requires PHP OpenSSL support.');
        }
        // Verify the exact encoded bytes and format version before trusting any claims.
        if (openssl_verify('JQ1.' . $parts[1], $signature, $this->publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            return $this->invalid();
        }
        try {
            $data = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->invalid();
        }
        $mode = is_array($data) ? ($data['mode'] ?? 'version_time_locked') : '';
        if (!is_array($data) || ($data['product'] ?? null) !== 'joup-queue' || ($data['edition'] ?? null) !== 'pro'
                || !in_array($mode, ['version_locked', 'time_locked', 'version_time_locked'], true)
                || !is_string($data['expires'] ?? null)
                || ($mode === 'version_locked' ? $data['expires'] !== '' : !preg_match('/\A[0-9]{8}\z/', $data['expires']))
                || !is_string($data['license_id'] ?? null) || $data['license_id'] === '' || strlen($data['license_id']) > 128
                || !is_string($data['customer'] ?? null) || strlen($data['customer']) > 255) {
            return $this->invalid();
        }
        $utc = new \DateTimeZone('UTC');
        $expiry = \DateTimeImmutable::createFromFormat('!Ymd', $data['expires'], $utc);
        if ($mode !== 'version_locked' && ($expiry === false || $expiry->format('Ymd') !== $data['expires'])) {
            return $this->invalid();
        }
        $today = ($now ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc)->format('Ymd');
        $starts = $data['starts'] ?? '00010101';
        if (!is_string($starts) || !preg_match('/\A[0-9]{8}\z/', $starts) || !checkdate((int) substr($starts, 4, 2), (int) substr($starts, 6, 2), (int) substr($starts, 0, 4))
                || ($data['expires'] !== '' && $starts > $data['expires'])) {
            return $this->invalid();
        }
        $minimum = $data['version_min'] ?? '';
        $maximum = $data['version_max'] ?? '';
        foreach ([$minimum, $maximum] as $version) {
            if (!is_string($version) || ($version !== '' && (strlen($version) > 100 || !preg_match('/\A[0-9]+(?:\.[0-9A-Za-z]+)*(?:[-+][0-9A-Za-z.-]+)?\z/', $version)))) {
                return $this->invalid();
            }
        }
        if (($mode === 'version_locked' && $minimum === '' && $maximum === '')
                || ($mode === 'time_locked' && ($minimum !== '' || $maximum !== ''))
                || !in_array($data['maximum_exclusive'] ?? '0', ['0', '1'], true)
                || ($minimum !== '' && $maximum !== '' && version_compare($minimum, $maximum, '>'))) {
            return $this->invalid();
        }
        $status = JobQueueLicenseDto::VALID;
        $message = 'This license enables System Cron Multi-Process.';
        if ($data['expires'] !== '' && $today > $data['expires']) {
            $status = JobQueueLicenseDto::EXPIRED;
            $message = 'This license has expired. Single-Process execution is available.';
        } elseif ($today < $starts) {
            $status = JobQueueLicenseDto::NOT_ACTIVE;
            $message = 'This license is not active yet. Single-Process execution is available.';
        } elseif ($minimum !== '' || $maximum !== '') {
            $installedVersion ??= defined('JOUP_QUEUE_PLUGIN_VERSION') ? JOUP_QUEUE_PLUGIN_VERSION : null;
            if ($installedVersion === null || !preg_match('/\A[0-9]+(?:\.[0-9A-Za-z]+)*(?:[-+][0-9A-Za-z.-]+)?\z/', $installedVersion) || ($minimum !== '' && version_compare($installedVersion, $minimum, '<'))
                    || ($maximum !== '' && version_compare($installedVersion, $maximum, ($data['maximum_exclusive'] ?? '0') === '1' ? '>=' : '>'))) {
                $status = JobQueueLicenseDto::VERSION_NOT_LICENSED;
                $message = 'This license does not cover the installed Joup JobQueue version. Single-Process execution is available.';
            }
        }
        return new JobQueueLicenseDto($status, $message, $expiry === false ? null : $expiry->format('Y-m-d'), $data['customer'], $data['license_id'],
                isset($data['starts']) ? substr($starts, 0, 4) . '-' . substr($starts, 4, 2) . '-' . substr($starts, 6, 2) : null, $minimum, $maximum);
    }

    /**
     * @param string $component Unpadded base64url JSON or signature.
     * @return string|null Strictly decoded bytes, or null for noncanonical input.
     */
    private function decode(string $component): ?string {
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $component)) {
            return null;
        }
        $decoded = base64_decode(strtr($component, '-_', '+/'), true);
        return $decoded !== false && rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') === $component ? $decoded : null;
    }

    /**
     * @return JobQueueLicenseDto No untrusted claims are included in an invalid result.
     */
    private function invalid(): JobQueueLicenseDto {
        return new JobQueueLicenseDto(JobQueueLicenseDto::INVALID, 'This is not a valid Joup JobQueue Pro license.');
    }
}
