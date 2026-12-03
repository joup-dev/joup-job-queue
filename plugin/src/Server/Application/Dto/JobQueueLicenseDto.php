<?php

/**
 * Joup Queue
 *
 * Describe verified license state without exposing or interpreting an untrusted payload.
 *
 * File: JobQueueLicenseDto.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Application\Dto;

/**
 * License display and entitlement data; dates and customer details exist only after verification.
 */
final class JobQueueLicenseDto {

    public const FREE = 'Free';
    public const VALID = 'Valid';
    public const EXPIRED = 'Expired';
    public const INVALID = 'Invalid';
    public const NOT_ACTIVE = 'Not Active';
    public const VERSION_NOT_LICENSED = 'Version Not Licensed';

    /**
     * @param string $status Free, Valid, Expired, Not Active, Version Not Licensed or Invalid.
     * @param string $message User-facing explanation, excluding submitted license contents.
     * @param string|null $expiresOn Verified inclusive expiry in YYYY-MM-DD (UTC).
     * @param string|null $customer Verified customer label, if any.
     * @param string|null $licenseId Verified publisher-assigned identifier.
     * @param string|null $startsOn Verified inclusive UTC start date, if present.
     * @param string $minimumVersion Verified inclusive software-version floor.
     * @param string $maximumVersion Verified inclusive software-version ceiling.
     */
    public function __construct(
            public readonly string $status,
            public readonly string $message,
            public readonly ?string $expiresOn = null,
            public readonly ?string $customer = null,
            public readonly ?string $licenseId = null,
            public readonly ?string $startsOn = null,
            public readonly string $minimumVersion = '',
            public readonly string $maximumVersion = ''
    ) {
    }

    /**
     * @return bool Whether a verified, unexpired license enables Pro execution.
     */
    public function isValid(): bool {
        return $this->status === self::VALID;
    }
}
