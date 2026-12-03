<?php

/**
 * Joup Queue
 *
 * Verify Composer-loaded escaping functions without WordPress.
 * Run with: php tests/html-escaping.php
 *
 * File: html-escaping.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */

declare(strict_types=1);

// Production loads Debug before Composer. It must not load the renderer helpers.
require dirname(__DIR__) . '/plugin/src/Shared/Debug.php';
if (function_exists('JOUP\\Queue\\Shared\\Html\\esc_html')
        || function_exists('JOUP\\Queue\\Shared\\Html\\esc_attr')) {
    throw new RuntimeException('Debug must remain independent of the shared renderer helpers.');
}
require dirname(__DIR__) . '/plugin/vendor/autoload.php';

use function JOUP\Queue\Shared\Html\esc_html;
use function JOUP\Queue\Shared\Html\esc_attr;

foreach ([
    '' => '',
    '<script>"&\'</script>' => '&lt;script&gt;&quot;&amp;&#039;&lt;/script&gt;',
    'Jayaguru — ଜୟଗୁରୁ' => 'Jayaguru — ଜୟଗୁରୁ',
    "Invalid \xFF" => "Invalid \u{FFFD}",
] as $input => $expected) {
    if (esc_html($input) !== $expected || esc_attr($input) !== $expected) {
        throw new RuntimeException('HTML and attribute escaping must safely encode text and replace invalid UTF-8.');
    }
}
if (function_exists('esc_html') || function_exists('esc_attr')) {
    throw new RuntimeException('Namespaced functions must not define WordPress global functions.');
}
echo "PASS: Composer loads framework-independent escaping with safe quotes, markup, Unicode and invalid UTF-8 handling\n";
echo "PASS: WordPress global function names remain untouched\n";
