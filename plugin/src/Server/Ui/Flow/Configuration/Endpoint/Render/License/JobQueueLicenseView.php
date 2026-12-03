<?php

/**
 * Joup Queue
 *
 * Render signed license input and verified state using adapter-provided form fields.
 *
 * File: JobQueueLicenseView.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Server\Ui\Flow\Configuration\Endpoint\Render\License;

use JOUP\Queue\Server\Application\Dto\JobQueueLicenseDto;
use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Server\Application\Licensing\JobQueueLicenseVerifier;
use JOUP\Queue\Server\Ui\Flow\Configuration\JobQueueConfigurationRequest as Request;
use function JOUP\Queue\Shared\Html\esc_attr;
use function JOUP\Queue\Shared\Html\esc_html;

/**
 * Present license controls without WordPress functions or private signing material.
 */
final class JobQueueLicenseView {

    /**
     * @param string $formAction Trusted form destination provided by the platform adapter.
     * @param \Closure|null $settingsFields Callback rendering platform nonce and option-group fields.
     */
    public function __construct(private readonly string $formAction = '', private readonly ?\Closure $settingsFields = null) {
    }

    /**
     * @param string $key Stored license text; escaped in the textarea.
     * @param JobQueueLicenseDto $license Verified status and optional customer/expiry.
     * @return void Outputs one Settings API form with explicit save and remove commands.
     */
    public function handleRenderOutput(string $key, JobQueueLicenseDto $license): void {
        $prefix = JobQueueLicense::OPTION;
        ?>
        <section class="joup-queue-license">
            <h2>License</h2>
            <p>Single-Process execution is free. A valid Pro license enables System Cron Multi-Process. WP-Cron supports Single-Process execution only.</p>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr><th scope="row">Status</th><td><strong><?php echo esc_html($license->status); ?></strong><p class="description"><?php echo esc_html($license->message); ?></p></td></tr>
                    <?php if ($license->startsOn !== null): ?>
                        <tr><th scope="row">Start Date</th><td><?php echo esc_html($license->startsOn); ?> (UTC)</td></tr>
                    <?php endif; ?>
                    <?php if ($license->minimumVersion !== '' || $license->maximumVersion !== ''): ?>
                        <tr><th scope="row">Licensed Versions</th><td><?php echo esc_html(($license->minimumVersion !== '' ? 'Minimum: ' . $license->minimumVersion : '') . ($license->maximumVersion !== '' ? ' Maximum: ' . $license->maximumVersion : '')); ?></td></tr>
                    <?php endif; ?>
                    <?php if ($license->expiresOn !== null): ?>
                        <tr><th scope="row">Expiry Date</th><td><?php echo esc_html($license->expiresOn); ?> (through the end of this day, UTC)</td></tr>
                    <?php endif; ?>
                    <?php if ($license->customer !== null && $license->customer !== ''): ?>
                        <tr><th scope="row">Licensed To</th><td><?php echo esc_html($license->customer); ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <form method="post" action="<?php echo esc_attr($this->formAction); ?>">
                <?php if ($this->settingsFields !== null) { ($this->settingsFields)(); } ?>
                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><label for="joup-queue-license-key">License Key</label></th>
                            <td>
                                <textarea class="large-text code" id="joup-queue-license-key" name="<?php echo esc_attr($prefix . '[' . Request::LICENSE_KEY . ']'); ?>" rows="6" maxlength="<?php echo esc_attr((string) JobQueueLicenseVerifier::MAX_LENGTH); ?>" spellcheck="false" autocomplete="off" aria-describedby="joup-queue-license-help"><?php echo esc_html($key); ?></textarea>
                                <p class="description" id="joup-queue-license-help">License Key contains your signed Pro license. Paste the complete key, then choose Save License. The license is checked offline using the server date. Remove License returns Joup JobQueue to free Single-Process execution.</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="submit">
                    <button type="submit" class="button button-primary" name="<?php echo esc_attr($prefix . '[' . Request::LICENSE_COMMAND . ']'); ?>" value="save">Save License</button>
                    <button type="submit" class="button" name="<?php echo esc_attr($prefix . '[' . Request::LICENSE_COMMAND . ']'); ?>" value="remove" <?php echo $key === '' && $license->status === JobQueueLicenseDto::FREE ? 'disabled' : ''; ?>>Remove License</button>
                </p>
            </form>
        </section>
        <?php
    }
}
