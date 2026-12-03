<?php

/**
 * Joup Queue
 *
 * Read and write persistent plugin options through the WordPress Options API.
 *
 * File: WpOptions.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Infrastructure\Persistence\Options\Wp;

use JOUP\Queue\Server\Infrastructure\Persistence\Options\Options;

/**
 * Implement persistent options through the WordPress Options API.
 */
final class WpOptions extends Options {

    /**
     * @inheritDoc
     */
    public function get(string $name, mixed $default = null): mixed {
        return \get_option($name, $default);
    }

    /**
     * @inheritDoc
     */
    public function set(string $name, mixed $value): bool {
        return \update_option($name, $value, false);
    }

    /**
     * @inheritDoc
     */
    public function delete(string $name): bool {
        return \delete_option($name);
    }
}
