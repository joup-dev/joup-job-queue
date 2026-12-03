<?php

/**
 * Joup Queue
 *
 * Framework-independent HTML escaping functions shared by renderers.
 *
 * File: functions.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

namespace JOUP\Queue\Shared\Html;

/**
 * Escape plain text for HTML element content, not markup or JavaScript.
 *
 * @param string $value Untrusted plain text.
 * @return string UTF-8 HTML text with invalid sequences replaced.
 */
function esc_html(string $value): string {
    return \htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Escape a value for a quoted HTML attribute, not a URL scheme, CSS or JavaScript.
 *
 * @param string $value Untrusted attribute value.
 * @return string UTF-8 attribute text with quotes escaped and invalid sequences replaced.
 */
function esc_attr(string $value): string {
    return esc_html($value);
}
