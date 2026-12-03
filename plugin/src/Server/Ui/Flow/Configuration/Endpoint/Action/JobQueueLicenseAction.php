<?php

/**
 * Joup Queue
 *
 * Validate license commands independently of the Settings API transport.
 *
 * File: JobQueueLicenseAction.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action;

use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;

/**
 * Return a validated option value; persistence and authorization belong to the adapter.
 */
final class JobQueueLicenseAction {

    /**
     * @param JobQueueLicense $license Signature verification and stored license snapshot.
     */
    public function __construct(private readonly JobQueueLicense $license) {
    }

    /**
     * @param mixed $input Unslashed license form input.
     * @return string Signed token to save, or an empty value to remove licensing.
     * @throws \InvalidArgumentException On unsupported commands, malformed input or invalid licensing.
     */
    public function handleActionRequest(mixed $input): string {
        if (!is_array($input) || !is_string($input[Request::LICENSE_COMMAND] ?? null)) {
            throw new \InvalidArgumentException('The license form is invalid. Reload the page and try again.');
        }
        return match ($input[Request::LICENSE_COMMAND]) {
            'remove' => '',
            'save' => $this->license->validate($input[Request::LICENSE_KEY] ?? null),
            default => throw new \InvalidArgumentException('Choose Save License or Remove License.'),
        };
    }
}
