<?php

/**
 * Joup Queue
 *
 * Authorize log polling and delegate bounded reads to the shared action.
 *
 * File: WpJobQueueLogAjax.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Ajax\Wp;

use JOUP\Queue\Server\Application\Settings\JobQueueSettings;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueLogAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use JOUP\Queue\Shared\Debug;

/** Administrator-only AJAX transport; never accepts a filesystem path from a request. */
final class WpJobQueueLogAjax {

    /** @param JobQueueLogAction $action Shared bounded log retrieval. */
    public function __construct(private readonly JobQueueLogAction $action) {

    }

    /** Register only the authenticated polling callback. */
    public function register(): void {
        \add_action('wp_ajax_' . Request::LOG_ACTION, [$this, 'handleRequest']);
    }

    /** Authorize and verify the nonce before reading the saved log destination. */
    public function handleRequest(): void {
        \nocache_headers();
        if (!\current_user_can('manage_options')) {
            \wp_send_json_error(['message' => 'You do not have permission to view Joup JobQueue logs.'], 403);
            return;
        }
        if (\check_ajax_referer(Request::LOG_ACTION, '_ajax_nonce', false) === false) {
            \wp_send_json_error(['message' => 'Your session has expired. Reload the page to continue.'], 403);
            return;
        }
        try {
            $configured = (new JobQueueSettings())->get()->getString('log_file');
            \wp_send_json_success($this->action->handleActionRequest($configured));
        } catch (\Throwable $error) {
            Debug::fatal('Log refresh failed: ' . $error->getMessage());
            \wp_send_json_error(['message' => 'The log could not be refreshed.'], 500);
        }
    }
}
