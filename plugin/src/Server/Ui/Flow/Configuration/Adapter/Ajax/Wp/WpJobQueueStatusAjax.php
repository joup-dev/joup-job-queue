<?php

/**
 * Joup Queue
 *
 * Authorize AJAX status requests and delegate to the shared action and view.
 *
 * File: WpJobQueueStatusAjax.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Adapter\Ajax\Wp;

use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Action\JobQueueStatusAction;
use JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Status\JobQueueStatusView;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use JOUP\Queue\Shared\Debug;
use JOUP\Queue\Server\Application\Settings\JobQueueSettings;

/**
 * Logged-in administrator transport; no anonymous status endpoint is registered.
 */
final class WpJobQueueStatusAjax {

    /**
     * @param JobQueueStatusAction $action Shared status retrieval action.
     */
    public function __construct(private readonly JobQueueStatusAction $action) {
        
    }

    /**
     * Register the authenticated refresh callback.
     */
    public function register(): void {
        \add_action('wp_ajax_' . Request::STATUS_ACTION, [$this, 'handleRequest']);
    }

    /**
     * Authorize, verify the nonce and return escaped status markup.
     */
    public function handleRequest(): void {
        \nocache_headers();
        if (!\current_user_can('manage_options')) {
            \wp_send_json_error(['message' => 'You do not have permission to view Joup JobQueue status.'], 403);
            return;
        }
        if (\check_ajax_referer(Request::STATUS_ACTION, '_ajax_nonce', false) === false) {
            \wp_send_json_error(['message' => 'Your session has expired. Reload the page to continue.'], 403);
            return;
        }
        try {
            $snapshot = $this->action->handleActionRequest();
            \wp_send_json_success(['html' => (new JobQueueStatusView())->handleRenderRequest($snapshot),
                'cronEnabled' => (new JobQueueSettings())->get()->getBool('wp_cron_enabled')]);
        } catch (\Throwable $error) {
            Debug::fatal('Status refresh failed: ' . $error->getMessage());
            \wp_send_json_error(['message' => 'Status could not be loaded. Check the log and try again.'], 500);
        }
    }
}
