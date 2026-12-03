<?php
/**
 * Joup Queue
 *
 * Render escaped logging output below the Logging configuration form.
 *
 * File: JobQueueLogView.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\Log;

use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use function JOUP\Queue\Shared\Html\esc_html;
use function JOUP\Queue\Shared\Html\esc_attr;

/** Display a bounded log snapshot without filesystem or WordPress calls. */
final class JobQueueLogView {

    /**
     * @param array{text:string,message:string}|null $snapshot Recent log snapshot.
     * @param array<string,string> $transport Adapter-provided AJAX URL and log nonce.
     * @return string Escaped viewer markup.
     */
    public function handleRenderRequest(?array $snapshot, array $transport = []): string {
        \ob_start();
        try {
            $this->handleRenderOutput($snapshot, $transport);
            return (string) \ob_get_clean();
        } catch (\Throwable $error) {
            \ob_end_clean();
            throw $error;
        }
    }

    /**
     * @param array{text:string,message:string}|null $snapshot Recent log snapshot.
     * @param array<string,string> $transport Adapter-provided AJAX URL and log nonce.
     * @return void Outputs the log viewer with escaped text and attributes.
     */
    public function handleRenderOutput(?array $snapshot, array $transport = []): void {
        ?>
        <section class="joup-queue-log-viewer" data-log-viewer data-ajax-url="<?php echo esc_attr($transport['ajax'] ?? ''); ?>" data-nonce="<?php echo esc_attr($transport['logNonce'] ?? ''); ?>" data-action="<?php echo esc_attr(Request::LOG_ACTION); ?>" aria-labelledby="joup-queue-log-title">
            <h2 id="joup-queue-log-title">Log</h2>
            <p><button type="button" class="button" data-log-pause aria-pressed="false">Pause updates</button></p>
            <p role="status" data-log-message <?php echo ($snapshot['message'] ?? '') === '' ? 'hidden' : ''; ?>><?php echo esc_html($snapshot['message'] ?? ''); ?></p>
            <pre class="joup-queue-log-output" data-log-output tabindex="0" aria-label="Recent Joup JobQueue log entries"><?php echo esc_html($snapshot['text'] ?? ''); ?></pre>
        </section>
        <?php

    }
}
