<?php

/**
 * Joup Queue
 *
 * Framework-independent HTTP request-method checks.
 *
 * File: Http.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared\Http;

/**
 * Check the current request method without normalizing untrusted input.
 */
final class Http {

    /**
     * Determine whether the current request uses POST.
     *
     * @return bool True only for an exact POST method.
     */
    public static function isPost(): bool {
        return self::isMethod('POST');
    }

    /**
     * Determine whether the current request uses GET.
     *
     * @return bool True only for an exact GET method.
     */
    public static function isGet(): bool {
        return self::isMethod('GET');
    }

    /**
     * Validate the request method against a caller-supplied exact value.
     * Authorization and nonce verification remain the caller's responsibility.
     *
     * @param string $method Expected uppercase HTTP method.
     * @return bool Whether the request method exactly matches.
     */
    private static function isMethod(string $method): bool {
        return isset($_SERVER['REQUEST_METHOD']) && \in_array($_SERVER['REQUEST_METHOD'], [$method], true);
    }
}
