<?php

/**
 * Joup Queue
 *
 * Define the option persistence contract and select the platform or test implementation.
 *
 * File: Options.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Options;

use JOUP\Queue\Server\Infrastructure\Persistence\Options\Wp\WpOptions;

/**
 * Read and write named persistent options independently of the host platform.
 */
abstract class Options {

    /**
     * Select option persistence using a test override or JOUP_QUEUE_PLATFORM.
     */
    public static function create(): self {
        if (\defined('JOUP_QUEUE_OPTIONS_IMPLEMENTATION')) {
            $implementation = \constant('JOUP_QUEUE_OPTIONS_IMPLEMENTATION');
            if (!\is_string($implementation) || !\is_subclass_of($implementation, self::class)) {
                throw new \RuntimeException('JOUP_QUEUE_OPTIONS_IMPLEMENTATION must name an Options implementation.');
            }
            return new $implementation();
        }
        return match (\defined('JOUP_QUEUE_PLATFORM') ? \constant('JOUP_QUEUE_PLATFORM') : null) {
            'wp' => new WpOptions(),
            default => throw new \RuntimeException('Missing or unsupported JOUP_QUEUE_PLATFORM for Options.'),
        };
    }

    /**
     * Read an option using the supplied default only when the option is absent.
     *
     * @param string $name Option name.
     * @param mixed $default Value returned when the option does not exist.
     * @return mixed Stored value or the supplied default.
     */
    abstract public function get(string $name, mixed $default = null): mixed;

    /**
     * Create or replace an option.
     *
     * @param string $name Option name.
     * @param mixed $value New option value.
     * @return bool True when changed; false when unchanged or persistence failed.
     */
    abstract public function set(string $name, mixed $value): bool;

    /**
     * Delete an option.
     *
     * @param string $name Option name.
     * @return bool True when deleted; false when absent or persistence failed.
     */
    abstract public function delete(string $name): bool;
}
