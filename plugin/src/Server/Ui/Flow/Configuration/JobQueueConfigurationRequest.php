<?php

/**
 * Joup Queue
 *
 * Normalize configuration tab selection without framework dependencies.
 *
 * File: JobQueueConfigurationRequest.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration;

/**
 * Known tab and AJAX control names for the Configuration flow.
 */
final class JobQueueConfigurationRequest {

    public const TAB_KEY = 'tab';
    public const STATUS = 'status';
    public const WP_CRON = 'wp_cron';
    public const SYSTEM_CRON = 'system_cron';
    public const SETTINGS = 'settings';
    public const LOGGING = 'logging';
    public const LICENSE = 'license';
    public const LICENSE_KEY = 'key';
    public const LICENSE_COMMAND = 'command';
    public const TABS = [self::STATUS => 'Status', self::WP_CRON => 'WP-Cron', self::SYSTEM_CRON => 'System Cron', self::SETTINGS => 'Settings', self::LOGGING => 'Logging', self::LICENSE => 'License'];
    public const LOG_ACTION = 'joup_queue_log';
    public const STATUS_ACTION = 'joup_queue_status';

    /**
     * @param string $tab Validated view identifier.
     */
    private function __construct(public readonly string $tab) {
        
    }

    /**
     * @param array<string,mixed> $input Unslashed query input.
     * @return self Selected tab, defaulting to Status.
     */
    public static function parseRequest(array $input): self {
        $tab = $input[self::TAB_KEY] ?? null;
        return new self(is_string($tab) && isset(self::TABS[$tab]) ? $tab : self::STATUS);
    }
}
