<?php

/**
 * Joup Queue
 *
 * Identifier normalization.
 *
 * File: Normalize.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared;

/**
 * Normalize application identifiers without creating Queues or persistence services.
 */
final class Normalize {

    /**
     * Trim surrounding whitespace, validate allowed ASCII characters, and lowercase letters.
     * @param string $value Queue name or Job-token input.
     * @return string Between 1 and 100 ASCII letters, digits, underscores or hyphens, in lowercase.
     * @throws \InvalidArgumentException When empty, oversized or containing other characters.
     */
    public static function jobqueueIdentifier(string $value): string {
        $value = trim($value);
        if (preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $value) !== 1) {
            throw new \InvalidArgumentException('JobQueue identifiers must contain 1-100 ASCII letters, digits, underscores, or hyphens.');
        }
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}
