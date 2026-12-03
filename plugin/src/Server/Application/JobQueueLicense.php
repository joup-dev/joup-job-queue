<?php

/**
 * Joup Queue
 *
 * Load offline signed licensing through Options and enforce System Cron Pro entitlement.
 *
 * File: JobQueueLicense.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application;

use JOUP\Queue\Server\Application\Dto\JobQueueLicenseDto;
use JOUP\Queue\Server\Application\Licensing\JobQueueLicenseVerifier;
use JOUP\Queue\Server\Infrastructure\Persistence\Options\Options;

/**
 * Share one request-local license snapshot across settings and execution gates.
 */
final class JobQueueLicense {

    public const OPTION = 'joup_queue_license';

    private static ?self $current = null;
    private bool $loaded = false;
    private mixed $key = '';
    private ?JobQueueLicenseDto $status = null;
    private string $checkedOn = '';

    /**
     * @param Options $options Platform-selected license persistence; never reads queue settings.
     * @param JobQueueLicenseVerifier $verifier Trusted signature verifier, using the embedded public key by default.
     */
    public function __construct(private readonly Options $options, private readonly JobQueueLicenseVerifier $verifier = new JobQueueLicenseVerifier()) {
    }

    /**
     * @return self Shared service using the normal platform Options factory.
     */
    public static function current(): self {
        return self::$current ??= new self(Options::create());
    }

    /**
     * @param self $license Explicit service for a host integration or isolated test.
     * @return void Replace the request-local service without changing persistent options.
     */
    public static function configure(self $license): void {
        self::$current = $license;
    }

    /**
     * @return bool Whether verified licensing allows new native execution.
     */
    public static function allowsMultiProcess(): bool {
        return self::current()->getStatus()->isValid();
    }

    /**
     * @return void
     * @throws \RuntimeException When a valid, unexpired Pro license is unavailable.
     */
    public static function requireMultiProcess(): void {
        if (!self::allowsMultiProcess()) {
            throw new \RuntimeException('Multi-Process execution requires a valid, unexpired Joup JobQueue Pro license.');
        }
    }

    /**
     * @return JobQueueLicenseDto Cached verified claims, rechecked after UTC midnight for offline expiry.
     */
    public function getStatus(): JobQueueLicenseDto {
        $today = gmdate('Ymd');
        if ($this->status === null || $this->checkedOn !== $today) {
            $this->status = $this->verifier->verify($this->load());
            $this->checkedOn = $today;
        }
        return $this->status;
    }

    /**
     * @return string Bounded license text for the administrator's escaped input control.
     */
    public function getKey(): string {
        $key = $this->load();
        return is_string($key) && strlen($key) <= JobQueueLicenseVerifier::MAX_LENGTH ? $key : '';
    }

    /**
     * @param mixed $input Submitted license text, without changing persistence.
     * @return string Canonical signed token, including expired but authentic licenses.
     * @throws \InvalidArgumentException When the signature, claims or input type is invalid.
     */
    public function validate(mixed $input): string {
        $status = $this->verifier->verify($input);
        if (!in_array($status->status, [JobQueueLicenseDto::VALID, JobQueueLicenseDto::EXPIRED, JobQueueLicenseDto::NOT_ACTIVE, JobQueueLicenseDto::VERSION_NOT_LICENSED], true)) {
            throw new \InvalidArgumentException($status->status === JobQueueLicenseDto::FREE ? 'Enter a license key or choose Remove License.' : $status->message);
        }
        return preg_replace('/\s+/', '', $input);
    }

    /**
     * @return void Invalidate the snapshot after the Settings API persists a replacement or removal.
     */
    public function refresh(): void {
        $this->loaded = false;
        $this->status = null;
    }

    /**
     * @return mixed Stored license; options are read at most once until refreshed.
     */
    private function load(): mixed {
        if (!$this->loaded) {
            $this->key = $this->options->get(self::OPTION, '');
            $this->loaded = true;
        }
        return $this->key;
    }
}
